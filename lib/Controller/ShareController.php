<?php

declare(strict_types=1);

namespace OCA\StarRate\Controller;

use OCA\StarRate\Service\ShareService;
use OCA\StarRate\Service\TagService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class ShareController extends Controller
{
    use StarRateControllerTrait;

    public function __construct(
        string                        $appName,
        IRequest                      $request,
        private readonly ShareService  $shareService,
        private readonly TagService    $tagService,
        private readonly IUserSession  $userSession,
        private readonly LoggerInterface $logger,
        private readonly IConfig         $config,
        private readonly ISession        $session,
    ) {
        parent::__construct($appName, $request);
    }

    // ─── Verwaltung (eingeloggte Benutzer) ────────────────────────────────────

    /**
     * POST /api/share — erstellt einen neuen Freigabe-Link.
     *
     * Body (JSON): {
     *   "nc_path": "/Fotos/Shooting-2024",
     *   "password": "geheim",          // optional
     *   "expires_at": 1735689600,      // Unix-Timestamp, optional
     *   "min_rating": 3,               // Vorfilter, optional (0 = alle)
     *   "permissions": "rate"          // "view" | "rate", default "view"
     * }
     */
    #[NoAdminRequired]
    public function create(): DataResponse
    {
        $auth = $this->requireAuth();
        if ($auth instanceof DataResponse) return $auth;
        $userId = $auth;

        $body   = $this->getJsonBody();
        $errors = $this->validateShareBody($body);
        if (!empty($errors)) {
            return new DataResponse(['error' => implode('; ', $errors)], Http::STATUS_UNPROCESSABLE_ENTITY);
        }

        try {
            $share = $this->shareService->createShare(
                $userId,
                $body['nc_path'],
                $body['password']    ?? null,
                isset($body['expires_at']) ? (int) $body['expires_at'] : null,
                isset($body['min_rating']) ? (int) $body['min_rating'] : 0,
                $body['permissions'] ?? ShareService::PERM_VIEW,
                $body['guest_name']   ?? null,
                !empty($body['allow_pick']),
                !empty($body['allow_export']),
                !empty($body['allow_comment']),
                !empty($body['recursive']),
                isset($body['depth']) ? (int) $body['depth'] : 0,
                !empty($body['allow_download']),
                $body['guest_message'] ?? null,
            );
            return new DataResponse(['share' => $share], Http::STATUS_CREATED);
        } catch (\InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
        } catch (\Exception $e) {
            $this->logger->error("StarRate ShareController::create – {$e->getMessage()}");
            return new DataResponse(['error' => 'Internal server error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * GET /api/share — listet alle aktiven Freigaben des Benutzers.
     */
    #[NoAdminRequired]
    public function list(): DataResponse
    {
        $auth = $this->requireAuth();
        if ($auth instanceof DataResponse) return $auth;
        $userId = $auth;

        try {
            $shares = $this->shareService->getSharesByOwner($userId);
            return new DataResponse(['shares' => $shares]);
        } catch (\Exception $e) {
            $this->logger->error("StarRate ShareController::list – {$e->getMessage()}");
            return new DataResponse(['error' => 'Internal server error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * GET /api/share/{token} — Metadaten eines Shares abrufen (für Owner).
     */
    #[NoAdminRequired]
    public function get(string $token): DataResponse
    {
        $auth = $this->requireAuth();
        if ($auth instanceof DataResponse) return $auth;
        $userId = $auth;

        try {
            $share = $this->shareService->getShare($token);
            if ($share === null || $share['owner_id'] !== $userId) {
                return new DataResponse(['error' => 'Not found'], Http::STATUS_NOT_FOUND);
            }
            return new DataResponse(['share' => $share]);
        } catch (\Exception $e) {
            $this->logger->error("StarRate ShareController::get – {$e->getMessage()}");
            return new DataResponse(['error' => 'Internal server error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * PUT /api/share/{token} — Freigabe aktualisieren (Passwort, Ablaufdatum, Berechtigungen).
     */
    #[NoAdminRequired]
    public function update(string $token): DataResponse
    {
        $auth = $this->requireAuth();
        if ($auth instanceof DataResponse) return $auth;
        $userId = $auth;

        $body   = $this->getJsonBody();
        $errors = $this->validateShareBody($body, false);  // false = update, nc_path optional
        if (!empty($errors)) {
            return new DataResponse(['error' => implode('; ', $errors)], Http::STATUS_UNPROCESSABLE_ENTITY);
        }

        $share = $this->shareService->getShare($token);
        if ($share === null || $share['owner_id'] !== $userId) {
            return new DataResponse(['error' => 'Not found'], Http::STATUS_NOT_FOUND);
        }

        try {
            $updated = $this->shareService->updateShare($token, $body);
            return new DataResponse(['share' => $updated]);
        } catch (\InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
        } catch (\Exception $e) {
            $this->logger->error("StarRate ShareController::update – {$e->getMessage()}");
            return new DataResponse(['error' => 'Internal server error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * DELETE /api/share/{token} — Freigabe deaktivieren/löschen.
     */
    #[NoAdminRequired]
    public function delete(string $token): DataResponse
    {
        $auth = $this->requireAuth();
        if ($auth instanceof DataResponse) return $auth;
        $userId = $auth;

        $share = $this->shareService->getShare($token);
        if ($share === null || $share['owner_id'] !== $userId) {
            return new DataResponse(['error' => 'Not found'], Http::STATUS_NOT_FOUND);
        }

        try {
            $this->shareService->deleteShare($token);
            return new DataResponse(['ok' => true]);
        } catch (\Exception $e) {
            $this->logger->error("StarRate ShareController::delete – {$e->getMessage()}");
            return new DataResponse(['error' => 'Internal server error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    // ─── Gast-Log (eingeloggte Benutzer) ──────────────────────────────────────

    /**
     * GET /api/share/{token}/log — Log-Einträge eines Shares abrufen.
     */
    #[NoAdminRequired]
    public function getLog(string $token): DataResponse
    {
        $auth = $this->requireAuth();
        if ($auth instanceof DataResponse) return $auth;
        $userId = $auth;

        $share = $this->shareService->getShare($token);
        if ($share === null || $share['owner_id'] !== $userId) {
            return new DataResponse(['error' => 'Not found'], Http::STATUS_NOT_FOUND);
        }

        return new DataResponse(['log' => $this->shareService->getGuestLog($token)]);
    }

    /**
     * DELETE /api/share/{token}/log — Log löschen oder einkürzen.
     *
     * Query: ?before=<unix-timestamp>  → nur Einträge älter als before löschen
     * Ohne before                      → gesamtes Log löschen
     */
    #[NoAdminRequired]
    public function deleteLog(string $token): DataResponse
    {
        $auth = $this->requireAuth();
        if ($auth instanceof DataResponse) return $auth;
        $userId = $auth;

        $share = $this->shareService->getShare($token);
        if ($share === null || $share['owner_id'] !== $userId) {
            return new DataResponse(['error' => 'Not found'], Http::STATUS_NOT_FOUND);
        }

        $before = $this->request->getParam('before');
        if ($before !== null) {
            $this->shareService->trimGuestLog($token, (int) $before);
        } else {
            $this->shareService->clearGuestLog($token);
        }

        return new DataResponse(['ok' => true]);
    }

    // ─── Gast-Zugriff (öffentlich, kein Login) ───────────────────────────────

    /**
     * GET /guest/{token} — rendert die Gast-Galerie-SPA.
     */
    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 30, period: 60)]
    public function guestView(string $token): TemplateResponse
    {
        $share = $this->shareService->getShare($token);

        if ($share === null || !$this->shareService->isShareValid($share)) {
            return new TemplateResponse($this->appName, 'share_expired', [], 'public');
        }

        // Passwortprüfung läuft über die API (guestImages gibt 401 zurück),
        // die Vue-SPA zeigt den Passwort-Dialog — keine separate PHP-Seite nötig.

        $showBanner = $this->config->getAppValue(
            $this->appName, 'show_app_banner', 'no'
        ) === 'yes';

        return new TemplateResponse($this->appName, 'guest', [
            'token'           => $token,
            'min_rating'      => $share['min_rating'] ?? 0,
            'can_rate'        => $share['permissions'] === ShareService::PERM_RATE,
            'allow_pick'      => !empty($share['allow_pick']),
            'allow_export'    => !empty($share['allow_export']),
            'allow_comment'   => !empty($share['allow_comment']),
            'allow_download'  => !empty($share['allow_download']),
            'guest_name'      => $share['guest_name'] ?? '',
            'show_app_banner' => $showBanner,
        ], 'public');
    }

    /**
     * GET /api/guest/{token}/images — Bilder im freigegebenen Ordner inkl. Bewertungen.
     */
    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 30, period: 60)]
    public function guestImages(string $token): DataResponse
    {
        $share = $this->getValidShare($token);
        if ($share === null) {
            return new DataResponse(['error' => 'Invalid or expired link'], Http::STATUS_FORBIDDEN);
        }

        if (!$this->checkGuestPassword($token, $share)) {
            return new DataResponse(['error' => 'Password required'], Http::STATUS_UNAUTHORIZED);
        }

        // Login-Event: einmal pro Session loggen (deckt pw-Shares UND offene Shares ab)
        $sessionKey = "starrate_share_{$token}_logged";
        if (!$this->session->get($sessionKey)) {
            $this->shareService->appendLoginToLog($share);
            $this->session->set($sessionKey, true);
        }

        $subPath = (string) ($this->request->getParam('path', ''));

        try {
            $result = $this->shareService->getImagesForShare($share, $subPath);
            return new DataResponse([
                'images'  => $result['images'],
                'folders' => $result['folders'],
                'total'   => count($result['images']),
                // Erst hier, hinter der Passwortprüfung — nie im Seiten-Template.
                'guest_message' => $share['guest_message'] ?? null,
            ]);
        } catch (\Exception $e) {
            $this->logger->error("StarRate ShareController::guestImages – {$e->getMessage()}");
            return new DataResponse(['error' => 'Internal server error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * GET /api/guest/{token}/thumbnail/{fileId} — Thumbnail für Gäste.
     */
    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 600, period: 60)]
    public function guestThumbnail(string $token, int $fileId): DataResponse|\OCP\AppFramework\Http\Response
    {
        $share = $this->getValidShare($token);
        if ($share === null) {
            return new DataResponse(['error' => 'Invalid link'], Http::STATUS_FORBIDDEN);
        }

        if (!$this->checkGuestPassword($token, $share)) {
            return new DataResponse(['error' => 'Password required'], Http::STATUS_UNAUTHORIZED);
        }

        $width  = min(max((int) ($this->request->getParam('width',  400)), 32), 3840);
        $height = min(max((int) ($this->request->getParam('height', 400)), 32), 2160);

        try {
            return $this->shareService->getThumbnailForShare($share, $fileId, $width, $height);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Preview not available'], Http::STATUS_NOT_FOUND);
        }
    }

    /**
     * GET /api/guest/{token}/preview/{fileId} — Vollbild-Preview für Gäste (LoupeView).
     */
    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 600, period: 60)]
    public function guestPreview(string $token, int $fileId): DataResponse|\OCP\AppFramework\Http\Response
    {
        $share = $this->getValidShare($token);
        if ($share === null) {
            return new DataResponse(['error' => 'Invalid link'], Http::STATUS_FORBIDDEN);
        }

        if (!$this->checkGuestPassword($token, $share)) {
            return new DataResponse(['error' => 'Password required'], Http::STATUS_UNAUTHORIZED);
        }

        try {
            return $this->shareService->getThumbnailForShare($share, $fileId, 1920, 1200);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Preview not available'], Http::STATUS_NOT_FOUND);
        }
    }

    /**
     * Gemeinsamer Guard für Download-Endpoints: Share gültig, Passwort ok,
     * allow_download gesetzt. Liefert den Share oder eine Fehler-Response —
     * eine Stelle für die (sicherheitsrelevante) Download-Freigabe-Logik.
     *
     * @return array|DataResponse
     */
    private function requireDownloadableShare(string $token): array|DataResponse
    {
        $share = $this->getValidShare($token);
        if ($share === null) {
            return new DataResponse(['error' => 'Invalid link'], Http::STATUS_FORBIDDEN);
        }
        if (!$this->checkGuestPassword($token, $share)) {
            return new DataResponse(['error' => 'Password required'], Http::STATUS_UNAUTHORIZED);
        }
        if (empty($share['allow_download'])) {
            return new DataResponse(['error' => 'Download not allowed'], Http::STATUS_FORBIDDEN);
        }
        return $share;
    }

    /**
     * GET /api/guest/{token}/download/{fileId} — Gast lädt die Original-Datei
     * herunter, sofern der Share das erlaubt (allow_download).
     */
    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 120, period: 60)]
    public function guestDownload(string $token, int $fileId): DataResponse|\OCP\AppFramework\Http\Response
    {
        $share = $this->requireDownloadableShare($token);
        if ($share instanceof DataResponse) {
            return $share;
        }

        try {
            $file = $this->shareService->getFileForDownload($share, $fileId);
            return $this->fileDownloadResponse($file);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'File not found'], Http::STATUS_NOT_FOUND);
        }
    }

    /**
     * GET /api/guest/{token}/download-zip?ids=1,2,3 — Gast lädt mehrere Bilder
     * als ZIP, sofern der Share allow_download erlaubt. Gleicher
     * ZIP-Mechanismus wie der eingeloggte Pfad (buildZipResponse).
     */
    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 30, period: 60)]
    public function guestDownloadZip(string $token): DataResponse|\OCP\AppFramework\Http\Response
    {
        $share = $this->requireDownloadableShare($token);
        if ($share instanceof DataResponse) {
            return $share;
        }

        $ids = $this->parseFileIds((string) $this->request->getParam('ids', ''));
        if ($ids === []) {
            return new DataResponse(['error' => 'No files'], Http::STATUS_BAD_REQUEST);
        }
        if (count($ids) > ShareService::MAX_ZIP_FILES) {
            return new DataResponse(['error' => 'Too many files'], Http::STATUS_UNPROCESSABLE_ENTITY);
        }

        $files = [];
        foreach ($ids as $id) {
            try {
                $files[] = $this->shareService->getFileForDownload($share, $id);
            } catch (\Exception $e) {
                // Datei ausserhalb des Shares / nicht gefunden → still überspringen
            }
        }
        if ($files === []) {
            return new DataResponse(['error' => 'No files found'], Http::STATUS_NOT_FOUND);
        }
        return $this->buildZipResponse($files, 'starrate-export');
    }

    /**
     * POST /api/guest/{token}/rate — Gast bewertet ein Bild.
     *
     * Body (JSON): {
     *   "file_id": 123,
     *   "rating": 4,
     *   "color": "Green",       // optional
     *   "guest_name": "Anna"    // optional
     * }
     */
    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 200, period: 60)]
    public function guestRate(string $token): DataResponse
    {
        $share = $this->getValidShare($token);
        if ($share === null) {
            return new DataResponse(['error' => 'Invalid or expired link'], Http::STATUS_FORBIDDEN);
        }

        if ($share['permissions'] !== ShareService::PERM_RATE) {
            return new DataResponse(['error' => 'Not authorized to rate'], Http::STATUS_FORBIDDEN);
        }

        if (!$this->checkGuestPassword($token, $share)) {
            return new DataResponse(['error' => 'Password required'], Http::STATUS_UNAUTHORIZED);
        }

        $body = $this->getJsonBody();

        if (empty($body['file_id'])) {
            return new DataResponse(['error' => 'file_id missing'], Http::STATUS_BAD_REQUEST);
        }

        $fileId = (int) $body['file_id'];
        if (!$this->shareService->fileExistsInShare($share, $fileId)) {
            return new DataResponse(['error' => 'File not in share'], Http::STATUS_FORBIDDEN);
        }

        $rating    = isset($body['rating']) ? (int) $body['rating'] : null;
        // color: Key vorhanden + null/'' = löschen (''), Key vorhanden + Wert = setzen,
        // Key fehlt = unverändert (null). array_key_exists statt isset, sonst würde ein
        // explizites null (Gast entfernt die Farbe) als „unverändert" verschluckt.
        if (array_key_exists('color', $body)) {
            $rawColor = $body['color'];
            $color    = ($rawColor === null || $rawColor === '')
                ? ''
                : ucfirst(strtolower((string) $rawColor));
        } else {
            $color = null;
        }
        $pick      = !empty($share['allow_pick']) ? ($body['pick'] ?? null) : null;
        $guestName = $this->guestNameFor($share, $body, 'Gast');

        if ($rating !== null && ($rating < 0 || $rating > 5)) {
            return new DataResponse(['error' => 'rating must be between 0 and 5'], Http::STATUS_UNPROCESSABLE_ENTITY);
        }

        if ($pick !== null && !in_array($pick, TagService::VALID_PICKS, true)) {
            return new DataResponse(['error' => 'Invalid pick status'], Http::STATUS_UNPROCESSABLE_ENTITY);
        }

        try {
            $result = $this->shareService->saveGuestRating(
                $share,
                $fileId,
                $rating,
                $color,
                $pick,
                $guestName,
            );
            $this->logger->info("StarRate guest rating: guest=\"{$guestName}\" token={$token} file={$body['file_id']} rating={$rating} color={$color} pick={$pick}");
            return new DataResponse($result, Http::STATUS_OK);
        } catch (\Exception $e) {
            $this->logger->error("StarRate ShareController::guestRate – [" . get_class($e) . "] {$e->getMessage()}");
            return new DataResponse(['error' => 'Internal server error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * POST /api/guest/{token}/verify — Passwort für geschützten Share prüfen.
     *
     * Body (JSON): { "password": "geheim" }
     */
    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 10, period: 60)]
    public function guestVerifyPassword(string $token): DataResponse
    {
        $share = $this->shareService->getShare($token);

        if ($share === null || !$this->shareService->isShareValid($share)) {
            return new DataResponse(['error' => 'Invalid link'], Http::STATUS_FORBIDDEN);
        }

        $body     = $this->getJsonBody();
        $password = $body['password'] ?? '';

        if ($this->shareService->verifyPassword($share, $password)) {
            $this->session->set("starrate_share_{$token}", true);
            // pw_token: persistenter Nachweis für mobile Browser (localStorage)
            $pwToken = hash_hmac('sha256', $token, $share['password_hash']);
            return new DataResponse(['ok' => true, 'pw_token' => $pwToken]);
        }

        $this->logger->warning("StarRate guest password failed: token={$token} ip={$this->request->getRemoteAddress()}");
        $this->shareService->appendLoginFailedToLog($share);
        return new DataResponse(['error' => 'Wrong password'], Http::STATUS_UNAUTHORIZED);
    }

    /**
     * POST /api/guest/{token}/message/ack — Gast bestätigt die Nachricht.
     *
     * Body: { "message": "<angezeigter Text>" }. Hat der Owner den Text inzwischen
     * geändert, gilt die Bestätigung nicht: 409 mit dem aktuellen Text, den der
     * Dialog sofort anzeigt. Geloggt wird nur, was der Gast tatsächlich bestätigt.
     * Die Passwortprüfung ist hier schon durch — der Text darf mit.
     *
     * Pro Session und Nachrichtentext nur ein Log-Eintrag: das Log ist auf 500
     * Einträge begrenzt, wiederholte Requests dürfen keine Bewertungen verdrängen.
     */
    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 30, period: 60)]
    public function guestAcknowledgeMessage(string $token): DataResponse
    {
        $share = $this->getValidShare($token);
        if ($share === null) {
            return new DataResponse(['error' => 'Invalid link'], Http::STATUS_FORBIDDEN);
        }
        if (!$this->checkGuestPassword($token, $share)) {
            return new DataResponse(['error' => 'Password required'], Http::STATUS_UNAUTHORIZED);
        }

        $message = $share['guest_message'] ?? null;
        if ($message === null || $message === '') {
            return new DataResponse(['error' => 'No message'], Http::STATUS_NOT_FOUND);
        }
        $shown = $this->getJsonBody()['message'] ?? null;
        if (!is_string($shown) || $shown !== $message) {
            return new DataResponse(['error' => 'Message changed', 'guest_message' => $message], Http::STATUS_CONFLICT);
        }

        $sessionKey = "starrate_share_{$token}_ack_" . hash('sha256', $message);
        if (!$this->session->get($sessionKey)) {
            $this->shareService->appendMessageAckToLog($share);
            $this->session->set($sessionKey, true);
        }

        return new DataResponse(['ok' => true]);
    }

    // ─── Kommentare (Gast) ────────────────────────────────────────────────────

    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 60, period: 60)]
    public function guestGetComment(string $token, int $fileId): DataResponse
    {
        $share = $this->getValidShare($token);
        if ($share === null) {
            return new DataResponse(['error' => 'Invalid link'], Http::STATUS_FORBIDDEN);
        }
        if (!$this->checkGuestPassword($token, $share)) {
            return new DataResponse(['error' => 'Password required'], Http::STATUS_UNAUTHORIZED);
        }
        if (!($share['allow_comment'] ?? false)) {
            return new DataResponse(['error' => 'Comments disabled'], Http::STATUS_FORBIDDEN);
        }
        if (!$this->shareService->fileExistsInShare($share, $fileId)) {
            return new DataResponse(['error' => 'File not in share'], Http::STATUS_FORBIDDEN);
        }

        $comment = $this->shareService->getComment($fileId);
        if ($comment === null) {
            return new DataResponse(['comment' => null]);
        }
        return new DataResponse($comment);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 30, period: 60)]
    public function guestSaveComment(string $token): DataResponse
    {
        $share = $this->getValidShare($token);
        if ($share === null) {
            return new DataResponse(['error' => 'Invalid link'], Http::STATUS_FORBIDDEN);
        }
        if (!$this->checkGuestPassword($token, $share)) {
            return new DataResponse(['error' => 'Password required'], Http::STATUS_UNAUTHORIZED);
        }
        if (!($share['allow_comment'] ?? false)) {
            return new DataResponse(['error' => 'Comments disabled'], Http::STATUS_FORBIDDEN);
        }

        $body      = $this->getJsonBody();
        $text      = trim($body['comment'] ?? '');
        $fileId    = (int) ($body['file_id'] ?? 0);
        $guestName = $this->guestNameFor($share, $body, 'Guest');

        if ($text === '' || $fileId === 0) {
            return new DataResponse(['error' => 'Missing comment or file_id'], Http::STATUS_UNPROCESSABLE_ENTITY);
        }

        if (!$this->shareService->fileExistsInShare($share, $fileId)) {
            return new DataResponse(['error' => 'File not in share'], Http::STATUS_FORBIDDEN);
        }

        $result = $this->shareService->saveComment($fileId, $text, 'guest', $guestName);

        // Log-Eintrag
        $this->shareService->appendCommentToLog($share, $fileId, $text, $guestName);

        return new DataResponse($result);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 30, period: 60)]
    public function guestDeleteComment(string $token, int $fileId): DataResponse
    {
        $share = $this->getValidShare($token);
        if ($share === null) {
            return new DataResponse(['error' => 'Invalid link'], Http::STATUS_FORBIDDEN);
        }
        if (!$this->checkGuestPassword($token, $share)) {
            return new DataResponse(['error' => 'Password required'], Http::STATUS_UNAUTHORIZED);
        }
        if (!($share['allow_comment'] ?? false)) {
            return new DataResponse(['error' => 'Comments disabled'], Http::STATUS_FORBIDDEN);
        }
        if (!$this->shareService->fileExistsInShare($share, $fileId)) {
            return new DataResponse(['error' => 'File not in share'], Http::STATUS_FORBIDDEN);
        }

        $this->shareService->deleteComment($fileId);
        return new DataResponse(['ok' => true]);
    }

    // ─── Hilfsmethoden ────────────────────────────────────────────────────────

    private function getValidShare(string $token): ?array
    {
        $share = $this->shareService->getShare($token);
        if ($share === null || !$this->shareService->isShareValid($share)) {
            return null;
        }
        return $share;
    }

    private function checkGuestPassword(string $token, array $share): bool
    {
        if (empty($share['password_hash'])) {
            return true;
        }

        // 1. PHP-Session (Desktop-Browser, kurze Sitzungen)
        if ($this->session->get("starrate_share_{$token}") === true) {
            return true;
        }

        // 2. pw_token (Mobile: per Header oder Query-Parameter aus localStorage)
        $pwToken = $this->request->getHeader('X-StarRate-Pw-Token')
            ?: (string) ($this->request->getParam('pw_token', ''));

        if ($pwToken !== '') {
            $expected = hash_hmac('sha256', $token, $share['password_hash']);
            return hash_equals($expected, $pwToken);
        }

        return false;
    }

    /**
     * Validiert den Share-Body. Wird sowohl von create als auch update genutzt.
     *
     * @param bool $isCreate true beim Anlegen — nc_path ist Pflicht.
     *                       false beim Update — nc_path ist optional (nur prüfen
     *                       wenn vorhanden, weil Updates nur Teilfelder ändern).
     */
    private function validateShareBody(array $body, bool $isCreate = true): array
    {
        $errors = [];

        if ($isCreate && empty($body['nc_path'])) {
            $errors[] = 'nc_path ist erforderlich';
        }

        if (isset($body['expires_at']) && (int) $body['expires_at'] < time()) {
            $errors[] = 'expires_at liegt in der Vergangenheit';
        }

        if (isset($body['min_rating'])) {
            $r = (int) $body['min_rating'];
            if ($r < 0 || $r > 5) {
                $errors[] = 'min_rating muss zwischen 0 und 5 liegen';
            }
        }

        if (isset($body['permissions'])
            && !in_array($body['permissions'], [ShareService::PERM_VIEW, ShareService::PERM_RATE], true)
        ) {
            $errors[] = 'permissions muss "view" oder "rate" sein';
        }

        if (isset($body['depth'])) {
            $d = (int) $body['depth'];
            if ($d < 0 || $d > 4) {
                $errors[] = 'depth muss zwischen 0 und 4 liegen';
            }
        }

        if (array_key_exists('guest_message', $body) && $body['guest_message'] !== null) {
            if (!is_string($body['guest_message'])) {
                $errors[] = 'guest_message muss ein Text sein';
            } elseif (mb_strlen(ShareService::cleanGuestMessage($body['guest_message'])) > ShareService::GUEST_MESSAGE_MAX_LENGTH) {
                $errors[] = 'guest_message darf höchstens ' . ShareService::GUEST_MESSAGE_MAX_LENGTH . ' Zeichen lang sein';
            }
        }

        return $errors;
    }

    /**
     * Gastname für Bewertung, Kommentar und Log. Hat der Besitzer am Link einen Namen
     * hinterlegt, gilt immer der — der Name im Request kommt vom Browser und ließe
     * sich per Hand-Request auf einen beliebigen Wert setzen (z. B. den Besitzernamen).
     * Die Gast-Oberfläche schickt ohnehin nur den hinterlegten Namen.
     * Ohne hinterlegten Namen bleibt es beim Namen aus dem Request.
     */
    private function guestNameFor(array $share, array $body, string $fallback): string
    {
        $stored = trim((string) ($share['guest_name'] ?? ''));
        if ($stored !== '') {
            return $stored;
        }
        $sent = trim((string) ($body['guest_name'] ?? ''));
        return $sent !== '' ? $sent : $fallback;
    }
}
