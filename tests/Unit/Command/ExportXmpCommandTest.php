<?php

declare(strict_types=1);

namespace OCA\StarRate\Tests\Unit\Command;

use OCA\StarRate\Command\ExportXmpCommand;
use OCA\StarRate\Service\TagService;
use OCA\StarRate\Service\XmpSyncService;
use OCA\StarRate\Settings\UserSettings;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * occ starrate:export-xmp — Gegenstück zu import-xmp. Vergleich und Schreiben
 * selbst testen XmpSyncServiceTest / XmpSyncIntegrationTest; hier geht es um
 * Optionen, Zählung und Ausgabe.
 */
class ExportXmpCommandTest extends TestCase
{
    private XmpSyncService&MockObject $sync;
    private TagService&MockObject $tags;
    private UserSettings&MockObject $settings;
    private Folder&MockObject $folder;
    private IRootFolder&MockObject $root;

    /** @var array<string, array> compare()-Ergebnis pro Dateiname */
    private array $compare = [];
    /** @var list<array{0: string, 1: bool}> apply-Aufrufe: [Dateiname, overwrite] */
    private array $applied = [];
    /** @var array<string, string> apply()-Ergebnis pro Dateiname (Standard: written) */
    private array $applyResult = [];
    /** @var list<array> an compare() übergebene Settings */
    private array $seenSettings = [];
    /** @var array<string, array> DB-Stand pro Datei-ID (Standard: 3★ Red) */
    private array $db = [];
    /** @var list<string> Dateien, die compare() gesehen hat */
    private array $compared = [];

    protected function setUp(): void
    {
        $this->sync = $this->createMock(XmpSyncService::class);
        $this->sync->method('compare')->willReturnCallback(function (File $f, array $db, array $s) {
            $this->seenSettings[] = $s;
            $this->compared[]     = $f->getName();
            return $this->compare[$f->getName()] ?? ['status' => XmpSyncService::RESULT_OK, 'diffs' => []];
        });
        $this->sync->method('apply')->willReturnCallback(
            function (File $f, array $db, array $s, array $fields, bool $overwrite) {
                $this->assertSame(XmpSyncService::FIELDS, $fields);
                $this->applied[] = [$f->getName(), $overwrite];
                return $this->applyResult[$f->getName()] ?? XmpSyncService::RESULT_WRITTEN;
            }
        );

        $this->tags = $this->createMock(TagService::class);
        $this->tags->method('getMetadataBatch')->willReturnCallback(
            fn(array $ids) => array_combine($ids, array_map(
                fn(string $id) => $this->db[$id] ?? ['rating' => 3, 'color' => 'Red', 'pick' => 'none'],
                $ids
            ))
        );

        $this->settings = $this->createMock(UserSettings::class);
        $this->settings->method('getSettings')->willReturn([
            'write_xmp' => false, 'show_raw' => false, 'write_raw_sidecar' => false, 'xmp_label_language' => 'de',
        ]);

        $this->folder = $this->createMock(Folder::class);
        $this->folder->method('getPath')->willReturn('/admin/files/Photos');

        $userFolder = $this->createMock(Folder::class);
        $userFolder->method('getPath')->willReturn('/admin/files');
        $userFolder->method('get')->with('Photos')->willReturn($this->folder);

        $this->root = $this->createMock(IRootFolder::class);
        $this->root->method('getUserFolder')->with('admin')->willReturn($userFolder);
    }

    private function file(string $name, int $id): File&MockObject
    {
        $f = $this->createMock(File::class);
        $f->method('getName')->willReturn($name);
        $f->method('getId')->willReturn($id);
        return $f;
    }

    /** @param list<File|Folder> $nodes */
    private function listing(Folder&MockObject $folder, array $nodes): void
    {
        $folder->method('getDirectoryListing')->willReturn($nodes);
    }

    private static function diff(string $kind, mixed $db, mixed $file): array
    {
        return ['db' => $db, 'file' => $file, 'kind' => $kind];
    }

    private function command(bool $userExists = true): ExportXmpCommand
    {
        $users = $this->createMock(IUserManager::class);
        $users->method('userExists')->willReturn($userExists);
        return new ExportXmpCommand($this->root, $this->tags, $this->sync, $this->settings, $users);
    }

