<?php

declare(strict_types=1);

namespace OCA\StarRate\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Legt die Tabelle starrate_xmp_seen an: pro Bild der zuletzt abgeglichene Stand
 * seines XMP-Trägers (ETag von JPEG bzw. Sidecar), siehe XmpFolderSync.
 */
class Version020200Date20261216 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, \Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if ($schema->hasTable('starrate_xmp_seen')) {
            return null;
        }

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

        return $schema;
    }
}
