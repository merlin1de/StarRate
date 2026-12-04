<?php

declare(strict_types=1);

namespace OCA\StarRate\Command;

use OCA\StarRate\Service\TagService;
use OCA\StarRate\Service\XmpService;
use OCA\StarRate\Service\XmpSyncService;
use OCA\StarRate\Settings\UserSettings;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ starrate:export-xmp <nc-path> --user=<uid> [--dry-run] [--overwrite] [--recursive]
 *
 * Gegenstück zu starrate:import-xmp: schreibt die StarRate-Bewertungen (Sterne,
 * Farbe, Pick/Reject) in das XMP der Dateien — eingebettet bei JPEGs, als Sidecar
 * bei RAWs (DNG ausgenommen, siehe SidecarService).
 *
 * Standard: nur Felder ergänzen, die in der Datei fehlen. --overwrite ersetzt auch
 * abweichende Werte. Werte, die nur in der Datei stehen, bleiben immer erhalten;
 * Dateien mit Werten, die StarRate nicht lesen kann, werden ausgelassen
 * (siehe XmpSyncService).
 */
class ExportXmpCommand extends Command
{
    /** Wie TagService::getMetadataBatch() chunked — pro Ordner in Häppchen laden. */
    private const BATCH = 500;

    public function __construct(
        private readonly IRootFolder    $rootFolder,
        private readonly TagService     $tagService,
        private readonly XmpSyncService $sync,
        private readonly UserSettings   $userSettings,
        private readonly IUserManager   $userManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('starrate:export-xmp')
            ->setDescription('Export StarRate ratings into the XMP of JPEG files and RAW sidecars')
            ->addArgument(
                'nc-path',
                InputArgument::REQUIRED,
                'NC folder path relative to user home (e.g. /Bilder/2024)'
            )
            ->addOption(
                'user', 'u',
                InputOption::VALUE_REQUIRED,
                'Nextcloud user ID'
            )
            ->addOption(
                'dry-run', null,
                InputOption::VALUE_NONE,
                'Show what would be exported without making changes'
            )
            ->addOption(
                'overwrite', null,
                InputOption::VALUE_NONE,
                'Also replace values that differ in the file (default: only fill in missing values)'
            )
            ->addOption(
                'recursive', 'r',
                InputOption::VALUE_NONE,
                'Process all subfolders recursively'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ncPath    = $input->getArgument('nc-path');
        $userId    = $input->getOption('user');
        $dryRun    = (bool) $input->getOption('dry-run');
        $overwrite = (bool) $input->getOption('overwrite');
        $recursive = (bool) $input->getOption('recursive');

        if (!$userId) {
            $output->writeln('<error>--user is required</error>');
            return Command::FAILURE;
        }

        if (!$this->userManager->userExists($userId)) {
            $output->writeln("<error>User not found: {$userId}</error>");
            return Command::FAILURE;
        }

        try {
            $userFolder = $this->rootFolder->getUserFolder($userId);
            $node       = $ncPath === '/' ? $userFolder : $userFolder->get(ltrim($ncPath, '/'));
        } catch (NotFoundException) {
            $output->writeln("<error>Folder not found: {$ncPath}</error>");
            return Command::FAILURE;
        }

        if (!($node instanceof Folder)) {
            $output->writeln("<error>Path is not a folder: {$ncPath}</error>");
            return Command::FAILURE;
        }

        if ($dryRun) {
            $output->writeln('<comment>[dry-run] No changes will be written.</comment>');
        }

        // Wie import-xmp unabhängig von den GUI-Einstellungen: der Admin ruft den
        // Export ausdrücklich auf, also JPEG-XMP und RAW-Sidecars. Nur die
        // Label-Sprache (Lightroom DE/EN) kommt vom User.
        $settings = [
            'write_xmp'          => true,
            'show_raw'           => true,
            'write_raw_sidecar'  => true,
            'xmp_label_language' => $this->userSettings->getSettings($userId)['xmp_label_language']
                ?? XmpService::LABEL_LANG_EN,
        ];

        $counters = [
            'exported' => 0, 'upToDate' => 0, 'different' => 0, 'unrated' => 0,
            'skipped' => 0, 'unsupported' => 0, 'errors' => 0,
        ];

        $basePath = $userFolder->getPath();
        $this->processFolder($node, $basePath, $settings, $output, $dryRun, $overwrite, $recursive, $counters);

        $output->writeln(sprintf(
            '%s<comment>Done:</comment> %d exported, %d up to date, %d differ (kept, use --overwrite), '
            . '%d not rated in StarRate, %d skipped (unreadable values in file), %d unsupported, %d errors.',
            $dryRun ? '[dry-run] ' : '',
            $counters['exported'],
            $counters['upToDate'],
            $counters['different'],
            $counters['unrated'],
            $counters['skipped'],
            $counters['unsupported'],
            $counters['errors']
        ));

        return $counters['errors'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * @param array<string, int> $counters
     */
    private function processFolder(
        Folder          $folder,
        string          $basePath,
        array           $settings,
        OutputInterface $output,
        bool            $dryRun,
        bool            $overwrite,
        bool            $recursive,
        array           &$counters,
    ): void {
        $items   = $folder->getDirectoryListing();
        // Sidecars selbst sind keine Bilder — nicht als „unsupported“ zählen
        $files   = array_values(array_filter(
            $items,
            fn($n) => $n instanceof File && strtolower(pathinfo($n->getName(), PATHINFO_EXTENSION)) !== 'xmp'
        ));
        $subDirs = $recursive ? array_filter($items, fn($n) => $n instanceof Folder) : [];

        $displayPath = '/' . ltrim(substr($folder->getPath(), strlen($basePath)), '/');
        $output->writeln(sprintf('Scanning %d files in %s...', count($files), $displayPath));

        foreach (array_chunk($files, self::BATCH) as $chunk) {
            $meta = $this->tagService->getMetadataBatch(
                array_map(fn(File $f) => (string) $f->getId(), $chunk)
            );
            foreach ($chunk as $file) {
                $db = $meta[(string) $file->getId()] ?? ['rating' => 0, 'color' => null, 'pick' => 'none'];
                // Ohne StarRate-Werte gibt es nichts zu exportieren (Werte nur in der
                // Datei bleiben ohnehin stehen) — die Datei gar nicht erst lesen.
                if ($db['rating'] === 0 && $db['color'] === null && $db['pick'] === 'none') {
                    $counters['unrated']++;
                    continue;
                }
                $this->processFile($file, $db, $settings, $output, $dryRun, $overwrite, $counters);
            }
        }

        foreach ($subDirs as $subDir) {
            $this->processFolder($subDir, $basePath, $settings, $output, $dryRun, $overwrite, $recursive, $counters);
        }
    }

    /**
     * @param array{rating: int, color: string|null, pick: string} $db
     * @param array<string, int> $counters
     */
    private function processFile(
        File            $file,
        array           $db,
        array           $settings,
        OutputInterface $output,
        bool            $dryRun,
        bool            $overwrite,
        array           &$counters,
    ): void {
        $cmp = $this->sync->compare($file, $db, $settings);

        switch ($cmp['status']) {
            case XmpSyncService::RESULT_NO_STORE:
                $counters['unsupported']++;
                return;
            case XmpSyncService::RESULT_SKIPPED:
                $counters['skipped']++;
                if ($output->isVerbose()) {
                    $output->writeln(sprintf(
                        '  skip  %s (unreadable %s in file)',
                        $file->getName(),
                        implode(', ', $cmp['unreadable'] ?? [])
                    ));
                }
                return;
            case XmpSyncService::RESULT_UNREADABLE:
                $counters['errors']++;
                $output->writeln(sprintf('  <error>error</error>  %s: XMP not readable', $file->getName()));
                return;
        }

        $toWrite = XmpSyncService::fieldsToWrite($cmp['diffs'], XmpSyncService::FIELDS, $overwrite);
        if ($toWrite === []) {
            $differs = array_filter($cmp['diffs'], fn($d) => $d['kind'] === XmpSyncService::KIND_DIFFERENT);
            $counters[$differs === [] ? 'upToDate' : 'different']++;
            if ($differs !== [] && $output->isVerbose()) {
                $output->writeln(sprintf('  keep  %s  %s', $file->getName(), $this->describe($differs)));
            }
            return;
        }

        if (!$dryRun) {
            // apply() liest die Datei neu; hat sie sich seit compare() geändert, ist
            // „unchanged“/„skipped“ ein korrektes Ergebnis, kein Fehler.
            $result = $this->sync->apply($file, $db, $settings, XmpSyncService::FIELDS, $overwrite);
            switch ($result) {
                case XmpSyncService::RESULT_WRITTEN:
                    break;
                case XmpSyncService::RESULT_UNCHANGED:
                    $counters['upToDate']++;
                    return;
                case XmpSyncService::RESULT_SKIPPED:
                    $counters['skipped']++;
                    if ($output->isVerbose()) {
                        $output->writeln(sprintf('  skip  %s (unreadable values in file)', $file->getName()));
                    }
                    return;
                case XmpSyncService::RESULT_NO_STORE:
                    $counters['unsupported']++;
                    return;
                default:
                    $counters['errors']++;
                    $output->writeln(sprintf('  <error>error</error>  %s: XMP not written (%s)', $file->getName(), $result));
                    return;
            }
        }

        $counters['exported']++;
        if ($output->isVerbose()) {
            $output->writeln(sprintf(
                '  <info>export</info> %s  %s',
                $file->getName(),
                $this->describe(array_intersect_key($cmp['diffs'], array_flip($toWrite)))
            ));
        }
    }

    /**
     * „rating=0→3  color=—→Red“
     *
     * @param array<string, array{db: mixed, file: mixed}> $diffs
     */
    private function describe(array $diffs): string
    {
        $parts = [];
        foreach ($diffs as $field => $d) {
            $parts[] = sprintf('%s=%s→%s', $field, $d['file'] ?? '—', $d['db'] ?? '—');
        }
        return implode('  ', $parts);
    }
}
