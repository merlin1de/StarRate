<?php

declare(strict_types=1);

namespace OCA\StarRate\Notification;

use OCA\StarRate\AppInfo\Application;
use OCA\StarRate\Service\GuestActivityNotifier;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Rendert die gesammelten Gast-Bewertungs-Benachrichtigungen,
 * z. B. „Jane hat 50 Bilder in Shooting-2024 bewertet".
 */
class Notifier implements INotifier
{
    public function __construct(
        private readonly IFactory      $l10nFactory,
        private readonly IURLGenerator $urlGenerator,
    ) {}

    public function getID(): string
    {
        return Application::APP_ID;
    }

    public function getName(): string
    {
        return $this->l10nFactory->get(Application::APP_ID)->t('StarRate');
    }

    public function prepare(INotification $notification, string $languageCode): INotification
    {
        if ($notification->getApp() !== Application::APP_ID
            || $notification->getSubject() !== GuestActivityNotifier::SUBJECT) {
            throw new UnknownNotificationException();
        }

        $l      = $this->l10nFactory->get(Application::APP_ID, $languageCode);
        $p      = $notification->getSubjectParameters();
        $guest  = trim((string) ($p['guest'] ?? ''));
        $count  = (int) ($p['count'] ?? 0);
        $folder = (string) ($p['folder'] ?? '');
        $path   = (string) ($p['path'] ?? '');

        if (!empty($p['many'])) {
            $notification->setParsedSubject(
                $l->n('Mehrere Gäste haben %n Bild in %1$s bewertet', 'Mehrere Gäste haben %n Bilder in %1$s bewertet', $count, [$folder])
            );
        } else {
            if ($guest === '') {
                $guest = $l->t('Ein Gast');
            }
            $notification->setParsedSubject(
                $l->n('%1$s hat %n Bild in %2$s bewertet', '%1$s hat %n Bilder in %2$s bewertet', $count, [$guest, $folder])
            );
        }
        $notification->setParsedMessage(
            $l->t('Zeit, die Metadaten zu synchronisieren.')
        );

        // Ordner liegen im Hash-Router (#/folder/…) — die Server-Route /folder/{path}
        // liefert nur die App-Seite, der Pfad käme im Frontend nie an.
        $link     = $this->urlGenerator->linkToRouteAbsolute('starrate.gallery.index');
        $segments = array_filter(explode('/', $path), fn(string $s) => $s !== '');
        if ($segments !== []) {
            $link .= '#/folder/' . implode('/', array_map('rawurlencode', $segments));
        }
        $notification->setLink($link);
        $notification->setIcon(
            $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app.svg'))
        );

        return $notification;
    }
}
