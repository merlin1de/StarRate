<?php

declare(strict_types=1);

namespace OCA\StarRate\Tests\Unit\BackgroundJob;

use OCA\StarRate\BackgroundJob\GuestActivityNotifyJob;
use OCA\StarRate\Service\GuestActivityNotifier;
use OCA\StarRate\Service\ShareService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GuestActivityNotifyJobTest extends TestCase
{
    private function runJob(GuestActivityNotifier $notifier, ShareService $shares, mixed $argument, ?IJobList $jobList = null): void
    {
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(1_800_000_000);
        $job = new GuestActivityNotifyJob(
            $time, $notifier, $shares, $jobList ?? $this->createMock(IJobList::class), $this->createMock(LoggerInterface::class)
        );
        (new \ReflectionMethod($job, 'run'))->invoke($job, $argument);
    }

    public function testPassesShareAndGuestToNotifier(): void
    {
        $share  = ['token' => 'tok', 'owner_id' => 'u1'];
        $shares = $this->createMock(ShareService::class);
        $shares->method('getShare')->with('tok')->willReturn($share);

        $notifier = $this->createMock(GuestActivityNotifier::class);
        $notifier->expects($this->once())->method('process')->with($share, 'tok', 'Jane');

        $this->runJob($notifier, $shares, ['token' => 'tok', 'guest' => 'Jane']);
    }

    public function testDeletedShareIsPassedAsNull(): void
    {
        $shares = $this->createMock(ShareService::class);
        $shares->method('getShare')->willReturn(null);

        $notifier = $this->createMock(GuestActivityNotifier::class);
        $notifier->expects($this->once())->method('process')->with(null, 'tok', 'Jane');

        $this->runJob($notifier, $shares, ['token' => 'tok', 'guest' => 'Jane']);
    }

    public function testInvalidArgumentIsIgnored(): void
    {
        $notifier = $this->createMock(GuestActivityNotifier::class);
        $notifier->expects($this->never())->method('process');

        $this->runJob($notifier, $this->createMock(ShareService::class), ['token' => 'tok']);
    }

    public function testFailedRunIsRescheduled(): void
    {
        // QueuedJob ist vor run() schon entfernt → ohne Neuplanung ginge die Meldung verloren
        $shares = $this->createMock(ShareService::class);
        $shares->method('getShare')->willThrowException(new \RuntimeException('DB gone'));

        $jobList = $this->createMock(IJobList::class);
        $jobList->expects($this->once())->method('scheduleAfter')->with(
            GuestActivityNotifyJob::class,
            1_800_000_000 + GuestActivityNotifier::QUIET_SECONDS,
            ['token' => 'tok', 'guest' => 'Jane', 'attempt' => 1],
        );

        $this->runJob($this->createMock(GuestActivityNotifier::class), $shares, ['token' => 'tok', 'guest' => 'Jane'], $jobList);
    }

    public function testRetryCountsUp(): void
    {
        $shares = $this->createMock(ShareService::class);
        $shares->method('getShare')->willThrowException(new \RuntimeException('DB gone'));

        $jobList = $this->createMock(IJobList::class);
        $jobList->expects($this->once())->method('scheduleAfter')->with(
            GuestActivityNotifyJob::class,
            $this->anything(),
            ['token' => 'tok', 'guest' => 'Jane', 'attempt' => 2],
        );

        $this->runJob($this->createMock(GuestActivityNotifier::class), $shares, ['token' => 'tok', 'guest' => 'Jane', 'attempt' => 1], $jobList);
    }

    public function testGivesUpAfterMaxRetries(): void
    {
        // Dauerhafter Fehler: nicht alle 10 Minuten für immer neu einplanen
        $shares = $this->createMock(ShareService::class);
        $shares->method('getShare')->willThrowException(new \RuntimeException('DB gone'));

        $jobList = $this->createMock(IJobList::class);
        $jobList->expects($this->never())->method('scheduleAfter');

        $this->runJob(
            $this->createMock(GuestActivityNotifier::class),
            $shares,
            ['token' => 'tok', 'guest' => 'Jane', 'attempt' => GuestActivityNotifyJob::MAX_RETRIES],
            $jobList,
        );
    }
}
