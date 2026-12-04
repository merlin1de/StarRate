<?php

declare(strict_types=1);

namespace OCA\StarRate\Tests\Unit\Service;

use OCA\StarRate\BackgroundJob\GuestActivityNotifyJob;
use OCA\StarRate\Service\GuestActivityNotifier;
use OCA\StarRate\Service\GuestActivityStore;
use OCA\StarRate\Settings\UserSettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GuestActivityNotifierTest extends TestCase
{
    private const OWNER = 'photographer1';
    private const TOKEN = 'AbCdEfGh12345678AbCdEfGh';
    private const T0    = 1_800_000_000;

    private const SHARE = [
        'token'      => self::TOKEN,
        'owner_id'   => self::OWNER,
        'nc_path'    => '/Fotos/Shooting-2024',
        'guest_name' => 'Jane',
    ];

    /** starrate_guest_activity im Speicher: "token|guest|file" => [owner, last_at] */
    private array $rows = [];
    /** Eingeplante Jobs: json(argument) => fällig ab */
    private array $jobs = [];
    private int $scheduleCalls = 0;
    private int $now = self::T0;
    private bool $enabled = true;
    private ?array $share = self::SHARE;
    private bool $storeFails = false;
    private bool $notifyFails = false;
    private bool $concurrentDelete = false;
    /** @var array<int,array> */
    private array $sent = [];
    /** @var list<array{0: string, 1: string}> setObject()-Aufrufe */
    private array $objects = [];
    /** @var list<array{0: string, 1: string}> Objekte der markProcessed()-Aufrufe */
    private array $processed = [];

    private GuestActivityNotifier $notifier;

    protected function setUp(): void
    {
        $store = $this->createMock(GuestActivityStore::class);
        $store->method('touch')->willReturnCallback(
            function (string $token, string $owner, string $guest, int $fileId, int $at): void {
                if ($this->storeFails) {
                    throw new \RuntimeException('no table');
                }
                $this->rows["{$token}|{$guest}|{$fileId}"] = [$owner, $at];
            }
        );
        $store->method('summary')->willReturnCallback(function (string $token, string $guest): ?array {
            $mine = $this->rowsOf($token, $guest);
            if ($mine === []) {
                return null;
            }
            return [
                'count'    => count($mine),
                'last_at'  => max(array_column($mine, 1)),
                'owner_id' => $mine[array_key_first($mine)][0],
            ];
        });
        $store->method('guestsOf')->willReturnCallback(function (string $token): array {
            $names = [];
            foreach (array_keys($this->rows) as $key) {
                [$t, $g] = explode('|', $key);
                if ($t === $token) {
                    $names[$g] = true;
                }
            }
            return array_keys($names);
        });
        $store->method('deleteShare')->willReturnCallback(function (string $token): void {
            foreach (array_keys($this->rows) as $key) {
                if (str_starts_with($key, "{$token}|")) {
                    unset($this->rows[$key]);
                }
            }
        });
        $store->method('deleteUpTo')->willReturnCallback(function (string $token, string $guest, int $lastAt): int {
            if ($this->concurrentDelete) {
                return 0;  // ein paralleler Lauf hat die Zeilen schon gelöscht
            }
            $n = 0;
            foreach ($this->rowsOf($token, $guest) as $key => [, $at]) {
                if ($at <= $lastAt) {
                    unset($this->rows[$key]);
                    $n++;
                }
            }
            return $n;
        });

        $jobList = $this->createMock(IJobList::class);
        $jobList->method('has')->willReturnCallback(
            fn($job, $arg) => $job === GuestActivityNotifyJob::class && isset($this->jobs[json_encode($arg)])
        );
        $jobList->method('scheduleAfter')->willReturnCallback(function (string $job, int $after, $arg): void {
            $this->assertSame(GuestActivityNotifyJob::class, $job);
            $this->scheduleCalls++;
            $this->jobs[json_encode($arg)] = $after;
        });

        $settings = $this->createMock(UserSettings::class);
        $settings->method('getSettings')->willReturnCallback(
            fn() => ['notify_guest_activity' => $this->enabled]
        );

        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturnCallback(fn() => $this->now);

        $manager = $this->createMock(INotificationManager::class);
        $manager->method('createNotification')->willReturnCallback(function () {
            $n = $this->createMock(INotification::class);
            $params = [];
            foreach (['setApp', 'setUser', 'setDateTime'] as $m) {
                $n->method($m)->willReturnSelf();
            }
            $n->method('setObject')->willReturnCallback(function ($type, $id) use ($n) {
                $this->objects[] = [$type, $id];
                return $n;
            });
            $n->method('setSubject')->willReturnCallback(function ($s, $p) use ($n, &$params) {
                $params = $p;
                return $n;
            });
            $n->method('getSubjectParameters')->willReturnCallback(function () use (&$params) {
                return $params;
            });
            return $n;
        });
        $manager->method('markProcessed')->willReturnCallback(function (INotification $n): void {
            $this->processed[] = end($this->objects);
        });
        $manager->method('notify')->willReturnCallback(function (INotification $n): void {
            if ($this->notifyFails) {
                throw new \RuntimeException('notifications app down');
            }
            $this->sent[] = $n->getSubjectParameters();
        });

        $this->notifier = new GuestActivityNotifier(
            $store, $jobList, $settings, $manager, $time, $this->createMock(LoggerInterface::class)
        );
    }

    private function rowsOf(string $token, string $guest): array
    {
        return array_filter(
            $this->rows,
            fn(string $key) => str_starts_with($key, "{$token}|{$guest}|"),
            ARRAY_FILTER_USE_KEY
        );
    }

    private function rate(int $fileId, int $at, string $guest = 'Jane', array $share = self::SHARE): void
    {
        $this->now = $at;
        $this->notifier->recordRating($share, $fileId, $guest);
    }

    /**
     * Wie Cron: führt jeden fälligen Job einmal aus. Ein QueuedJob ist vor dem Lauf schon aus der Liste entfernt.
     */
    private function runDueJobs(int $at): void
    {
        $this->now = $at;
        foreach ($this->jobs as $key => $after) {
            if ($after > $at) {
                continue;
            }
            unset($this->jobs[$key]);
            $arg = json_decode($key, true);
            $this->notifier->process($this->share, $arg['token'], $arg['guest']);
        }
    }

    public function testNothingIsScheduledWithoutGuestActivity(): void
    {
        $this->runDueJobs(self::T0 + 86400);
        $this->assertSame([], $this->jobs);
        $this->assertSame([], $this->sent);
    }

    public function testGroupsDistinctPicturesIntoOneNotificationAfterQuietPeriod(): void
    {
        for ($i = 1; $i <= 50; $i++) {
            $this->rate($i, self::T0 + $i);
        }
        $this->rate(7, self::T0 + 60);  // dasselbe Bild erneut → nur last_at wird aktualisiert

        $this->assertSame(1, $this->scheduleCalls, 'one job per guest, not one per rating');
        $this->assertSame(
            [json_encode(['token' => self::TOKEN, 'guest' => 'Jane']) => self::T0 + 1 + GuestActivityNotifier::QUIET_SECONDS],
            $this->jobs
        );

        // Job läuft 10 min nach der ersten Bewertung, der Gast war aber 59 s später noch aktiv → neu einplanen
        $this->runDueJobs(self::T0 + 1 + GuestActivityNotifier::QUIET_SECONDS);
        $this->assertSame([], $this->sent, 'still within quiet period');
        $this->assertSame([self::T0 + 60 + GuestActivityNotifier::QUIET_SECONDS], array_values($this->jobs));

        $this->runDueJobs(self::T0 + 60 + GuestActivityNotifier::QUIET_SECONDS);
        $this->assertCount(1, $this->sent);
        $this->assertSame('Jane', $this->sent[0]['guest']);
        $this->assertSame(50, $this->sent[0]['count']);
        $this->assertSame('Shooting-2024', $this->sent[0]['folder']);
        $this->assertSame('/Fotos/Shooting-2024', $this->sent[0]['path']);

        $this->assertSame([], $this->rows, 'reported rows are deleted');
        $this->assertSame([], $this->jobs, 'nothing left to run');
    }

    public function testStoredShareNameAlwaysWins(): void
    {
        // Der Name im Request kommt vom Browser — mit hinterlegtem Namen zählt nur der
        $this->rate(1, self::T0 + 1, 'Gast');
        $this->rate(2, self::T0 + 2, 'Bob');
        $this->rate(3, self::T0 + 3, 'Mallory' . random_int(0, 9999));
        $this->rate(4, self::T0 + 4, 'Jane');

        $this->assertSame(1, $this->scheduleCalls);
        $this->runDueJobs(self::T0 + 10 + GuestActivityNotifier::QUIET_SECONDS);

        $this->assertSame(['Jane' => 4], array_column($this->sent, 'count', 'guest'));
    }

    public function testSeparateGuestsWithoutStoredName(): void
    {
        $share = ['guest_name' => null] + self::SHARE;
        $this->rate(1, self::T0 + 1, 'Gast', $share);   // Platzhalter → unbekannter Gast
        $this->rate(2, self::T0 + 2, 'Bob', $share);
        $this->rate(3, self::T0 + 3, 'Bob', $share);
        $this->rate(4, self::T0 + 4, 'Jane', $share);

        $this->runDueJobs(self::T0 + 10 + GuestActivityNotifier::QUIET_SECONDS);

        $this->assertSame(['' => 1, 'Bob' => 2, 'Jane' => 1], array_column($this->sent, 'count', 'guest'));
    }

    public function testPlaceholderNamesFromBrowserAreUnknownGuests(): void
    {
        // '*' / '-' sind interne Platzhalter: '*' darf nicht direkt im Sammel-Topf landen
        $share = ['guest_name' => null] + self::SHARE;
        $this->rate(1, self::T0 + 1, '*', $share);
        $this->rate(2, self::T0 + 2, ' - ', $share);

        $this->runDueJobs(self::T0 + 10 + GuestActivityNotifier::QUIET_SECONDS);

        $this->assertCount(1, $this->sent);
        $this->assertSame('', $this->sent[0]['guest']);
        $this->assertFalse($this->sent[0]['many']);
        $this->assertSame(2, $this->sent[0]['count']);
    }

    public function testFailedNotifyIsNeverSentTwice(): void
    {
        // Zeilen werden vor dem Melden gelöscht: ein neu eingeplanter Lauf findet nichts mehr
        $this->rate(1, self::T0);
        $this->notifyFails = true;
        try {
            $this->runDueJobs(self::T0 + GuestActivityNotifier::QUIET_SECONDS);
            $this->fail('notify error must reach the job (which reschedules)');
        } catch (\RuntimeException) {
        }
        $this->assertSame([], $this->rows);

        $this->notifyFails = false;
        $this->notifier->process($this->share, self::TOKEN, 'Jane');
        $this->assertSame([], $this->sent);
    }

    public function testParallelRunThatDeletedNothingDoesNotNotify(): void
    {
        // Zwei Cron-Prozesse laufen gleichzeitig für denselben Topf: nur der, dessen
        // DELETE die Zeilen erwischt, meldet
        $this->rate(1, self::T0);
        $this->concurrentDelete = true;
        $this->runDueJobs(self::T0 + GuestActivityNotifier::QUIET_SECONDS);

        $this->assertSame([], $this->sent);
    }

    public function testManyGuestNamesAreFoldedIntoOneNotification(): void
    {
        // Ohne hinterlegten Namen: ein Skript schickt bei jedem Klick einen neuen Namen
        $share = ['guest_name' => null] + self::SHARE;
        for ($i = 1; $i <= 20; $i++) {
            $this->rate($i, self::T0 + $i, "Gast{$i}x", $share);
        }
        $this->rate(21, self::T0 + 21, 'Gast1x', $share);  // bekannter Name behält seinen Topf

        $this->assertSame(GuestActivityNotifier::MAX_GUESTS_PER_SHARE + 1, $this->scheduleCalls);
        $this->runDueJobs(self::T0 + 30 + GuestActivityNotifier::QUIET_SECONDS);

        $this->assertCount(GuestActivityNotifier::MAX_GUESTS_PER_SHARE + 1, $this->sent);
        $many = array_values(array_filter($this->sent, fn($p) => $p['many']));
        $this->assertCount(1, $many);
        $this->assertSame(20 - GuestActivityNotifier::MAX_GUESTS_PER_SHARE, $many[0]['count']);
        $this->assertSame('', $many[0]['guest']);
        $this->assertSame(2, array_column($this->sent, 'count', 'guest')['Gast1x']);
    }

    public function testForgetShareRemovesRowsAndNotifications(): void
    {
        $this->rate(1, self::T0);
        $this->runDueJobs(self::T0 + GuestActivityNotifier::QUIET_SECONDS);
        $this->assertSame([['share', self::TOKEN]], $this->objects, 'Objekt-ID = Token');

        $this->rate(2, self::T0 + 3600);
        $this->notifier->forgetShare(self::OWNER, self::TOKEN);

        $this->assertSame([], $this->rows);
        $this->assertSame([['share', self::TOKEN]], $this->processed);

        // noch eingeplanter Job findet nichts mehr
        $this->runDueJobs(self::T0 + 3600 + GuestActivityNotifier::QUIET_SECONDS);
        $this->assertCount(1, $this->sent);
    }

    public function testUnknownGuestIsShownAsEmptyName(): void
    {
        $share = self::SHARE;
        $share['guest_name'] = null;
        $this->notifier->recordRating($share, 1, 'Guest');

        $this->assertArrayHasKey(self::TOKEN . '|' . GuestActivityStore::UNKNOWN_GUEST . '|1', $this->rows);

        $this->runDueJobs(self::T0 + GuestActivityNotifier::QUIET_SECONDS);
        $this->assertCount(1, $this->sent);
        $this->assertSame('', $this->sent[0]['guest'], 'Notifier renders "Ein Gast"');
    }

    public function testNewRatingAfterNotificationStartsANewRound(): void
    {
        $this->rate(1, self::T0);
        $this->runDueJobs(self::T0 + GuestActivityNotifier::QUIET_SECONDS);
        $this->assertCount(1, $this->sent);

        $this->rate(2, self::T0 + 3600);
        $this->rate(3, self::T0 + 3601);
        $this->runDueJobs(self::T0 + 3601 + GuestActivityNotifier::QUIET_SECONDS);

        $this->assertCount(2, $this->sent);
        $this->assertSame(2, $this->sent[1]['count']);
    }

    public function testDisabledSettingDropsRowsWithoutNotifying(): void
    {
        $this->enabled = false;
        $this->rate(1, self::T0);
        $this->runDueJobs(self::T0 + GuestActivityNotifier::QUIET_SECONDS);

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->rows);
        $this->assertSame([], $this->jobs);
    }

    public function testDeletedShareDropsRowsWithoutNotifying(): void
    {
        $this->rate(1, self::T0);
        $this->rate(2, self::T0 + 500);  // Gast ist beim Job-Lauf noch aktiv …
        $this->share = null;
        $this->runDueJobs(self::T0 + GuestActivityNotifier::QUIET_SECONDS);  // … ein gelöschter Share wird aber nicht neu eingeplant

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->rows);
        $this->assertSame([], $this->jobs);
    }

    public function testRecordingErrorsDoNotBreakTheRating(): void
    {
        $this->storeFails = true;
        $this->rate(1, self::T0);  // darf nicht werfen

        $this->assertSame([], $this->jobs);
    }
}
