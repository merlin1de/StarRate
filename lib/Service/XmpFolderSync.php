<?php

declare(strict_types=1);

namespace OCA\StarRate\Service;

use OCA\StarRate\BackgroundJob\XmpFolderSyncJob;
use OCA\StarRate\Settings\UserSettings;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Übernimmt Bewertungen, die ein anderes Programm (FlashView, Lightroom, digiKam …)
 * in die Dateien geschrieben hat, beim Öffnen eines Ordners in die StarRate-DB.
 *
 * Gelesen werden nur Dateien, deren XMP-Träger sich seit dem letzten Abgleich
 * geändert hat: beim JPEG die Datei selbst, bei RAWs das Sidecar. Erkannt wird das
 * am ETag aus dem Filecache, ohne eine Datei zu öffnen. Der zuletzt gesehene Stand
 * steht in starrate_xmp_seen (eine Zeile pro Bild).
 *
 * Regeln:
 * - Wie beim Öffnen in der Loupe gilt die Datei nur, wenn ihr XMP etwas enthält.
 *   Eine leere Datei löscht nie Bewertungen.
 * - Erster Kontakt (noch kein gemerkter Stand): nur Lücken füllen, d.h. die Datei
 *   wird übernommen, wenn StarRate für das Bild noch nichts hat. Eine vorhandene
 *   StarRate-Bewertung bleibt stehen.
 * - Danach (Datei hat sich geändert): die Datei gewinnt.
 *
 * Im Request läuft der Abgleich mit Zeitbudget; was nicht mehr hineinpasst,
 * erledigt ein einmaliger Hintergrund-Job (XmpFolderSyncJob).
 */
class XmpFolderSync
{
    public const TABLE = 'starrate_xmp_seen';

    /** Zeitbudget im Request (Grid/Gast-Galerie), danach übernimmt der Job */
    public const REQUEST_BUDGET = 1.5;
    /** Zeitbudget pro Job-Lauf, danach plant sich der Job neu ein */
    public const JOB_BUDGET = 120.0;

    /** Wie lange nach einem Abgleich derselbe Ordner nicht erneut geprüft wird */
    private const RECHECK_SECONDS = 15;

    /** Hartgrenze für Filecache-Zeilen (Bilder + Sidecars), wie im Grid */
    private const MAX_ROWS = 50000;

    private const CHUNK = 500;

    private ?ICache $cache = null;