    private function export(array $options = [], int $exitCode = 0): string
    {
        $tester = new CommandTester($this->command());
        $tester->execute(
            ['nc-path' => '/Photos', '--user' => 'admin'] + $options,
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]
        );
        $this->assertSame($exitCode, $tester->getStatusCode());
        return $tester->getDisplay();
    }

    public function testFillsInMissingValues(): void
    {
        $this->listing($this->folder, [$this->file('a.jpg', 1)]);
        $this->compare['a.jpg'] = ['status' => 'ok', 'diffs' => [
            'rating' => self::diff('missing', 3, 0),
            'color'  => self::diff('missing', 'Red', null),
        ]];

        $out = $this->export();

        $this->assertSame([['a.jpg', false]], $this->applied);
        $this->assertStringContainsString('export a.jpg  rating=0→3  color=—→Red', $out);
        $this->assertStringContainsString('Done: 1 exported, 0 up to date, 0 differ', $out);
    }

    public function testDifferentValuesAreKeptWithoutOverwrite(): void
    {
        $this->listing($this->folder, [$this->file('a.jpg', 1)]);
        $this->compare['a.jpg'] = ['status' => 'ok', 'diffs' => ['rating' => self::diff('different', 3, 5)]];

        $out = $this->export();

        $this->assertSame([], $this->applied);
        $this->assertStringContainsString('keep  a.jpg  rating=5→3', $out);
        $this->assertStringContainsString('0 exported, 0 up to date, 1 differ (kept, use --overwrite)', $out);
    }

    public function testOverwriteReplacesDifferentValues(): void
    {
        $this->listing($this->folder, [$this->file('a.jpg', 1)]);
        $this->compare['a.jpg'] = ['status' => 'ok', 'diffs' => ['rating' => self::diff('different', 3, 5)]];

        $out = $this->export(['--overwrite' => true]);

        $this->assertSame([['a.jpg', true]], $this->applied);
        $this->assertStringContainsString('1 exported', $out);
    }

    public function testValuesOnlyInTheFileCountAsUpToDate(): void
    {
        $this->listing($this->folder, [$this->file('a.jpg', 1)]);
        $this->compare['a.jpg'] = ['status' => 'ok', 'diffs' => ['pick' => self::diff('extra', 'none', 'pick')]];

        $out = $this->export(['--overwrite' => true]);

        $this->assertSame([], $this->applied, 'never removes values that only the file has');
        $this->assertStringContainsString('0 exported, 1 up to date', $out);
    }

    public function testFilesWithoutStarRateValuesAreNotRead(): void
    {
        $this->listing($this->folder, [$this->file('a.jpg', 1), $this->file('b.jpg', 2), $this->file('c.jpg', 3)]);
        $this->db['1'] = ['rating' => 0, 'color' => null, 'pick' => 'none'];
        $this->db['2'] = ['rating' => 0, 'color' => null, 'pick' => 'reject'];
        $this->compare['b.jpg'] = ['status' => 'ok', 'diffs' => ['pick' => self::diff('missing', 'reject', 'none')]];

        $out = $this->export(['--overwrite' => true]);

        $this->assertSame(['b.jpg', 'c.jpg'], $this->compared, 'a.jpg has nothing to export');
        $this->assertSame([['b.jpg', true]], $this->applied);
        $this->assertStringContainsString('1 exported, 1 up to date, 0 differ (kept, use --overwrite), 1 not rated in StarRate', $out);
    }

    public function testDryRunWritesNothing(): void
    {
        $this->listing($this->folder, [$this->file('a.jpg', 1)]);
        $this->compare['a.jpg'] = ['status' => 'ok', 'diffs' => ['rating' => self::diff('missing', 3, 0)]];

        $out = $this->export(['--dry-run' => true]);

        $this->assertSame([], $this->applied);
        $this->assertStringContainsString('export a.jpg  rating=0→3', $out);
        $this->assertStringContainsString('[dry-run] Done: 1 exported', $out);
    }

    public function testSkippedUnsupportedAndSidecarFilesAreCountedSeparately(): void
    {
        $this->listing($this->folder, [
            $this->file('custom.jpg', 1),
            $this->file('scan.png', 2),
            $this->file('DSC_0001.xmp', 3),
        ]);
        $this->compare['custom.jpg'] = ['status' => 'skipped', 'diffs' => [], 'unreadable' => ['color']];
        $this->compare['scan.png']   = ['status' => 'no_store', 'diffs' => []];

        $out = $this->export();

        $this->assertSame([], $this->applied);
        $this->assertStringContainsString('skip  custom.jpg (unreadable color in file)', $out);
        $this->assertStringContainsString('Scanning 2 files', $out, 'sidecars are not pictures');
        $this->assertStringContainsString('1 skipped (unreadable values in file), 1 unsupported, 0 errors', $out);
    }

    public function testCoversJpegsAndRawSidecarsRegardlessOfGuiSettings(): void
    {
        $this->listing($this->folder, [$this->file('a.jpg', 1)]);

        $this->export();

        $this->assertSame([[
            'write_xmp' => true, 'show_raw' => true, 'write_raw_sidecar' => true, 'xmp_label_language' => 'de',
        ]], $this->seenSettings);
    }

    public function testRecursiveProcessesSubfolders(): void
    {
        $sub = $this->createMock(Folder::class);
        $sub->method('getPath')->willReturn('/admin/files/Photos/Day2');
        $this->listing($sub, [$this->file('b.jpg', 2)]);
        $this->listing($this->folder, [$this->file('a.jpg', 1), $sub]);
        foreach (['a.jpg', 'b.jpg'] as $n) {
            $this->compare[$n] = ['status' => 'ok', 'diffs' => ['rating' => self::diff('missing', 3, 0)]];
        }

        $this->export();
        $this->assertSame([['a.jpg', false]], $this->applied, 'without --recursive');

        $this->applied = [];
        $out = $this->export(['--recursive' => true]);
        $this->assertSame([['a.jpg', false], ['b.jpg', false]], $this->applied);
        $this->assertStringContainsString('Scanning 1 files in /Photos/Day2', $out);
    }

    public function testMissingUserFails(): void
    {
        $tester = new CommandTester($this->command());
        $tester->execute(['nc-path' => '/Photos']);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('--user is required', $tester->getDisplay());
    }

    public function testUnknownUserFailsWithoutStackTrace(): void
    {
        $this->root->expects($this->never())->method('getUserFolder');
        $tester = new CommandTester($this->command(userExists: false));
        $tester->execute(['nc-path' => '/Photos', '--user' => 'admni']);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('User not found: admni', $tester->getDisplay());
    }

    public function testFileChangedSinceCompareIsNotAnError(): void
    {
        // Zwischen compare() und apply() hat Lightroom die Datei aktualisiert
        $this->listing($this->folder, [$this->file('a.jpg', 1), $this->file('b.jpg', 2)]);
        foreach (['a.jpg', 'b.jpg'] as $n) {
            $this->compare[$n] = ['status' => 'ok', 'diffs' => ['rating' => self::diff('missing', 3, 0)]];
        }
        $this->applyResult = ['a.jpg' => XmpSyncService::RESULT_UNCHANGED, 'b.jpg' => XmpSyncService::RESULT_SKIPPED];

        $out = $this->export();

        $this->assertStringContainsString('0 exported, 1 up to date, 0 differ', $out);
        $this->assertStringContainsString('1 skipped (unreadable values in file), 0 unsupported, 0 errors', $out);
    }

    public function testErrorsSetFailureExitCode(): void
    {
        $this->listing($this->folder, [$this->file('a.jpg', 1), $this->file('b.jpg', 2)]);
        $this->compare['a.jpg'] = ['status' => 'unreadable', 'diffs' => []];
        $this->compare['b.jpg'] = ['status' => 'ok', 'diffs' => ['rating' => self::diff('missing', 3, 0)]];
        $this->applyResult = ['b.jpg' => XmpSyncService::RESULT_FAILED];

        $out = $this->export(exitCode: 1);

        $this->assertStringContainsString('a.jpg: XMP not readable', $out);
        $this->assertStringContainsString('b.jpg: XMP not written (failed)', $out);
        $this->assertStringContainsString('0 exported', $out);
        $this->assertStringContainsString('2 errors', $out);
    }
}
