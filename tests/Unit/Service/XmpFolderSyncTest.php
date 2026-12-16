<?php

declare(strict_types=1);

namespace OCA\StarRate\Tests\Unit\Service;

use OCA\StarRate\BackgroundJob\XmpFolderSyncJob;
use OCA\StarRate\Service\RawPreviewExtractor;
use OCA\StarRate\Service\TagService;
use OCA\StarRate\Service\XmpFolderSync;
use OCA\StarRate\Service\XmpStore;
use OCA\StarRate\Service\XmpStoreResolver;
use OCA\StarRate\Settings\UserSettings;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class XmpFolderSyncTest extends TestCase
{
    private const SETTINGS = ['write_xmp' => true, 'show_raw' => false, 'write_raw_sidecar' => true];
    private const RAW_SETTINGS = ['write_xmp' => true, 'show_raw' => true, 'write_raw_sidecar' => true];
    private const EMPTY_DB = ['rating' => 0, 'color' => null, 'pick' => 'none'];
    private const EMPTY_FILE = ['rating' => 0, 'label' => null, 'pick' => 'none'];

    /** @var TagService&MockObject */
    private TagService $tags;
    /** @var XmpStore&MockObject */
    private XmpStore $store;
    /** @var IJobList&MockObject */
    private IJobList $jobList;
    /** @var ICache&MockObject */
    private ICache $cache;
    /** @var Folder&MockObject */
    private Folder $folder;

    private array $settings = self::SETTINGS;
    /** @var array<string, array> DB-Stand je file_id */
    private array $db = [];
    /** @var array<string, array> DB-Stand beim erneuten Lesen direkt vor dem Schreiben */
    private array $freshDb = [];
    /** @var array<int, array|\Exception> XMP je file_id */
    private array $xmp = [];
    /** @var list<int> file_ids, die der Ordner nicht auflösen kann */
    private array $hidden = [];
    /** @var list<array{int, string, array, bool}> markSeen-Aufrufe */
    private array $marked = [];
    /** @var array<string, array> setMetadata-Aufrufe */
    private array $written = [];

    protected function setUp(): void
    {
        $this->tags = $this->createMock(TagService::class);
        $this->tags->method('getMetadataBatch')->willReturnCallback(function (array $ids): array {
            $out = [];
            foreach ($ids as $id) {
                $out[$id] = $this->db[$id] ?? self::EMPTY_DB;
            }
            return $out;
        });
        $this->tags->method('getMetadata')->willReturnCallback(
            fn(string $id): array => $this->freshDb[$id] ?? $this->db[$id] ?? self::EMPTY_DB
        );
        $this->tags->method('setMetadata')->willReturnCallback(function (string $id, array $values): void {
            $this->written[$id] = $values;
        });

        $this->store = $this->createMock(XmpStore::class);
        $this->store->method('readMetadataStrict')->willReturnCallback(function (File $file): array {
            $x = $this->xmp[$file->getId()] ?? self::EMPTY_FILE;
            if ($x instanceof \Exception) {
                throw $x;
            }
            return $x;
        });

        $this->jobList = $this->createMock(IJobList::class);
        $this->cache   = $this->createMock(ICache::class);

        $this->folder = $this->createMock(Folder::class);
        $this->folder->method('getId')->willReturn(42);
        $this->folder->method('getPath')->willReturn('/merlin/files/Bilder');
        $this->folder->method('getFirstNodeById')->willReturnCallback(function (int $id): ?File {
            if (in_array($id, $this->hidden, true)) {
                return null;
            }
            $file = $this->createMock(File::class);
            $file->method('getId')->willReturn($id);
            return $file;
        });
    }

    /**
     * @param list<array> $rows Filecache-Zeilen
     * @param array<int, array{signature: string, values: array|null}> $seen gemerkter Stand
     */
    private function sync(array $rows, array $seen = []): XmpFolderSync&MockObject
    {
        $settings = $this->createMock(UserSettings::class);
        $settings->method('getSettings')->willReturnCallback(fn() => $this->settings);

        $resolver = $this->createMock(XmpStoreResolver::class);
        $resolver->method('forFile')->willReturn($this->store);

        $cacheFactory = $this->createMock(ICacheFactory::class);
        $cacheFactory->method('isAvailable')->willReturn(true);
        $cacheFactory->method('createDistributed')->willReturn($this->cache);

        $sync = $this->getMockBuilder(XmpFolderSync::class)
            ->setConstructorArgs([
                $this->createMock(IDBConnection::class),
                $this->tags,
                $resolver,
                $settings,
                $this->jobList,
                $cacheFactory,
                $this->createMock(LoggerInterface::class),
            ])
            ->onlyMethods(['fetchRows', 'loadSeen', 'markSeen'])
            ->getMock();
        $sync->method('fetchRows')->willReturn($rows);
        $sync->method('loadSeen')->willReturnCallback(
            fn(array $ids): array => array_intersect_key($seen, array_flip($ids))
        );
        $sync->method('markSeen')->willReturnCallback(function (int $id, string $sig, array $values, bool $exists): void {
            $this->marked[] = [$id, $sig, $values, $exists];
        });
        return $sync;
    }

    private static function row(int $id, string $name, string $etag, string $mime = 'image/jpeg', int $parent = 42): array
    {
        return ['fileid' => (string) $id, 'parent' => (string) $parent, 'name' => $name, 'etag' => $etag, 'mimetype' => $mime];
    }

    private static function seen(string $sig, ?array $values): array
    {
        return ['signature' => $sig, 'values' => $values];
    }

    // ─── plan() ───────────────────────────────────────────────────────────────

    public function testPlanUsesJpegEtag(): void
    {
        $plan = XmpFolderSync::plan([
            self::row(1, 'a.jpg', 'e1'),
            self::row(2, 'b.png', 'e2', 'image/png'),
        ], self::SETTINGS);

        $this->assertSame([1 => 'j:e1'], $plan);
    }

    public function testPlanUsesSidecarForRaw(): void
    {
        $rows = [
            self::row(1, 'IMG_1.CR3', 'raw', RawPreviewExtractor::MIME),
            self::row(2, 'IMG_1.CR3.xmp', 'dt', 'application/octet-stream'),
            self::row(3, 'IMG_1.xmp', 'lr', 'application/octet-stream'),
            self::row(4, 'IMG_2.CR3', 'raw', RawPreviewExtractor::MIME),
            self::row(5, 'IMG_3.DNG', 'raw', RawPreviewExtractor::MIME),
            // Sidecar mit gleichem Namen in einem anderen Ordner zählt nicht
            self::row(6, 'IMG_2.xmp', 'other', 'application/octet-stream', 99),
        ];

        $this->assertSame(
            [1 => 's:3:lr', 4 => 's:-'],
            XmpFolderSync::plan($rows, self::RAW_SETTINGS),
        );
    }

    public function testPlanSignatureFollowsSidecarSwap(): void
    {
        $raw = self::row(1, 'IMG_1.CR3', 'raw', RawPreviewExtractor::MIME);

        // Nur das darktable-Sidecar, dann kommt ein Lightroom-Sidecar dazu
        $before = XmpFolderSync::plan([$raw, self::row(2, 'IMG_1.CR3.xmp', 'dt', 'x')], self::RAW_SETTINGS);
        $after  = XmpFolderSync::plan([$raw, self::row(2, 'IMG_1.CR3.xmp', 'dt', 'x'), self::row(3, 'IMG_1.xmp', 'lr', 'x')], self::RAW_SETTINGS);

        $this->assertSame([1 => 's:2:dt'], $before);
        $this->assertSame([1 => 's:3:lr'], $after);
    }

    public function testPlanIgnoresRawWithoutRawSettings(): void
    {
        $rows = [self::row(1, 'IMG_1.NEF', 'raw', RawPreviewExtractor::MIME), self::row(2, 'IMG_1.xmp', 'x', 'text/plain')];

        $this->assertSame([], XmpFolderSync::plan($rows, self::SETTINGS));
    }

    // ─── mergeFromFile() / valuesToApply() ────────────────────────────────────

    public function testEmptyFileNeverClearsRatings(): void
    {
        $db = ['rating' => 4, 'color' => 'Red', 'pick' => 'pick'];

        $this->assertNull(XmpFolderSync::valuesToApply(self::EMPTY_FILE, $db));
        $this->assertNull(XmpFolderSync::mergeFromFile(self::EMPTY_FILE, ['rating' => 4, 'label' => 'Red', 'pick' => 'pick'], $db));
    }

    public function testLoupeRuleFileWinsWhenDifferent(): void
    {
        $xmp = ['rating' => 0, 'label' => null, 'pick' => 'reject'];

        $this->assertSame(
            ['rating' => 0, 'color' => null, 'pick' => 'reject'],
            XmpFolderSync::valuesToApply($xmp, ['rating' => 4, 'color' => 'Red', 'pick' => 'none']),
        );
    }

    public function testFirstContactOnlyFillsGaps(): void
    {
        $file = ['rating' => 5, 'label' => null, 'pick' => 'none'];

        $this->assertNull(XmpFolderSync::mergeFromFile($file, null, ['rating' => 0, 'color' => 'Blue', 'pick' => 'none']));
        $this->assertSame(
            ['rating' => 5, 'color' => null, 'pick' => 'none'],
            XmpFolderSync::mergeFromFile($file, null, self::EMPTY_DB),
        );
    }

    public function testUnchangedFileValuesKeepNewerStarRateRating(): void
    {
        // StarRate hat 4★ (XMP-Schreiben gescheitert), die Datei steht noch auf 2★ —
        // ein neuer ETag ohne geänderte Bewertung (Keywords, Re-Upload) ändert nichts.
        $file = ['rating' => 2, 'label' => null, 'pick' => 'none'];

        $this->assertNull(XmpFolderSync::mergeFromFile($file, $file, ['rating' => 4, 'color' => null, 'pick' => 'none']));
    }

    public function testOnlyChangedFieldsAreTaken(): void
    {
        $prev = ['rating' => 2, 'label' => 'Red', 'pick' => 'none'];
        $file = ['rating' => 2, 'label' => null, 'pick' => 'reject'];   // Farbe entfernt, Reject gesetzt

        $this->assertSame(
            ['rating' => 4, 'color' => null, 'pick' => 'reject'],
            XmpFolderSync::mergeFromFile($file, $prev, ['rating' => 4, 'color' => 'Red', 'pick' => 'none']),
        );
    }

    // ─── syncFolder() ─────────────────────────────────────────────────────────

    public function testNewFileFillsEmptyRating(): void
    {
        $this->xmp[1] = ['rating' => 0, 'label' => null, 'pick' => 'reject'];

        $changed = $this->sync([self::row(1, 'a.jpg', 'e1')])->syncFolder('merlin', $this->folder, false);

        $this->assertSame(1, $changed);
        $this->assertSame(['1' => ['rating' => 0, 'color' => null, 'pick' => 'reject']], $this->written);
        $this->assertSame([[1, 'j:e1', $this->xmp[1], false]], $this->marked);
    }

    public function testNewFileKeepsExistingStarRateRating(): void
    {
        $this->db['1']  = ['rating' => 2, 'color' => null, 'pick' => 'none'];
        $this->xmp[1] = ['rating' => 5, 'label' => null, 'pick' => 'none'];

        $changed = $this->sync([self::row(1, 'a.jpg', 'e1')])->syncFolder('merlin', $this->folder, false);

        $this->assertSame(0, $changed);
        $this->assertSame([], $this->written);
        $this->assertSame([[1, 'j:e1', $this->xmp[1], false]], $this->marked);
    }

    public function testChangedFileWins(): void
    {
        $this->db['1']  = ['rating' => 2, 'color' => null, 'pick' => 'none'];
        $this->xmp[1] = ['rating' => 5, 'label' => 'Red', 'pick' => 'none'];

        $changed = $this->sync([self::row(1, 'a.jpg', 'e2')], [1 => self::seen('j:e1', ['rating' => 2, 'label' => null, 'pick' => 'none'])])
            ->syncFolder('merlin', $this->folder, false);

        $this->assertSame(1, $changed);
        $this->assertSame(['1' => ['rating' => 5, 'color' => 'Red', 'pick' => 'none']], $this->written);
        $this->assertSame([[1, 'j:e2', $this->xmp[1], true]], $this->marked);
    }

    public function testRowWithoutValuesCountsAsFirstContact(): void
    {
        $this->db['1']  = ['rating' => 2, 'color' => null, 'pick' => 'none'];
        $this->xmp[1] = ['rating' => 5, 'label' => null, 'pick' => 'none'];

        $changed = $this->sync([self::row(1, 'a.jpg', 'e2')], [1 => self::seen('j:e1', null)])
            ->syncFolder('merlin', $this->folder, false);

        $this->assertSame(0, $changed);
        $this->assertSame([[1, 'j:e2', $this->xmp[1], true]], $this->marked);
    }

    public function testRatingArrivingDuringSyncIsNotOverwritten(): void
    {
        // Batch sah noch die leere DB; kurz vor dem Schreiben hat jemand 3★ vergeben
        $this->xmp[1]       = ['rating' => 5, 'label' => null, 'pick' => 'none'];
        $this->freshDb['1'] = ['rating' => 3, 'color' => null, 'pick' => 'none'];

        $this->assertSame(0, $this->sync([self::row(1, 'a.jpg', 'e1')])->syncFolder('merlin', $this->folder, false));
        $this->assertSame([], $this->written);
    }

    public function testUnchangedFileIsNotRead(): void
    {
        $this->store->expects($this->never())->method('readMetadataStrict');

        $changed = $this->sync([self::row(1, 'a.jpg', 'e1')], [1 => self::seen('j:e1', self::EMPTY_FILE)])
            ->syncFolder('merlin', $this->folder, false);

        $this->assertSame(0, $changed);
        $this->assertSame([], $this->marked);
    }

    public function testDisabledXmpDoesNothing(): void
    {
        $this->settings = ['write_xmp' => false] + self::SETTINGS;
        $sync = $this->sync([self::row(1, 'a.jpg', 'e1')]);
        $sync->expects($this->never())->method('fetchRows');

        $this->assertSame(0, $sync->syncFolder('merlin', $this->folder, false));
    }

    public function testRecentlyCheckedFolderIsSkipped(): void
    {
        $this->cache->method('get')->willReturn(1);
        $sync = $this->sync([self::row(1, 'a.jpg', 'e1')]);
        $sync->expects($this->never())->method('fetchRows');

        $this->assertSame(0, $sync->syncFolder('merlin', $this->folder, true));
    }

    public function testJobIgnoresRecheckPause(): void
    {
        $this->cache->method('get')->willReturn(1);
        $this->cache->expects($this->never())->method('set');
        $this->xmp[1] = ['rating' => 1, 'label' => null, 'pick' => 'none'];

        $changed = $this->sync([self::row(1, 'a.jpg', 'e1')])
            ->syncFolder('merlin', $this->folder, true, XmpFolderSync::JOB_BUDGET, false);

        $this->assertSame(1, $changed);
    }

    public function testRestGoesToBackgroundJob(): void
    {
        $this->store->expects($this->never())->method('readMetadataStrict');
        $this->jobList->method('has')->willReturn(false);
        $this->jobList->expects($this->once())->method('add')
            ->with(XmpFolderSyncJob::class, ['user' => 'merlin', 'folder' => 42, 'recursive' => true]);

        $this->sync([self::row(1, 'a.jpg', 'e1'), self::row(2, 'b.jpg', 'e2')])
            ->syncFolder('merlin', $this->folder, true, 0.0);

        $this->assertSame([], $this->marked);
    }

    public function testPendingJobIsNotQueuedAgain(): void
    {
        $this->jobList->method('has')->willReturn(true);
        $this->jobList->expects($this->never())->method('add');

        $this->sync([self::row(1, 'a.jpg', 'e1')])->syncFolder('merlin', $this->folder, true, 0.0);
    }

    public function testUnreadableFileIsRetriedNextTime(): void
    {
        $this->xmp[1] = new \RuntimeException('locked');
        $this->xmp[2] = ['rating' => 3, 'label' => null, 'pick' => 'none'];

        $changed = $this->sync([self::row(1, 'a.jpg', 'e1'), self::row(2, 'b.jpg', 'e2')])
            ->syncFolder('merlin', $this->folder, false);

        $this->assertSame(1, $changed);
        $this->assertSame([[2, 'j:e2', $this->xmp[2], false]], $this->marked);
    }

    public function testFileHiddenFromThisUserIsNotMarked(): void
    {
        $this->hidden = [1];
        $this->xmp[1] = ['rating' => 3, 'label' => null, 'pick' => 'none'];

        $changed = $this->sync([self::row(1, 'a.jpg', 'e1')])->syncFolder('merlin', $this->folder, false);

        $this->assertSame(0, $changed);
        $this->assertSame([], $this->marked);
    }
}
