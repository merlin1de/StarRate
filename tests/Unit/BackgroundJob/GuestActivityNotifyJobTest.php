<?php

declare(strict_types=1);

namespace OCA\StarRate\Tests\Unit\BackgroundJob;

use OCA\StarRate\BackgroundJob\GuestActivityNotifyJob;
use OCA\StarRate\Service\GuestActivityNotifier;
use OCA\StarRate\Service\ShareService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;

class GuestActivityNotifyJobTest extends TestCase
{
    private function runJob(GuestActivityNotifier $notifier, ShareService $shares, mixed $argument): void
    {
        $job = new GuestActivityNotifyJob($this->createMock(ITimeFactory::class), $notifier, $shares);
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
}
