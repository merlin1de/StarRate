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

    /** In-memory starrate_guest_activity: "token|guest|file" => [owner, last_at] */
    private array $rows = [];
    /** Scheduled jobs: json(argument) => run after */
    private array $jobs = [];
    private int $scheduleCalls = 0;
    private int $now = self::T0;
    private bool $enabled = true;
    private ?array $share = self::SHARE;
    private bool $storeFails = false;
    /** @var array<int,array> */
    private array $sent = [];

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
        $store->method('deleteUpTo')->willReturnCallback(function (string $token, string $guest, int $lastAt): void {
            foreach ($this->rowsOf($token, $guest) as $key => [, $at]) {
                if ($at <= $lastAt) {
                    unset($this->rows[$key]);
                }
            }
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
            foreach (['setApp', 'setUser', 'setDateTime', 'setObject'] as $m) {
                $n->method($m)->willReturnSelf();
            }
            $n->method('setSubject')->willReturnCallback(function ($s, $p) use ($n, &$params) {
                $params = $p;
                return $n;
            });
            $n->method('getSubjectParameters')->willReturnCallback(function () use (&$params) {
                return $params;
            });
            return $n;
        });
        $manager->method('notify')->willReturnCallback(function (INotification $n): void {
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

    private function rate(int $fileId, int $at, string $guest = 'Jane'): void
    {
        $this->now = $at;
        $this->notifier->recordRating(self::SHARE, $fileId, $guest);
    }

    /**
     * Like cron: runs every due job once. A QueuedJob is removed from the list before it runs.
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
        $this->rate(7, self::T0 + 60);  // same picture again only bumps last_at

        $this->assertSame(1, $this->scheduleCalls, 'one job per guest, not one per rating');
        $this->assertSame(
            [json_encode(['token' => self::TOKEN, 'guest' => 'Jane']) => self::T0 + 1 + GuestActivityNotifier::QUIET_SECONDS],
            $this->jobs
        );

        // Job fires 10 min after the first rating, but the guest was active 59 s later → reschedule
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

    public function testSeparateGuestsAndPlaceholderName(): void
    {
        $this->rate(1, self::T0 + 1, 'Gast');   // placeholder → share guest_name
        $this->rate(2, self::T0 + 2, 'Bob');
        $this->rate(3, self::T0 + 3, 'Bob');
        $this->rate(4, self::T0 + 4, 'Jane');

        $this->runDueJobs(self::T0 + 10 + GuestActivityNotifier::QUIET_SECONDS);

        $byGuest = array_column($this->sent, 'count', 'guest');
        $this->assertSame(['Jane' => 2, 'Bob' => 2], $byGuest);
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
        $this->rate(2, self::T0 + 500);  // guest still active when the job fires …
        $this->share = null;
        $this->runDueJobs(self::T0 + GuestActivityNotifier::QUIET_SECONDS);  // … but a gone share is not rescheduled

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->rows);
        $this->assertSame([], $this->jobs);
    }

    public function testRecordingErrorsDoNotBreakTheRating(): void
    {
        $this->storeFails = true;
        $this->rate(1, self::T0);  // must not throw

        $this->assertSame([], $this->jobs);
    }
}
