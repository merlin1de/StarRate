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
 * am ETag aus dem Filecache, ohne eine Datei zu öffnen. In starrate_xmp_seen steht
 * pro Bild dieser Stand und die Werte, die damals in der Datei standen.
 *
 * Regeln (Dreiwege-Abgleich Datei-vorher / Datei-jetzt / DB):
 * - Übernommen wird nur, was sich in der Datei seit dem letzten Abgleich geändert
 *   hat, feldweise. Ein neuer ETag ohne geänderte Bewertung (Keywords, erneuter
 *   Upload, Entwicklungseinstellungen) ändert nichts — auch nicht, wenn StarRate
 *   inzwischen einen neueren Stand hat, der es nie in die Datei geschafft hat.
 * - Eine Datei ganz ohne Bewertung löscht nie (wie beim Öffnen in der Loupe).
 * - Erster Kontakt (noch kein gemerkter Wert): nur Lücken füllen, also nur
 *   übernehmen, wenn StarRate für das Bild noch nichts hat.
 *
 * Im Request läuft der Abgleich mit Zeitbudget; was nicht mehr hineinpasst,
 * erledigt ein einmaliger Hintergrund-Job (XmpFolderSyncJob).
 */
class XmpFolderSync
{
    public const TABLE = 'starrate_xmp_seen';

    /** Zeitbudget im Request (Grid/Gast-Galerie), danach übernimmt der Job */
    public const REQUEST_BUDGET = 1.5;
    /** Zeitbudget pro Job-Lauf (auch Web-Cron), danach plant sich der Job neu ein */
    public const JOB_BUDGET = 25.0;

    /** Wie lange nach einem Abgleich derselbe Ordner nicht erneut geprüft wird */
    private const RECHECK_SECONDS = 15;

    /** Hartgrenze für Filecache-Zeilen (Bilder + Sidecars), wie im Grid */
    private const MAX_ROWS = 50000;

    private const CHUNK = 500;

    /** Feld in der Datei → Feld in der DB */
    private const FIELDS = ['rating' => 'rating', 'label' => 'color', 'pick' => 'pick'];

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
     * Gemerkten Stand einer gelöschten Datei entfernen.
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
        $todo = array_filter(
            $plan,
            static fn(string $sig, int $id): bool => ($seen[$id]['signature'] ?? null) !== $sig,
            ARRAY_FILTER_USE_BOTH,
        );

        $changed  = 0;
        $rest     = false;
        $deadline = $budget === null ? null : hrtime(true) + (int) ($budget * 1e9);
        foreach (array_chunk($todo, self::CHUNK, true) as $chunk) {
            $dbValues = $this->tagService->getMetadataBatch(array_map('strval', array_keys($chunk)));
            foreach ($chunk as $id => $sig) {
                if ($deadline !== null && hrtime(true) > $deadline) {
                    $rest = true;
                    break 2;
                }
                try {
                    $result = $this->syncFile($folder, $id, $sig, $settings, $seen[$id] ?? null, $dbValues[(string) $id]);
                } catch (\Throwable $e) {
                    // Nicht als gesehen merken → nächster Abgleich versucht es erneut
                    $this->logger->debug("StarRate XmpFolderSync: file {$id} skipped – " . $e->getMessage());
                    continue;
                }
                if ($result) {
                    $changed++;
                }
            }
        }

