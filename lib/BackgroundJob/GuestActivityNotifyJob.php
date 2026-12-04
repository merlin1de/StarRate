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
    /**
     * So oft wird ein fehlgeschlagener Lauf neu eingeplant. Danach bleibt es bei
     * einem Fehler im Log statt einer Warnung alle 10 Minuten; die Zeilen bleiben
     * liegen und die nächste Gast-Bewertung plant wieder einen Job ein.
     */
    public const MAX_RETRIES = 3;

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
     * @param array{token?: string, guest?: string, attempt?: int} $argument
     */
    protected function run($argument): void
    {
        $token   = (string) ($argument['token'] ?? '');
        $guest   = (string) ($argument['guest'] ?? '');
        $attempt = (int) ($argument['attempt'] ?? 0);
        if ($token === '' || $guest === '') {
            return;
        }
        try {
            $this->notifier->process($this->shareService->getShare($token), $token, $guest);
        } catch (\Throwable $e) {
            if ($attempt >= self::MAX_RETRIES) {
                $this->logger->error("StarRate GuestActivityNotifyJob: giving up after {$attempt} retries – {$e->getMessage()}");
                return;
            }
            // Ein QueuedJob ist vor run() schon aus der Liste entfernt. Ohne neuen Job
            // blieben die Zeilen liegen und der Owner hörte nie von diesem Gast.
            $this->logger->warning("StarRate GuestActivityNotifyJob: retrying later – {$e->getMessage()}");
            $this->jobList->scheduleAfter(
                self::class,
                $this->time->getTime() + GuestActivityNotifier::QUIET_SECONDS,
                GuestActivityNotifier::jobArgument($token, $guest) + ['attempt' => $attempt + 1],
            );
        }
    }
}