    public function __construct(
        private readonly IDBConnection $db,
        private readonly TagService $tagService,
        private readonly XmpStoreResolver $xmpStores,
        private readonly UserSettings $userSettings,
        private readonly IJobList $jobList,
        private readonly ICacheFactory $cacheFactory,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Gleicht alle Bilder in $folder ab, deren XMP sich seit dem letzten Mal
     * geändert hat. Wirft nie, die Ordneransicht darf daran nicht scheitern.
     *
     * @param float|null $budget   Sekunden; null = ohne Begrenzung
     * @param bool       $throttle denselben Ordner höchstens alle RECHECK_SECONDS prüfen
     * @return int Zahl der Bilder, deren StarRate-Bewertung geändert wurde
     */
    public function syncFolder(
        string $userId,
        Folder $folder,
        bool $recursive,
        ?float $budget = self::REQUEST_BUDGET,
        bool $throttle = true,
    ): int {
        try {
            return $this->doSync($userId, $folder, $recursive, $budget, $throttle);
        } catch (\Throwable $e) {
            $this->logger->warning('StarRate XmpFolderSync: ' . $e->getMessage(), ['exception' => $e]);
            return 0;
        }
    }

    /**
     * Gemerkten Stand einer gelöschten Datei entfernen (NC vergibt file_ids neu).
     */
    public function forget(int $fileId): void
    {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::TABLE)
            ->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    private function doSync(string $userId, Folder $folder, bool $recursive, ?float $budget, bool $throttle): int
    {
        $settings = $this->userSettings->getSettings($userId);
        if (empty($settings['write_xmp'])) {
            return 0;
        }

        // Grid und Gast-Galerie laden oft mehrmals kurz hintereinander (Hintergrund-
        // Refresh, Tab-Wechsel) — der Job läuft ohne diese Bremse.
        $cacheKey = sprintf('%s:%d:%d', $userId, $folder->getId(), $recursive ? 1 : 0);
        if ($throttle && $this->getCache()->get($cacheKey) !== null) {
            return 0;
        }

        $plan = self::plan($this->fetchRows($folder, $recursive, $settings), $settings);
        $seen = $plan === [] ? [] : $this->loadSeen(array_keys($plan));
        $todo = array_filter($plan, static fn(string $sig, int $id): bool => ($seen[$id] ?? null) !== $sig, ARRAY_FILTER_USE_BOTH);

        $changed = 0;
        $rest    = false;
        $deadline = $budget === null ? null : hrtime(true) + (int) ($budget * 1e9);
        foreach (array_chunk($todo, self::CHUNK, true) as $chunk) {
            $dbValues = $this->tagService->getMetadataBatch(array_map('strval', array_keys($chunk)));
            foreach ($chunk as $id => $sig) {
                if ($deadline !== null && hrtime(true) > $deadline) {
                    $rest = true;
                    break 2;
                }
                $first = !isset($seen[$id]);
                try {
                    $values = $this->valuesFromFile($folder, $id, $settings, $dbValues[(string) $id], $first);
                    if ($values !== null) {
                        $this->tagService->setMetadata((string) $id, $values);
                        $changed++;
                    }
                } catch (\Throwable $e) {
                    // Nicht als gesehen merken → nächster Abgleich versucht es erneut
                    $this->logger->debug("StarRate XmpFolderSync: file {$id} skipped – " . $e->getMessage());
                    continue;
                }
                $this->markSeen($id, $sig, !$first);
            }
        }

        if ($rest) {
            $this->jobList->add(XmpFolderSyncJob::class, XmpFolderSyncJob::argument($userId, $folder->getId(), $recursive));
        }
        if ($throttle) {
            $this->getCache()->set($cacheKey, 1, self::RECHECK_SECONDS);
        }
        if ($changed > 0) {
            $this->logger->info("StarRate XmpFolderSync: {$changed} rating(s) taken from file XMP in {$folder->getPath()}");
        }
        return $changed;
    }

    /**
     * Ordnet jedem Bild den Stand seines XMP-Trägers zu.
     * JPEG → eigener ETag, RAW (nur wenn Sidecars gelten) → ETag des Sidecars
     * bzw. '-' ohne Sidecar. Alles andere hat kein XMP, das StarRate liest.
     *
     * @param list<array{fileid: int|string, parent: int|string, name: string, etag: string, mimetype: string}> $rows
     * @return array<int, string> file_id → Signatur
     */
    public static function plan(array $rows, array $settings): array
    {
        $byParent = [];
        foreach ($rows as $row) {
            if (str_ends_with(strtolower($row['name']), '.xmp')) {
                $byParent[(int) $row['parent']][$row['name']] = $row;
            }
        }

        $plan = [];
        foreach ($rows as $row) {
            $id = (int) $row['fileid'];
            if (in_array($row['mimetype'], XmpStoreResolver::JPEG_MIME, true)) {
                $plan[$id] = 'j:' . $row['etag'];
                continue;
            }
            if (!SidecarService::appliesToName($row['mimetype'], $row['name'], $settings)) {
                continue;
            }
            $sig = 's:-';
            foreach (SidecarService::sidecarNames($row['name']) as $name) {
                $sidecar = $byParent[(int) $row['parent']][$name] ?? null;
                if ($sidecar !== null) {
                    $sig = 's:' . (int) $sidecar['fileid'] . ':' . $sidecar['etag'];
                    break;
                }
            }
            $plan[$id] = $sig;
        }
        return $plan;
    }

    /**
     * Welche Werte aus der Datei in die DB gehören — oder null, wenn nichts zu tun ist.
     * Gemeinsame Regel für die Loupe (RatingController) und den Ordner-Abgleich.
     *
     * @param array{rating: int, label: string|null, pick: string} $xmp
     * @param array{rating: int, color: string|null, pick: string} $db
     * @param bool $fillOnly nur übernehmen, wenn die DB für das Bild noch leer ist
     * @return array{rating: int, color: string|null, pick: string}|null
     */
    public static function valuesToApply(array $xmp, array $db, bool $fillOnly = false): ?array
    {
        // Leeres XMP = „Datei hat keine Bewertung“, nicht „Bewertung gelöscht“:
        // sonst löschten Tools, die kein XMP schreiben, StarRate-Bewertungen.
        $xmpHasData = $xmp['rating'] > 0 || $xmp['label'] !== null || $xmp['pick'] !== 'none';
        if (!$xmpHasData) {
            return null;
        }
        if ($xmp['rating'] === $db['rating'] && $xmp['label'] === $db['color'] && $xmp['pick'] === $db['pick']) {
            return null;
        }
        if ($fillOnly && ($db['rating'] !== 0 || $db['color'] !== null || $db['pick'] !== 'none')) {
            return null;
        }
        return ['rating' => $xmp['rating'], 'color' => $xmp['label'], 'pick' => $xmp['pick']];
    }

    /**
     * @return array{rating: int, color: string|null, pick: string}|null
     */
    private function valuesFromFile(Folder $folder, int $id, array $settings, array $db, bool $fillOnly): ?array
    {
        $file = $folder->getFirstNodeById($id);
        if (!$file instanceof File) {
            return null;
        }
        $store = $this->xmpStores->forFile($file, $settings);
        if ($store === null) {
            return null;
        }
        return self::valuesToApply($store->readMetadata($file), $db, $fillOnly);
    }

    /**
     * Bilder (JPEG, RAW) und XMP-Sidecars im Ordner — direkt aus dem Filecache,
     * ohne Node-Objekte. Rekursiv wie die Grid-Ansicht: nur der Storage des Ordners,
     * versteckte Ordner ausgenommen.
     *
     * @return list<array{fileid: int|string, parent: int|string, name: string, etag: string, mimetype: string}>
     */
    protected function fetchRows(Folder $folder, bool $recursive, array $settings): array
    {
        $mimes = XmpStoreResolver::JPEG_MIME;
        if (!empty($settings['show_raw']) && !empty($settings['write_raw_sidecar'])) {
            $mimes[] = RawPreviewExtractor::MIME;
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select('fc.fileid', 'fc.parent', 'fc.name', 'fc.etag', 'mt.mimetype')
            ->from('filecache', 'fc')
            ->innerJoin('fc', 'mimetypes', 'mt', $qb->expr()->eq('mt.id', 'fc.mimetype'))
            ->where($qb->expr()->orX(
                $qb->expr()->in('mt.mimetype', $qb->createNamedParameter($mimes, IQueryBuilder::PARAM_STR_ARRAY)),
                $qb->expr()->iLike('fc.name', $qb->createNamedParameter('%.xmp')),
            ))
            ->setMaxResults(self::MAX_ROWS);

        if ($recursive) {
            $location = $this->cacheLocation($folder->getId());
            if ($location === null) {
                return [];
            }
            [$storageId, $path] = $location;
            $prefix = ($path === '' ? '' : $this->db->escapeLikeParameter($path) . '/') . '%';
            $qb->andWhere($qb->expr()->eq('fc.storage', $qb->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->like('fc.path', $qb->createNamedParameter($prefix)))
                ->andWhere($qb->expr()->notLike('fc.path', $qb->createNamedParameter('%/.%')));
        } else {
            $qb->andWhere($qb->expr()->eq('fc.parent', $qb->createNamedParameter($folder->getId(), IQueryBuilder::PARAM_INT)));
        }

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return $rows;
    }

    /**
     * Echte (storage, Pfad) eines Ordners aus dem Filecache — siehe
     * GalleryController::resolveCacheLocation (Group Folders, Shares).
     *
     * @return array{0: int, 1: string}|null
     */
    private function cacheLocation(int $fileId): ?array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('storage', 'path')
            ->from('filecache')
            ->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row === false ? null : [(int) $row['storage'], (string) $row['path']];
    }

    /**
     * @param list<int> $fileIds
     * @return array<int, string> file_id → gemerkte Signatur
     */
    protected function loadSeen(array $fileIds): array
    {
        $seen = [];
        foreach (array_chunk($fileIds, self::CHUNK) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('file_id', 'signature')
                ->from(self::TABLE)
                ->where($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                $seen[(int) $row['file_id']] = (string) $row['signature'];
            }
            $result->closeCursor();
        }
        return $seen;
    }

    protected function markSeen(int $fileId, string $signature, bool $exists): void
    {
        if ($exists) {
            $qb = $this->db->getQueryBuilder();
            $updated = $qb->update(self::TABLE)
                ->set('signature', $qb->createNamedParameter($signature))
                ->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            if ($updated > 0) {
                return;
            }
        }
        $this->db->insertIgnoreConflict(self::TABLE, ['file_id' => $fileId, 'signature' => $signature]);
    }

    private function getCache(): ICache
    {
        return $this->cache ??= $this->cacheFactory->createDistributed('starrate-xmpsync');
    }
}