        if ($rest) {
            $argument = XmpFolderSyncJob::argument($userId, $folder->getId(), $recursive);
            if (!$this->jobList->has(XmpFolderSyncJob::class, $argument)) {
                $this->jobList->add(XmpFolderSyncJob::class, $argument);
            }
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
     * Liest eine geänderte Datei, übernimmt die Änderungen und merkt sich den Stand.
     *
     * @param array{signature: string, values: array|null}|null $seen
     * @param array{rating: int, color: string|null, pick: string} $db
     * @return bool ob die StarRate-Bewertung geändert wurde
     * @throws \RuntimeException wenn die Datei nicht gelesen werden kann (wird nicht gemerkt)
     */
    private function syncFile(Folder $folder, int $id, string $sig, array $settings, ?array $seen, array $db): bool
    {
        // Nicht auflösbar (z.B. per ACL für diesen User verborgen): nicht merken,
        // sonst sähe ein anderer User, der die Datei sieht, die Änderung nie.
        $file = $folder->getFirstNodeById($id);
        if (!$file instanceof File) {
            throw new \RuntimeException('not accessible here');
        }
        $store = $this->xmpStores->forFile($file, $settings);
        if ($store === null) {
            throw new \RuntimeException('no XMP store');
        }

        $values  = $store->readMetadataStrict($file);
        $changed = false;
        $merged  = self::mergeFromFile($values, $seen['values'] ?? null, $db);
        if ($merged !== null) {
            // Frisch lesen: eine Bewertung, die seit dem Batch-Lesen eingegangen ist,
            // darf nicht mit dem älteren Stand gemischt werden.
            $fresh = $this->tagService->getMetadata((string) $id);
            if ($fresh !== $db) {
                $merged = self::mergeFromFile($values, $seen['values'] ?? null, $fresh);
            }
            if ($merged !== null) {
                $this->tagService->setMetadata((string) $id, $merged);
                $changed = true;
            }
        }
        $this->markSeen($id, $sig, $values, $seen !== null);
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
     * Dreiwege-Abgleich: welche DB-Werte sich aus der Datei ergeben, oder null,
     * wenn nichts zu tun ist.
     *
     * @param array{rating: int, label: string|null, pick: string}      $file jetzt in der Datei
     * @param array{rating: int, label: string|null, pick: string}|null $prev beim letzten Abgleich in der Datei; null = unbekannt
     * @param array{rating: int, color: string|null, pick: string}      $db
     * @return array{rating: int, color: string|null, pick: string}|null
     */
    public static function mergeFromFile(array $file, ?array $prev, array $db): ?array
    {
        if (!self::hasData($file)) {
            return null;
        }
        if ($prev === null) {
            return self::valuesToApply($file, $db, true);
        }
        $merged = $db;
        foreach (self::FIELDS as $fileField => $dbField) {
            if ($file[$fileField] !== $prev[$fileField]) {
                $merged[$dbField] = $file[$fileField];
            }
        }
        return $merged === $db ? null : $merged;
    }

    /**
     * Welche Werte aus der Datei in die DB gehören — oder null, wenn nichts zu tun ist.
     * Regel der Loupe (RatingController): die Datei gewinnt, wenn sie etwas enthält.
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
        if (!self::hasData($xmp)) {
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

    private static function hasData(array $xmp): bool
    {
        return $xmp['rating'] > 0 || $xmp['label'] !== null || $xmp['pick'] !== 'none';
    }

    /**
     * Bilder (JPEG, RAW) und — nur wenn RAW-Sidecars gelten — XMP-Sidecars im
     * Ordner, direkt aus dem Filecache, ohne Node-Objekte. Rekursiv wie die
     * Grid-Ansicht: nur der Storage des Ordners, versteckte Ordner ausgenommen.
     *
     * @return list<array{fileid: int|string, parent: int|string, name: string, etag: string, mimetype: string}>
     */
    protected function fetchRows(Folder $folder, bool $recursive, array $settings): array
    {
        $sidecars = !empty($settings['show_raw']) && !empty($settings['write_raw_sidecar']);
        $mimes    = XmpStoreResolver::JPEG_MIME;
        if ($sidecars) {
            $mimes[] = RawPreviewExtractor::MIME;
        }

        $qb = $this->db->getQueryBuilder();
        $byMime = $qb->expr()->in('mt.mimetype', $qb->createNamedParameter($mimes, IQueryBuilder::PARAM_STR_ARRAY));
        $qb->select('fc.fileid', 'fc.parent', 'fc.name', 'fc.etag', 'mt.mimetype')
            ->from('filecache', 'fc')
            ->innerJoin('fc', 'mimetypes', 'mt', $qb->expr()->eq('mt.id', 'fc.mimetype'))
            ->where($sidecars
                ? $qb->expr()->orX($byMime, $qb->expr()->iLike('fc.name', $qb->createNamedParameter('%.xmp')))
                : $byMime)
            // Feste Reihenfolge: greift MAX_ROWS, fallen immer dieselben Zeilen weg
            ->orderBy('fc.fileid')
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
     * @return array<int, array{signature: string, values: array{rating: int, label: string|null, pick: string}|null}>
     */
    protected function loadSeen(array $fileIds): array
    {
        $seen = [];
        foreach (array_chunk($fileIds, self::CHUNK) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('file_id', 'signature', 'file_rating', 'file_label', 'file_pick')
                ->from(self::TABLE)
                ->where($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                $seen[(int) $row['file_id']] = [
                    'signature' => (string) $row['signature'],
                    // Zeilen eines Vorab-Builds ohne Werte gelten als erster Kontakt
                    'values'    => $row['file_rating'] === null || $row['file_pick'] === null ? null : [
                        'rating' => (int) $row['file_rating'],
                        'label'  => $row['file_label'] === null || $row['file_label'] === '' ? null : (string) $row['file_label'],
                        'pick'   => (string) $row['file_pick'],
                    ],
                ];
            }
            $result->closeCursor();
        }
        return $seen;
    }

    /**
     * @param array{rating: int, label: string|null, pick: string} $values
     */
    protected function markSeen(int $fileId, string $signature, array $values, bool $exists): void
    {
        $row = [
            'signature'   => $signature,
            'file_rating' => $values['rating'],
            'file_label'  => $values['label'],
            'file_pick'   => $values['pick'],
        ];
        if ($exists) {
            $qb = $this->db->getQueryBuilder();
            $qb->update(self::TABLE)
                ->set('signature', $qb->createNamedParameter($row['signature']))
                ->set('file_rating', $qb->createNamedParameter($row['file_rating'], IQueryBuilder::PARAM_INT))
                ->set('file_label', $qb->createNamedParameter($row['file_label'], $row['file_label'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
                ->set('file_pick', $qb->createNamedParameter($row['file_pick']))
                ->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
            if ($qb->executeStatement() > 0) {
                return;
            }
        }
        $this->db->insertIgnoreConflict(self::TABLE, ['file_id' => $fileId] + $row);
    }

    private function getCache(): ICache
    {
        // Ohne verteilten Cache ist createDistributed() ein Null-Cache — dann
        // bremst wenigstens der lokale Cache wiederholte Aufrufe auf diesem Server.
        return $this->cache ??= $this->cacheFactory->isAvailable()
            ? $this->cacheFactory->createDistributed('starrate-xmpsync')
            : $this->cacheFactory->createLocal('starrate-xmpsync');
    }
}
