<?php

declare(strict_types=1);

namespace OCA\StarRate\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Legt die Tabelle starrate_xmp_seen an (siehe XmpFolderSync): pro Bild der zuletzt
 * abgeglichene Stand seines XMP-Trägers (ETag von JPEG bzw. Sidecar) und die Werte,
 * die damals in der Datei standen.
 *
 * Ergänzt die Wert-Spalten auch in einer Tabelle, die ein Vorab-Build von 1.4.8
 * ohne sie angelegt hat.
 */
class Version020200Date20261217 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, \Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema  = $schemaClosure();
        $changed = false;

        if ($schema->hasTable('starrate_xmp_seen')) {
            $table = $schema->getTable('starrate_xmp_seen');
        } else {
            $table = $schema->createTable('starrate_xmp_seen');
            $table->addColumn('file_id', Types::BIGINT, [
                'notnull'  => true,
                'unsigned' => true,
            ]);
            // 'j:<etag>' (JPEG), 's:<sidecar-id>:<etag>' oder 's:-' (RAW)
            $table->addColumn('signature', Types::STRING, [
                'notnull' => true,
                'length'  => 128,
            ]);
            $table->setPrimaryKey(['file_id']);
            $changed = true;
        }

        // Werte aus der Datei beim letzten Abgleich; file_rating NULL = unbekannt
        $columns = [
            'file_rating' => [Types::SMALLINT, ['notnull' => false]],
            'file_label'  => [Types::STRING, ['notnull' => false, 'length' => 32]],
            'file_pick'   => [Types::STRING, ['notnull' => false, 'length' => 16]],
        ];
        foreach ($columns as $name => [$type, $opts]) {
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, $type, $opts);
                $changed = true;
            }
        }

        return $changed ? $schema : null;
    }
}
