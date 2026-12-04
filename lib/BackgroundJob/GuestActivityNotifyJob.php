<?php

declare(strict_types=1);

namespace OCA\StarRate\BackgroundJob;

use OCA\StarRate\Service\GuestActivityNotifier;
use OCA\StarRate\Service\ShareService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Einmaliger Job pro Share + Gast, eingeplant bei der ersten Gast-Bewertung
 * (GuestActivityNotifier::recordRating). Plant sich selbst neu, solange der Gast
 * noch bewertet, und schickt danach eine Sammelmeldung.
 */
class GuestActivityNotifyJob extends QueuedJob
{
    public function __construct(
        ITimeFactory $time,
        private readonly GuestActivityNotifier $notifier,
        private readonly ShareService $shareService,
        private readonly IJobList $jobList,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($time);
    }

    /**
     * @param array{token?: string, guest?: string} $argument
     */
    protected function run($argument): void
    {
        $token = (string) ($argument['token'] ?? '');
        $guest = (string) ($argument['guest'] ?? '');
        if ($token === '' || $guest === '') {
            return;
        }
        try {
            $this->notifier->process($this->shareService->getShare($token), $token, $guest);
        } catch (\Throwable $e) {
            // Ein QueuedJob ist vor run() schon aus der Liste entfernt. Ohne neuen Job
            // blieben die Zeilen liegen und der Owner hörte nie von diesem Gast.
            $this->logger->warning("StarRate GuestActivityNotifyJob: retrying later – {$e->getMessage()}");
            $this->jobList->scheduleAfter(
                self::class,
                $this->time->getTime() + GuestActivityNotifier::QUIET_SECONDS,
                GuestActivityNotifier::jobArgument($token, $guest),
            );
        }
    }
}
