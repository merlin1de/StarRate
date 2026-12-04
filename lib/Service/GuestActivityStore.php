<?php

declare(strict_types=1);

namespace OCA\StarRate\Service;

use OCP\DB\Exception as DBException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Tabelle starrate_guest_activity: eine Zeile pro (Share, Gast, Bild), das der Gast
 * seit der letzten Benachrichtigung bewertet hat. Erneutes Bewerten desselben Bildes
 * aktualisiert nur last_at — die Zeilenzahl ist also die Zahl der bewerteten Bilder.
 */
class GuestActivityStore
{
    public const TABLE = 'starrate_guest_activity';

    /** Platzhalter für unbekannte Gäste — Oracle speichert '' als NULL. */
    public const UNKNOWN_GUEST = '-';

    /** Sammel-Topf, sobald ein Share zu viele verschiedene Gast-Namen hat (siehe GuestActivityNotifier). */
    public const MANY_GUESTS = '*';

    public function __construct(
        private readonly IDBConnection $db,
    ) {}

    /**
     * Bewertung eines Bildes vermerken (UPSERT auf token + guest_name + file_id).
     */
    public function touch(string $token, string $ownerId, string $guest, int $fileId, int $at): void
    {
        if ($this->update($token, $guest, $fileId, $at) > 0) {
            return;
        }

        try {
            $qb = $this->db->getQueryBuilder();
            $qb->insert(self::TABLE)
                ->values([
                    'token'      => $qb->createNamedParameter($token),
                    'owner_id'   => $qb->createNamedParameter($ownerId),
                    'guest_name' => $qb->createNamedParameter($guest),
                    'file_id'    => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
                    'last_at'    => $qb->createNamedParameter($at, IQueryBuilder::PARAM_INT),
                ])
                ->executeStatement();
        } catch (DBException $e) {
            if ($e->getReason() !== DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            // Race: paralleler Request hat dasselbe Bild gerade eingefügt.
            $this->update($token, $guest, $fileId, $at);
        }
    }

    /**
     * Anzahl Bilder, jüngste Aktivität und Owner der offenen Zeilen eines Gasts.
     *
     * @return array{count: int, last_at: int, owner_id: string}|null  null = nichts offen
     */
    public function summary(string $token, string $guest): ?array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'cnt'))
            ->selectAlias($qb->func()->max('last_at'), 'last_at')
            ->selectAlias($qb->func()->max('owner_id'), 'owner_id')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('token', $qb->createNamedParameter($token)))
            ->andWhere($qb->expr()->eq('guest_name', $qb->createNamedParameter($guest)));

        $result = $qb->executeQuery();
        $row    = $result->fetch();
        $result->closeCursor();

        $count = (int) ($row['cnt'] ?? 0);
        if ($count === 0) {
            return null;
        }
        return [
            'count'    => $count,
            'last_at'  => (int) $row['last_at'],
            'owner_id' => (string) $row['owner_id'],
        ];
    }

    /**
     * Gemeldete Zeilen löschen. Nur bis $lastAt, damit Bewertungen, die während
     * des Job-Laufs dazukamen, für die nächste Meldung erhalten bleiben.
     *
     * @return int Anzahl gelöschter Zeilen (0 = ein paralleler Lauf war schneller)
     */
    public function deleteUpTo(string $token, string $guest, int $lastAt): int
    {
        $qb = $this->db->getQueryBuilder();
        return $qb->delete(self::TABLE)
            ->where($qb->expr()->eq('token', $qb->createNamedParameter($token)))
            ->andWhere($qb->expr()->eq('guest_name', $qb->createNamedParameter($guest)))
            ->andWhere($qb->expr()->lte('last_at', $qb->createNamedParameter($lastAt, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    /**
     * Gast-Namen mit offenen Zeilen für diesen Share.
     *
     * @return list<string>
     */
    public function guestsOf(string $token): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->selectDistinct('guest_name')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('token', $qb->createNamedParameter($token)));

        $result = $qb->executeQuery();
        $names  = [];
        while (($name = $result->fetchOne()) !== false) {
            $names[] = (string) $name;
        }
        $result->closeCursor();
        return $names;
    }

    /**
     * Alle offenen Zeilen eines Shares löschen (Share wurde gelöscht).
     */
    public function deleteShare(string $token): void
    {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::TABLE)
            ->where($qb->expr()->eq('token', $qb->createNamedParameter($token)))
            ->executeStatement();
    }

    private function update(string $token, string $guest, int $fileId, int $at): int
    {
        $qb = $this->db->getQueryBuilder();
        return $qb->update(self::TABLE)
            ->set('last_at', $qb->createNamedParameter($at, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('token', $qb->createNamedParameter($token)))
            ->andWhere($qb->expr()->eq('guest_name', $qb->createNamedParameter($guest)))
            ->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }
}
