<?php

declare(strict_types=1);

namespace OCA\StarRate\Service;

/**
 * Der XMP-Stand einer Datei, einmal gelesen. Vergleich, Unlesbar-Prüfung und Patch
 * arbeiten alle auf genau diesen Bytes (XmpStore::readSnapshot / writeSnapshot) —
 * so kann ein zweiter, anders ausgehender Lesevorgang nie dazu führen, dass Werte
 * als „fehlend“ gelten und überschrieben werden.
 */
final class XmpSnapshot
{
    /**
     * @param string|null $content  Rohe Bytes des Stores: ganze JPEG-Datei bzw. Sidecar-Inhalt;
     *                              null = es gibt (noch) kein Sidecar
     * @param string      $packet   Das XMP-Paket daraus ('' wenn keins)
     * @param array{rating: int, label: string|null, pick: string} $metadata  Was StarRate darin liest
     *                              (beim JPEG inkl. EXIF-Rating, wenn das XMP kein xmp:Rating hat)
     */
    public function __construct(
        public readonly ?string $content,
        public readonly string $packet,
        public readonly array $metadata,
    ) {}
}
