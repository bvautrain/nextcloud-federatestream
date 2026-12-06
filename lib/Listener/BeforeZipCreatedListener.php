<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Listener;

use OCA\FederatedStream\Config\ConfigService;
use OCA\FederatedStream\Policy\FederatedFolderDownloadPolicy;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\BeforeZipCreatedEvent;
use Throwable;

/**
 * Prevents creation of large ZIP archives for whole federated folders.
 * It does not interfere with folder browsing or individual file downloads.
 *
 * @template-implements IEventListener<BeforeZipCreatedEvent|Event>
 */
final class BeforeZipCreatedListener implements IEventListener {
    private const FEDERATED_MOUNT_PROVIDER = 'OCA\\Files_Sharing\\External\\MountProvider';

    public function __construct(
        private ConfigService $config,
        private FederatedFolderDownloadPolicy $policy,
    ) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof BeforeZipCreatedEvent) {
            return;
        }

        $settings = $this->config->getSettings();
        if (!$settings['federated_folder_download_protection_enabled']) {
            return;
        }

        // Nextcloud 31+ (the app targets 35) supplies the Folder object.
        $folder = $event->getFolder();
        if ($folder === null) {
            return;
        }

        // A non-empty file list means selected files, not a request to archive the whole folder.
        $wholeFolderDownload = $event->getFiles() === [];

        try {
            $mountProvider = $folder->getMountPoint()->getMountProvider();
            $isFederatedMount = $mountProvider === self::FEDERATED_MOUNT_PROVIDER;
        } catch (Throwable) {
            // Do not guess the mount type: leave unrelated or unidentifiable mounts native.
            return;
        }

        if (!$isFederatedMount || !$wholeFolderDownload) {
            return;
        }

        try {
            $folderSizeBytes = $folder->getSize();
        } catch (Throwable) {
            $folderSizeBytes = null;
        }

        $limitMiB = $settings['federated_folder_download_limit_mib'];
        if (!$this->policy->shouldBlock(true, true, true, $folderSizeBytes, $limitMiB)) {
            return;
        }

        if ($folderSizeBytes === null || !is_finite((float)$folderSizeBytes) || $folderSizeBytes < 0) {
            $message = 'Téléchargement du dossier fédéré bloqué : Nextcloud ne peut pas déterminer sa taille de façon fiable. Téléchargez les fichiers individuellement ou demandez à l’administrateur de vérifier le cache du dossier.';
        } else {
            $limitLabel = number_format($limitMiB, 0, ',', ' ');
            $message = sprintf(
                'Téléchargement du dossier fédéré bloqué : sa taille dépasse la limite de %s Mio configurée par l’administrateur. Téléchargez les fichiers individuellement ou demandez une modification de cette limite.',
                $limitLabel
            );
        }

        $event->setErrorMessage($message);
        $event->setSuccessful(false);
    }
}
