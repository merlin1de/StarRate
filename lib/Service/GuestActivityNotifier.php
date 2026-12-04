<?php

declare(strict_types=1);

namespace OCA\StarRate\Service;

use OCA\StarRate\AppInfo\Application;
use OCA\StarRate\BackgroundJob\GuestActivityNotifyJob;
use OCA\StarRate\Settings\UserSettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * Fasst Gast-Bewertungen zu einer Benachrichtigung pro Gast und Share zusammen
 * („Jane hat 50 Bilder bewertet") statt einer Meldung pro Klick.
 *
 * Ereignisgesteuert, ohne Polling:
 * 1. Jede Gast-Bewertung wird in starrate_guest_activity vermerkt (recordRating).
 * 2. Gibt es für Share + Gast noch keinen offenen Job, wird ein einmaliger Job
 *    in QUIET_SECONDS eingeplant.
 * 3. Der Job (process) plant sich neu, solange der Gast noch bewertet; sonst
 *    zählt er die Zeilen, schickt die Meldung und löscht die Zeilen.
 * Ohne Gast-Aktivität läuft nichts.
 */
class GuestActivityNotifier
{
    public const SUBJECT       = 'guest_rated';
    public const QUIET_SECONDS = 600;

    /**
     * Höchstens so viele eigene Gast-Töpfe pro Share. Ohne am Share hinterlegten
     * Namen kommt der Name vom Browser — wer bei jedem Klick einen neuen schickt,
     * landet ab hier im Sammel-Topf („Mehrere Gäste …“) statt das Postfach des
     * Owners mit Einzelmeldungen zu fluten.
     */
    public const MAX_GUESTS_PER_SHARE = 5;

    public function __construct(
        private readonly GuestActivityStore   $store,
        private readonly IJobList             $jobList,
        private readonly UserSettings         $userSettings,
        private readonly INotificationManager $notificationManager,
        private readonly ITimeFactory         $timeFactory,
        private readonly LoggerInterface      $logger,
    ) {}

    /**
     * Vom Gast bewertetes Bild vermerken und die Meldung einplanen.
     * Fehler werden nur geloggt — die Bewertung selbst darf daran nie scheitern.
     */
    public function recordRating(array $share, int $fileId, string $guestName): void
    {
        try {
            $token = (string) $share['token'];
            $guest = $this->bucketFor($token, $this->resolveGuestName($guestName, $share));
            $now   = $this->timeFactory->getTime();

            $this->store->touch($token, (string) $share['owner_id'], $guest, $fileId, $now);

            $argument = self::jobArgument($token, $guest);
            if (!$this->jobList->has(GuestActivityNotifyJob::class, $argument)) {
                $this->jobList->scheduleAfter(GuestActivityNotifyJob::class, $now + self::QUIET_SECONDS, $argument);
            }
        } catch (\Throwable $e) {
            $this->logger->error('StarRate GuestActivityNotifier: could not record guest rating – ' . $e->getMessage());
        }
    }

    /**
     * Job-Lauf für einen Gast eines Shares.
     *
     * @param array|null $share  null = Share wurde inzwischen gelöscht
     */
    public function process(?array $share, string $token, string $guest): void
    {
        $summary = $this->store->summary($token, $guest);
        if ($summary === null) {
            return;
        }

        $quietAt = $summary['last_at'] + self::QUIET_SECONDS;
        if ($share !== null && $quietAt > $this->timeFactory->getTime()) {
            // Gast ist noch dabei → nach seiner letzten Bewertung erneut prüfen.
            // Ein QueuedJob ist während seines Laufs schon aus der Liste entfernt.
            $this->jobList->scheduleAfter(GuestActivityNotifyJob::class, $quietAt, self::jobArgument($token, $guest));
            return;
        }

        // Erst die Zeilen löschen, dann melden: scheitert danach etwas, plant der Job
        // sich zwar neu, findet aber nichts mehr. Lieber eine Meldung verpassen, als
        // dieselbe Meldung zweimal schicken. Löscht der DELETE nichts, hat ein parallel
        // laufender Job (z.B. Wiederholung + neuer Job in zwei Cron-Prozessen) die
        // Zeilen schon übernommen und meldet selbst.
        $deleted = $this->store->deleteUpTo($token, $guest, $summary['last_at']);

        if ($deleted > 0 && $share !== null && $this->isEnabled($summary['owner_id'])) {
            $this->notify($summary['owner_id'], $share, $guest, $summary['count'], $summary['last_at']);
        }
    }

    /**
     * Share wurde gelöscht: offene Zeilen und die Meldungen im Glockensymbol entfernen
     * (sie verweisen sonst weiter auf den Ordner eines Links, den es nicht mehr gibt).
     * Noch eingeplante Jobs finden danach keine Zeilen mehr und tun nichts.
     */
    public function forgetShare(string $ownerId, string $token): void
    {
        try {
            $this->store->deleteShare($token);

            $n = $this->notificationManager->createNotification();
            $n->setApp(Application::APP_ID)
                ->setUser($ownerId)
                ->setObject('share', $token);
            $this->notificationManager->markProcessed($n);
        } catch (\Throwable $e) {
            $this->logger->warning('StarRate GuestActivityNotifier: could not clean up share – ' . $e->getMessage());
        }
    }

    /**
     * @return array{token: string, guest: string}
     */
    public static function jobArgument(string $token, string $guest): array
    {
        return ['token' => $token, 'guest' => $guest];
    }

    private function isEnabled(string $ownerId): bool
    {
        return (bool) ($this->userSettings->getSettings($ownerId)['notify_guest_activity'] ?? true);
    }

    /**
     * Gast-Name für die Meldung. Der Name im Rate-Request kommt vom Browser und ist
     * nicht vertrauenswürdig — hat der Share einen hinterlegten Namen, gilt immer der.
     * Sonst der Name vom Browser (Platzhalter 'Gast' / 'Guest' / leer sowie die
     * internen Platzhalter '-' / '*' → GuestActivityStore::UNKNOWN_GUEST).
     */
    private function resolveGuestName(string $name, array $share): string
    {
        $stored = trim((string) ($share['guest_name'] ?? ''));
        if ($stored !== '') {
            $name = $stored;
        } else {
            $name = trim($name);
            if (in_array(mb_strtolower($name), ['gast', 'guest'], true)) {
                $name = '';
            }
        }
        $name = mb_substr($name, 0, 255);
        // '-' / '*' sind die internen Platzhalter — als Name würde '*' direkt im
        // Sammel-Topf landen und an MAX_GUESTS_PER_SHARE vorbeigehen.
        if (in_array($name, [GuestActivityStore::UNKNOWN_GUEST, GuestActivityStore::MANY_GUESTS], true)) {
            $name = '';
        }
        return $name === '' ? GuestActivityStore::UNKNOWN_GUEST : $name;
    }

    /**
     * Neuer Name, aber der Share hat schon MAX_GUESTS_PER_SHARE offene Gast-Töpfe
     * → in den Sammel-Topf. Bekannte Namen behalten ihren Topf.
     */
    private function bucketFor(string $token, string $guest): string
    {
        $open = array_diff($this->store->guestsOf($token), [GuestActivityStore::MANY_GUESTS]);
        if (in_array($guest, $open, true) || count($open) < self::MAX_GUESTS_PER_SHARE) {
            return $guest;
        }
        return GuestActivityStore::MANY_GUESTS;
    }

    private function notify(string $ownerId, array $share, string $guest, int $count, int $lastAt): void
    {
        $path   = (string) ($share['nc_path'] ?? '');
        $folder = $path === '' ? '/' : basename($path);

        $n = $this->notificationManager->createNotification();
        $n->setApp(Application::APP_ID)
            ->setUser($ownerId)
            ->setDateTime(new \DateTime('@' . $lastAt))
            // Objekt-ID = Token, damit forgetShare() alle Meldungen des Shares findet
            ->setObject('share', (string) $share['token'])
            ->setSubject(self::SUBJECT, [
                // '' → Notifier zeigt „Ein Gast"; many → „Mehrere Gäste"
                'guest'  => in_array($guest, [GuestActivityStore::UNKNOWN_GUEST, GuestActivityStore::MANY_GUESTS], true) ? '' : $guest,
                'many'   => $guest === GuestActivityStore::MANY_GUESTS,
                'count'  => $count,
                'folder' => $folder,
                'path'   => $path,
            ]);
        $this->notificationManager->notify($n);
    }
}
