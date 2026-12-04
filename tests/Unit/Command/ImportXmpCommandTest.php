<?php

declare(strict_types=1);

namespace OCA\StarRate\Tests\Unit\Command;

use OCA\StarRate\Command\ImportXmpCommand;
use OCA\StarRate\Service\ExifService;
use OCA\StarRate\Service\RawPreviewExtractor;
use OCA\StarRate\Service\SidecarService;
use OCA\StarRate\Service\TagService;
use OCA\StarRate\Service\XmpService;
use Psr\Log\LoggerInterface;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * occ starrate:import-xmp — vor allem Pick/Reject (#128): Der Import las xmpDM:pick,
 * schrieb es aber nie in die Tag-Datenbank.
 */
class ImportXmpCommandTest extends TestCase
{
    private const EMPTY_DB = ['rating' => 0, 'color' => null, 'pick' => 'none'];

    private ExifService&MockObject $exif;
    private SidecarService&MockObject $sidecars;
    /** @var array<string, array{rating: int, label: string|null, pick: string}> Sidecar-XMP pro RAW-Name */
    private array $sidecarXmp = [];
    private TagService&MockObject $tags;
    private Folder&MockObject $folder;
    private IRootFolder&MockObject $root;

    /** @var array<string, array{rating: int, label: string|null, pick: string}> XMP pro Dateiname */
    private array $xmp = [];
    /** @var array<string, array{rating: int, color: string|null, pick: string}> DB-Stand pro fileId */
    private array $db = [];
    /** @var list<array{0: string, 1: array}> setMetadata-Aufrufe */
    private array $written = [];

    protected function setUp(): void
    {
        $this->exif = $this->createMock(ExifService::class);
        $this->exif->method('readMetadata')->willReturnCallback(
            fn(File $f) => $this->xmp[$f->getName()] ?? ['rating' => 0, 'label' => null, 'pick' => 'none']
        );

        $this->sidecars = $this->createMock(SidecarService::class);
        $this->sidecars->method('readMetadata')->willReturnCallback(
            fn(File $f) => $this->sidecarXmp[$f->getName()] ?? ['rating' => 0, 'label' => null, 'pick' => 'none']
        );

        $this->tags = $this->createMock(TagService::class);
        $this->tags->method('getMetadata')->willReturnCallback(
            fn(string $id) => $this->db[$id] ?? self::EMPTY_DB
        );
        $this->tags->method('setMetadata')->willReturnCallback(
            function (string $id, array $data): void { $this->written[] = [$id, $data]; }
        );

        $this->folder = $this->createMock(Folder::class);
        $this->folder->method('getPath')->willReturn('/admin/files/Photos');

        $userFolder = $this->createMock(Folder::class);
        $userFolder->method('getPath')->willReturn('/admin/files');
        $userFolder->method('get')->with('Photos')->willReturn($this->folder);

        $this->root = $this->createMock(IRootFolder::class);
        $this->root->method('getUserFolder')->with('admin')->willReturn($userFolder);
    }

    /** Legt die Dateien des Testordners an: [Dateiname => fileId]. */
    private function files(array $names): void
    {
        $files = [];
        foreach ($names as $name => $id) {
            $f = $this->createMock(File::class);
            $f->method('getName')->willReturn($name);
            $f->method('getId')->willReturn($id);
            $f->method('getMimeType')->willReturn(match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
                'jpg', 'jpeg'        => 'image/jpeg',
                'nef', 'cr3', 'dng'  => RawPreviewExtractor::MIME,
                'png'                => 'image/png',
                default              => 'application/octet-stream',
            });
            $files[] = $f;
        }
        $this->folder->method('getDirectoryListing')->willReturn($files);
    }

    private function users(bool $exists = true): IUserManager
    {
        $users = $this->createMock(IUserManager::class);
        $users->method('userExists')->willReturn($exists);
        return $users;
    }

    private function import(array $options = []): string
    {
        $tester = new CommandTester(new ImportXmpCommand($this->root, $this->exif, $this->tags, $this->sidecars, $this->users()));
        $tester->execute(
            ['nc-path' => '/Photos', '--user' => 'admin'] + $options,
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]
        );
        $this->assertSame(0, $tester->getStatusCode());
        return $tester->getDisplay();
    }

    public function testImportsFileThatOnlyHasAPick(): void
    {
        $this->files(['pick_only.jpg' => 11]);
        $this->xmp['pick_only.jpg'] = ['rating' => 0, 'label' => null, 'pick' => 'pick'];

        $out = $this->import();

        $this->assertSame([['11', ['rating' => 0, 'color' => null, 'pick' => 'pick']]], $this->written);
        $this->assertStringContainsString('pick=pick', $out);
        $this->assertStringContainsString('1 imported, 0 skipped (already rated), 0 without XMP', $out);
    }

    public function testImportsRejectTogetherWithRatingAndLabel(): void
    {
        $this->files(['reject.jpg' => 12]);
        $this->xmp['reject.jpg'] = ['rating' => 3, 'label' => 'Red', 'pick' => 'reject'];

        $this->import();

        $this->assertSame([['12', ['rating' => 3, 'color' => 'Red', 'pick' => 'reject']]], $this->written);
    }

    public function testExistingPickCountsAsAlreadyRated(): void
    {
        $this->files(['db_pick.jpg' => 13]);
        $this->xmp['db_pick.jpg'] = ['rating' => 5, 'label' => null, 'pick' => 'none'];
        $this->db['13']           = ['rating' => 0, 'color' => null, 'pick' => 'pick'];

        $out = $this->import();

        $this->assertSame([], $this->written, 'Pick aus der DB darf ohne --overwrite nicht verloren gehen');
        $this->assertStringContainsString('skip  db_pick.jpg (already rated: 0★ — pick=pick)', $out);
        $this->assertStringContainsString('0 imported, 1 skipped (already rated)', $out);
    }

    public function testOverwriteLetsXmpWinIncludingAMissingPick(): void
    {
        $this->files(['db_pick.jpg' => 13]);
        $this->xmp['db_pick.jpg'] = ['rating' => 5, 'label' => null, 'pick' => 'none'];
        $this->db['13']           = ['rating' => 0, 'color' => null, 'pick' => 'pick'];

        $this->import(['--overwrite' => true]);

        // Wie bei Sternen und Farbe: mit --overwrite ist das XMP maßgeblich, 'none' entfernt den Pick.
        $this->assertSame([['13', ['rating' => 5, 'color' => null, 'pick' => 'none']]], $this->written);
    }

    public function testDryRunWritesNothing(): void
    {
        $this->files(['pick_only.jpg' => 11]);
        $this->xmp['pick_only.jpg'] = ['rating' => 0, 'label' => null, 'pick' => 'pick'];

        $out = $this->import(['--dry-run' => true]);

        $this->assertSame([], $this->written);
        $this->assertStringContainsString('import pick_only.jpg  rating=0  label=—  pick=pick', $out);
        $this->assertStringContainsString('[dry-run] Done: 1 imported', $out);
    }

    public function testFileWithoutRatingLabelOrPickIsSkippedAsNoXmp(): void
    {
        $this->files(['plain.jpg' => 14]);
        $this->tags->expects($this->never())->method('getMetadata');

        $out = $this->import();

        $this->assertSame([], $this->written);
        $this->assertStringContainsString('0 imported, 0 skipped (already rated), 1 without XMP', $out);
    }

    // ─── RAW-Sidecars ────────────────────────────────────────────────────────

    public function testImportsRatingsFromRawSidecars(): void
    {
        $this->files(['DSC_0001.NEF' => 21, 'IMG_0002.CR3' => 22]);
        $this->sidecarXmp['DSC_0001.NEF'] = ['rating' => 4, 'label' => 'Green', 'pick' => 'pick'];
        $this->sidecarXmp['IMG_0002.CR3'] = ['rating' => 2, 'label' => null, 'pick' => 'none'];
        $this->exif->expects($this->never())->method('readMetadata');

        $out = $this->import();

        $this->assertSame([
            ['21', ['rating' => 4, 'color' => 'Green', 'pick' => 'pick']],
            ['22', ['rating' => 2, 'color' => null, 'pick' => 'none']],
        ], $this->written);
        $this->assertStringContainsString('import DSC_0001.NEF  rating=4  label=Green  pick=pick', $out);
        $this->assertStringContainsString('2 imported, 0 skipped (already rated), 0 without XMP, 0 unsupported', $out);
    }

    public function testRawWithoutSidecarCountsAsNoXmp(): void
    {
        $this->files(['DSC_0003.NEF' => 23]);

        $out = $this->import();

        $this->assertSame([], $this->written);
        $this->assertStringContainsString('1 without XMP', $out);
    }

    public function testExistingRatingProtectsRawWithoutOverwrite(): void
    {
        $this->files(['DSC_0001.NEF' => 21]);
        $this->sidecarXmp['DSC_0001.NEF'] = ['rating' => 4, 'label' => null, 'pick' => 'none'];
        $this->db['21'] = ['rating' => 1, 'color' => null, 'pick' => 'none'];

        $this->import();
        $this->assertSame([], $this->written);

        $this->import(['--overwrite' => true]);
        $this->assertSame([['21', ['rating' => 4, 'color' => null, 'pick' => 'none']]], $this->written);
    }

    public function testDngPngAndSidecarFilesAreNotImported(): void
    {
        // DNG trägt sein XMP in der Datei, nicht im Sidecar (siehe SidecarService)
        $this->files(['DSC_0004.DNG' => 24, 'scan.png' => 25, 'DSC_0001.xmp' => 26]);
        $this->sidecars->expects($this->never())->method('readMetadata');
        $this->exif->expects($this->never())->method('readMetadata');

        $out = $this->import();

        $this->assertStringContainsString('Scanning 2 files', $out, 'sidecars are read through their RAW');
        $this->assertStringContainsString('0 without XMP, 2 unsupported, 0 errors', $out);
    }

    public function testReadsALightroomSidecarWithTheRealServices(): void
    {
        $xmpContent = <<<XMP
<x:xmpmeta xmlns:x="adobe:ns:meta/">
 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
  <rdf:Description rdf:about=""
    xmlns:xmp="http://ns.adobe.com/xap/1.0/"
    xmlns:xmpDM="http://ns.adobe.com/xmp/1.0/DynamicMedia/"
    xmlns:crs="http://ns.adobe.com/camera-raw-settings/1.0/"
    crs:Exposure2012="+0.35"
    xmp:Rating="3"
    xmp:Label="Red"
    xmpDM:pick="1">
  </rdf:Description>
 </rdf:RDF>
</x:xmpmeta>
XMP;
        $sidecar = $this->createMock(File::class);
        $sidecar->method('getName')->willReturn('DSC_0005.xmp');
        $sidecar->method('getContent')->willReturn($xmpContent);

        $parent = $this->createMock(Folder::class);
        $parent->method('getId')->willReturn(99);
        $parent->method('get')->willReturnCallback(function (string $name) use ($sidecar) {
            if ($name === 'DSC_0005.xmp') {
                return $sidecar;
            }
            throw new \OCP\Files\NotFoundException();
        });

        $raw = $this->createMock(File::class);
        $raw->method('getName')->willReturn('DSC_0005.NEF');
        $raw->method('getId')->willReturn(27);
        $raw->method('getMimeType')->willReturn(RawPreviewExtractor::MIME);
        $raw->method('getParent')->willReturn($parent);
        $this->folder->method('getDirectoryListing')->willReturn([$raw, $sidecar]);

        $logger = $this->createMock(LoggerInterface::class);
        $exif   = new ExifService(new XmpService(), $logger);
        $tester = new CommandTester(new ImportXmpCommand(
            $this->root, $exif, $this->tags, new SidecarService($exif, $this->tags, $logger), $this->users()
        ));
        $tester->execute(['nc-path' => '/Photos', '--user' => 'admin']);

        $this->assertSame([['27', ['rating' => 3, 'color' => 'Red', 'pick' => 'pick']]], $this->written);
    }

    public function testUnknownUserFailsWithoutStackTrace(): void
    {
        $this->root->expects($this->never())->method('getUserFolder');
        $tester = new CommandTester(new ImportXmpCommand(
            $this->root, $this->exif, $this->tags, $this->sidecars, $this->users(false)
        ));
        $tester->execute(['nc-path' => '/Photos', '--user' => 'admni']);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('User not found: admni', $tester->getDisplay());
    }
}
