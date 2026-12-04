<?php

declare(strict_types=1);

namespace OCA\StarRate\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Legt die Tabelle starrate_guest_activity an.
 *
 * Eine Zeile pro (Share, Gast, Bild), das ein Gast bewertet hat und das noch nicht
 * gemeldet wurde. Erneutes Bewerten desselben Bildes aktualisiert nur last_at, die
 * Zeilenzahl ist also die Zahl der Bilder. Nach der Sammelmeldung werden die Zeilen
 * gelöscht (siehe GuestActivityNotifier).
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
        // Nie leer: Oracle speichert '' als NULL, ein unbekannter Gast wird daher
        // als GuestActivityStore::UNKNOWN_GUEST gespeichert.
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
