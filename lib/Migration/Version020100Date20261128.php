<?php

declare(strict_types=1);

namespace OCA\StarRate\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Adds the starrate_guest_activity table.
 *
 * One row per (share, guest, picture) a guest has rated and that has not been
 * reported yet. Rating the same picture again only bumps last_at, so the number
 * of rows is the number of distinct pictures. Rows are deleted once the summary
 * notification has been sent (see GuestActivityNotifier).
 */
class Version020100Date20261128 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, \Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if ($schema->hasTable('starrate_guest_activity')) {
            return null;
        }

        $table = $schema->createTable('starrate_guest_activity');

        $table->addColumn('id', Types::BIGINT, [
            'autoincrement' => true,
            'notnull'       => true,
            'unsigned'      => true,
        ]);
        $table->addColumn('token', Types::STRING, [
            'notnull' => true,
            'length'  => 64,
        ]);
        $table->addColumn('owner_id', Types::STRING, [
            'notnull' => true,
            'length'  => 64,
        ]);
        // Never empty: Oracle stores '' as NULL, so an unknown guest is stored
        // as GuestActivityStore::UNKNOWN_GUEST.
        $table->addColumn('guest_name', Types::STRING, [
            'notnull' => true,
            'length'  => 255,
        ]);
        $table->addColumn('file_id', Types::BIGINT, [
            'notnull'  => true,
            'unsigned' => true,
        ]);
        $table->addColumn('last_at', Types::INTEGER, [
            'notnull'  => true,
            'unsigned' => true,
        ]);

        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['token', 'guest_name', 'file_id'], 'starrate_gact_unique');

        return $schema;
    }

    public function postSchemaChange(IOutput $output, \Closure $schemaClosure, array $options): void
    {
        $output->info('StarRate: starrate_guest_activity table created.');
    }
}
