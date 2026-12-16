<?php

declare(strict_types=1);

namespace OCA\StarRate\Service;

use OCP\Files\File;

/**
 * Ein Ort, an dem die XMP-Bewertung einer Datei liegt: eingebettet im JPEG
 * (ExifService) oder als Sidecar neben einer RAW-Datei (SidecarService).
 *
 * Welcher Store für eine Datei gilt, entscheidet ausschließlich XmpStoreResolver.
 */
interface XmpStore
{
    /**
     * @return array{rating: int, label: string|null, pick: string}
     */
    public function readMetadata(File $file): array;

    /**
     * Wie readMetadata(), meldet einen Lesefehler aber nicht als „leer“ — für
     * Abläufe, die sich den gelesenen Stand merken (XmpFolderSync).
     *
     * @return array{rating: int, label: string|null, pick: string}
     * @throws \RuntimeException wenn nicht gelesen werden kann
     */
    public function readMetadataStrict(File $file): array;

    /**
     * Liest den XMP-Stand einmal vollständig (beim JPEG die ganze Datei, nicht nur
     * den Header) — für Abläufe, die vergleichen und danach genau diesen Stand
     * patchen (occ starrate:export-xmp).
     *
     * @throws \RuntimeException wenn nicht gelesen werden kann — nie „leer“ melden
     */
    public function readSnapshot(File $file): XmpSnapshot;

    /**
     * Patcht $snapshot (nicht die Datei neu lesen) und schreibt das Ergebnis.
     * Alle drei Werte sind explizit; nichts wird aus der DB aufgefüllt.
     *
     * @throws \RuntimeException wenn nicht geschrieben werden kann
     */
    public function writeSnapshot(
        File $file,
        XmpSnapshot $snapshot,
        int $rating,
        string $label,
        string $pick,
        string $lang = XmpService::LABEL_LANG_EN,
    ): void;

    /**
     * null = Feld unverändert lassen, '' (Label) bzw. 'none' (Pick) = entfernen.
     *
     * @throws \RuntimeException wenn nicht geschrieben werden kann
     */
    public function writeMetadata(
        File $file,
        ?int $rating = null,
        ?string $label = null,
        ?string $pick = null,
        string $lang = XmpService::LABEL_LANG_EN,
    ): void;
}
