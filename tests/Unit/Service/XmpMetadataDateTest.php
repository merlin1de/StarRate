<?php

declare(strict_types=1);

namespace OCA\StarRate\Tests\Unit\Service;

use OCA\StarRate\Service\ExifService;
use OCA\StarRate\Service\XmpService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * xmp:MetadataDate: StarRate setzt das Datum, sobald sich Sterne, Farbe oder Pick
 * ändern. FlashView gleicht JPEG+RAW-Paare darüber ab (jüngeres Datum gewinnt);
 * ein stehengebliebenes Lightroom-Datum würde eine StarRate-Änderung verdecken.
 */
class XmpMetadataDateTest extends TestCase
{
    private const NOW     = 1797414067;            // 2026-12-16T09:41:07Z
    private const NOW_ISO = '2026-12-16T09:41:07Z';
    private const OLD_ISO = '2026-11-24T01:23:19+01:00';

    private ExifService $service;

    protected function setUp(): void
    {
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $this->service = new ExifService(new XmpService(), $this->createMock(LoggerInterface::class), $time);
    }

    /** Lightroom-Sidecar mit Entwicklung und altem Datum, Sterne/Farbe/Pick wie angegeben. */
    private static function lightroomSidecar(string $attrs = 'xmp:Rating="3" xmp:Label="Red"'): string
    {
        $old = self::OLD_ISO;
        return <<<XMP
<x:xmpmeta xmlns:x="adobe:ns:meta/" x:xmptk="Adobe XMP Core 7.0-c000">
 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
  <rdf:Description rdf:about=""
    xmlns:xmp="http://ns.adobe.com/xap/1.0/"
    xmlns:crs="http://ns.adobe.com/camera-raw-settings/1.0/"
    xmp:ModifyDate="2026-11-20T10:00:00+01:00"
    xmp:MetadataDate="{$old}"
    crs:Exposure2012="+0.35"
    {$attrs}>
  </rdf:Description>
 </rdf:RDF>
</x:xmpmeta>
XMP;
    }

    private static function dates(string $xmp): array
    {
        preg_match_all('/(?:xmp|xap):MetadataDate(?:\s*=\s*["\']([^"\']*)["\']|>([^<]*)<)/', $xmp, $m, PREG_SET_ORDER);
        return array_map(static fn(array $x) => ($x[1] ?? '') !== '' ? $x[1] : ($x[2] ?? ''), $m);
    }

    public static function changes(): array
    {
        return [
            'Sterne'        => [5, null, null],
            'Farbe'         => [null, 'Green', null],
            'Farbe entfernt' => [null, '', null],
            'Pick'          => [null, null, 'pick'],
        ];
    }

    /** @dataProvider changes */
    public function testChangeReplacesOldDateInSidecar(?int $rating, ?string $label, ?string $pick): void
    {
        $out = $this->service->writeMetadataToXmp(self::lightroomSidecar(), $rating, $label, $pick);

        $this->assertSame([self::NOW_ISO], self::dates($out), 'genau ein Datum, das neue');
        $this->assertStringContainsString('crs:Exposure2012="+0.35"', $out, 'Entwicklung bleibt');
        $this->assertStringContainsString('xmp:ModifyDate="2026-11-20T10:00:00+01:00"', $out, 'ModifyDate betrifft das Bild, nicht die Metadaten');
    }

    public function testSameValuesKeepOldDate(): void
    {
        // Gleiche Werte noch einmal schreiben (z.B. export-xmp, erneuter Klick) ist keine Änderung.
        $out = $this->service->writeMetadataToXmp(self::lightroomSidecar(), 3, 'Red', 'none');

        $this->assertSame([self::OLD_ISO], self::dates($out));
    }

    public function testLabelCaseIsNoChange(): void
    {
        // Lightroom DE schreibt „Rot“, StarRate liest Red — kein neues Datum nur wegen der Sprache.
        $out = $this->service->writeMetadataToXmp(self::lightroomSidecar('xmp:Rating="3" xmp:Label="Rot"'), 3, 'Red', null);

        $this->assertSame([self::OLD_ISO], self::dates($out));
    }

    public function testElementFormIsReplaced(): void
    {
        $xmp = <<<XMP
<x:xmpmeta xmlns:x="adobe:ns:meta/">
 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
  <rdf:Description rdf:about="" xmlns:xmp="http://ns.adobe.com/xap/1.0/">
   <xmp:Rating>2</xmp:Rating>
   <xmp:MetadataDate>2025-01-01T00:00:00Z</xmp:MetadataDate>
  </rdf:Description>
 </rdf:RDF>
</x:xmpmeta>
XMP;
        $out = $this->service->writeMetadataToXmp($xmp, 4);

        $this->assertSame([self::NOW_ISO], self::dates($out));
        $this->assertSame(4, $this->service->readMetadataFromXmp($out)['rating']);
    }

    public function testXapPrefixIsKept(): void
    {
        $xmp = <<<XMP
<x:xmpmeta xmlns:x="adobe:ns:meta/">
 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
  <rdf:Description rdf:about="" xmlns:xap="http://ns.adobe.com/xap/1.0/" xap:Rating="1" xap:MetadataDate="2025-01-01T00:00:00Z"/>
 </rdf:RDF>
</x:xmpmeta>
XMP;
        $out = $this->service->writeMetadataToXmp($xmp, 2);

        $this->assertStringContainsString('xap:MetadataDate="' . self::NOW_ISO . '"', $out);
        $this->assertSame([self::NOW_ISO], self::dates($out));
    }

    public function testNewSidecarGetsDate(): void
    {
        $out = $this->service->writeMetadataToXmp(null, 3, 'Blue', 'pick');

        $this->assertSame([self::NOW_ISO], self::dates($out));
        $this->assertSame(['rating' => 3, 'label' => 'Blue', 'pick' => 'pick'], $this->service->readMetadataFromXmp($out));
    }

    public function testJpegGetsDateOnChangeOnly(): void
    {
        $jpeg = file_get_contents(__DIR__ . '/../../fixtures/test_image_no_exif.jpg');

        $rated = $this->service->writeMetadataToContent($jpeg, 4);
        $this->assertSame([self::NOW_ISO], self::dates($rated));

        // Gleiche Sterne noch einmal mit späterer Uhrzeit: Datum bleibt stehen.
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW + 3600);
        $later = new ExifService(new XmpService(), $this->createMock(LoggerInterface::class), $time);

        $this->assertSame([self::NOW_ISO], self::dates($later->writeMetadataToContent($rated, 4)));
        $this->assertSame(['2026-12-16T10:41:07Z'], self::dates($later->writeMetadataToContent($rated, 5)));
    }

    public function testDateDoesNotDisturbReading(): void
    {
        $out = $this->service->writeMetadataToXmp(self::lightroomSidecar(), 5, 'Yellow', 'reject');

        $this->assertSame(['rating' => 5, 'label' => 'Yellow', 'pick' => 'reject'], $this->service->readMetadataFromXmp($out));
        $this->assertSame([], (new XmpService())->unreadableFields($out));
    }
}
