<?php

declare(strict_types=1);

namespace OCA\StarRate\BackgroundJob;

use OCA\StarRate\Service\GuestActivityNotifier;
use OCA\StarRate\Service\ShareService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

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
        $this->notifier->process($this->shareService->getShare($token), $token, $guest);
    }
}
