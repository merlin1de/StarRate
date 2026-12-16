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
    /** @var array<int, array> XMP je file_id */
    private array $xmp = [];
    /** @var list<array{int, string, bool}> markSeen-Aufrufe */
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
        $this->tags->method('setMetadata')->willReturnCallback(function (string $id, array $values): void {
            $this->written[$id] = $values;
        });

        $this->store = $this->createMock(XmpStore::class);
        $this->store->method('readMetadata')->willReturnCallback(function (File $file): array {
            $x = $this->xmp[$file->getId()] ?? null;
            if ($x instanceof \Exception) {
                throw $x;
            }
            return $x ?? ['rating' => 0, 'label' => null, 'pick' => 'none'];
        });

        $this->jobList = $this->createMock(IJobList::class);
        $this->cache   = $this->createMock(ICache::class);

        $this->folder = $this->createMock(Folder::class);
        $this->folder->method('getId')->willReturn(42);
        $this->folder->method('getPath')->willReturn('/merlin/files/Bilder');
        $this->folder->method('getFirstNodeById')->willReturnCallback(function (int $id): File {
            $file = $this->createMock(File::class);
            $file->method('getId')->willReturn($id);
            return $file;
        });
    }

    /**
     * @param list<array> $rows Filecache-Zeilen
     * @param array<int, string> $seen gemerkte Signaturen
     */
    private function sync(array $rows, array $seen = []): XmpFolderSync&MockObject
    {
        $settings = $this->createMock(UserSettings::class);
        $settings->method('getSettings')->willReturnCallback(fn() => $this->settings);

        $resolver = $this->createMock(XmpStoreResolver::class);
        $resolver->method('forFile')->willReturn($this->store);

        $cacheFactory = $this->createMock(ICacheFactory::class);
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
        $sync->method('markSeen')->willReturnCallback(function (int $id, string $sig, bool $exists): void {
            $this->marked[] = [$id, $sig, $exists];
        });
        return $sync;
    }

    private static function row(int $id, string $name, string $etag, string $mime = 'image/jpeg', int $parent = 42): array
    {
        return ['fileid' => (string) $id, 'parent' => (string) $parent, 'name' => $name, 'etag' => $etag, 'mimetype' => $mime];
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

    public function testPlanIgnoresRawWithoutRawSettings(): void
    {
        $rows = [self::row(1, 'IMG_1.NEF', 'raw', RawPreviewExtractor::MIME), self::row(2, 'IMG_1.xmp', 'x', 'text/plain')];

        $this->assertSame([], XmpFolderSync::plan($rows, self::SETTINGS));
    }

    // ─── valuesToApply() ──────────────────────────────────────────────────────

    public function testEmptyFileNeverClearsRatings(): void
    {
        $xmp = ['rating' => 0, 'label' => null, 'pick' => 'none'];

        $this->assertNull(XmpFolderSync::valuesToApply($xmp, ['rating' => 4, 'color' => 'Red', 'pick' => 'pick']));
    }

    public function testEqualValuesNeedNoWrite(): void
    {
        $xmp = ['rating' => 3, 'label' => 'Green', 'pick' => 'none'];

        $this->assertNull(XmpFolderSync::valuesToApply($xmp, ['rating' => 3, 'color' => 'Green', 'pick' => 'none']));
    }

    public function testFileWinsWhenDifferent(): void
    {
        $xmp = ['rating' => 0, 'label' => null, 'pick' => 'reject'];

        $this->assertSame(
            ['rating' => 0, 'color' => null, 'pick' => 'reject'],
            XmpFolderSync::valuesToApply($xmp, ['rating' => 4, 'color' => 'Red', 'pick' => 'none']),
        );
    }

    public function testFillOnlyKeepsExistingRating(): void
    {
        $xmp = ['rating' => 5, 'label' => null, 'pick' => 'none'];

        $this->assertNull(XmpFolderSync::valuesToApply($xmp, ['rating' => 0, 'color' => 'Blue', 'pick' => 'none'], true));
        $this->assertSame(
            ['rating' => 5, 'color' => null, 'pick' => 'none'],
            XmpFolderSync::valuesToApply($xmp, self::EMPTY_DB, true),
        );
    }

    // ─── syncFolder() ─────────────────────────────────────────────────────────

    public function testNewFileFillsEmptyRating(): void
    {
        $this->xmp[1] = ['rating' => 0, 'label' => null, 'pick' => 'reject'];

        $changed = $this->sync([self::row(1, 'a.jpg', 'e1')])->syncFolder('merlin', $this->folder, false);

        $this->assertSame(1, $changed);
        $this->assertSame(['1' => ['rating' => 0, 'color' => null, 'pick' => 'reject']], $this->written);
        $this->assertSame([[1, 'j:e1', false]], $this->marked);
    }

    public function testNewFileKeepsExistingStarRateRating(): void
    {
        $this->db['1']  = ['rating' => 2, 'color' => null, 'pick' => 'none'];
        $this->xmp[1] = ['rating' => 5, 'label' => null, 'pick' => 'none'];

        $changed = $this->sync([self::row(1, 'a.jpg', 'e1')])->syncFolder('merlin', $this->folder, false);

        $this->assertSame(0, $changed);
        $this->assertSame([], $this->written);
        $this->assertSame([[1, 'j:e1', false]], $this->marked);
    }

    public function testChangedFileWins(): void
    {
        $this->db['1']  = ['rating' => 2, 'color' => null, 'pick' => 'none'];
        $this->xmp[1] = ['rating' => 5, 'label' => 'Red', 'pick' => 'none'];

        $changed = $this->sync([self::row(1, 'a.jpg', 'e2')], [1 => 'j:e1'])->syncFolder('merlin', $this->folder, false);

        $this->assertSame(1, $changed);
        $this->assertSame(['1' => ['rating' => 5, 'color' => 'Red', 'pick' => 'none']], $this->written);
        $this->assertSame([[1, 'j:e2', true]], $this->marked);
    }

    public function testUnchangedFileIsNotRead(): void
    {
        $this->store->expects($this->never())->method('readMetadata');

        $changed = $this->sync([self::row(1, 'a.jpg', 'e1')], [1 => 'j:e1'])->syncFolder('merlin', $this->folder, false);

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
        $this->store->expects($this->never())->method('readMetadata');
        $this->jobList->expects($this->once())->method('add')
            ->with(XmpFolderSyncJob::class, ['user' => 'merlin', 'folder' => 42, 'recursive' => true]);

        $this->sync([self::row(1, 'a.jpg', 'e1'), self::row(2, 'b.jpg', 'e2')])
            ->syncFolder('merlin', $this->folder, true, 0.0);

        $this->assertSame([], $this->marked);
    }

    public function testUnreadableFileIsRetriedNextTime(): void
    {
        $this->xmp[1] = new \RuntimeException('locked');
        $this->xmp[2] = ['rating' => 3, 'label' => null, 'pick' => 'none'];

        $changed = $this->sync([self::row(1, 'a.jpg', 'e1'), self::row(2, 'b.jpg', 'e2')])
            ->syncFolder('merlin', $this->folder, false);

        $this->assertSame(1, $changed);
        $this->assertSame([[2, 'j:e2', false]], $this->marked);
    }
}
