<?php

declare(strict_types=1);

namespace OCA\StarRate\BackgroundJob;

use OCA\StarRate\Service\XmpFolderSync;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

/**
 * Einmaliger Job: erledigt den Rest eines Ordner-Abgleichs, der im Request nicht
 * ins Zeitbudget gepasst hat (typisch: erster Besuch eines großen Ordners).
 * Eingeplant nur von XmpFolderSync, nie periodisch. Reicht auch das Job-Budget
 * nicht, plant der Abgleich denselben Job erneut ein.
 */
class XmpFolderSyncJob extends QueuedJob
{
    public function __construct(
        ITimeFactory $time,
        private readonly XmpFolderSync $sync,
        private readonly IRootFolder $rootFolder,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($time);
    }

    /**
     * @return array{user: string, folder: int, recursive: bool}
     */
    public static function argument(string $userId, int $folderId, bool $recursive): array
    {
        return ['user' => $userId, 'folder' => $folderId, 'recursive' => $recursive];
    }

    /**
     * @param array{user?: string, folder?: int, recursive?: bool} $argument
     */
    protected function run($argument): void
    {
        $userId   = (string) ($argument['user'] ?? '');
        $folderId = (int) ($argument['folder'] ?? 0);
        if ($userId === '' || $folderId <= 0) {
            return;
        }
        try {
            $folder = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($folderId);
        } catch (\Throwable $e) {
            $this->logger->info("StarRate XmpFolderSyncJob: folder {$folderId} of {$userId} not available – " . $e->getMessage());
            return;
        }
        if (!$folder instanceof Folder) {
            return;
        }
        $this->sync->syncFolder($userId, $folder, (bool) ($argument['recursive'] ?? false), XmpFolderSync::JOB_BUDGET, false);
    }
}
