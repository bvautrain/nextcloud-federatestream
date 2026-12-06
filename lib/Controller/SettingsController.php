<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Controller;

use OCA\FederatedStream\Config\ConfigService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IGroupManager;
use OCP\IUserSession;
use OCP\IL10N;
use OCP\AppFramework\Http\Http;
use InvalidArgumentException;

final class SettingsController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private ConfigService $config,
        private IGroupManager $groupManager,
        private IUserSession $userSession,
        private IL10N $l,
    ) {
        parent::__construct($appName, $request);
    }

    /** @param array<string, mixed> $data */
    public function save(
        bool $streamingEnabled = true,
        string $excludedExtensions = '',
        bool $documentFilterEnabled = false,
        int $bufferMiB = 4,
        int $connectTimeout = 15,
        int $readTimeout = 300,
        int $uploadIdleTimeout = 180,
        bool $diagnosticsEnabled = false,
        bool $federatedFolderDownloadProtectionEnabled = false,
        int $federatedFolderDownloadLimitMiB = 100,
        bool $uploadStreamingEnabled = true,
    ): DataResponse {
        if (!$this->isAdmin()) {
            return new DataResponse(['message' => $this->l->t('Administrator access required.')], Http::STATUS_FORBIDDEN);
        }

        try {
            $this->config->save([
                'streaming_enabled' => $streamingEnabled,
                'upload_streaming_enabled' => $uploadStreamingEnabled,
                'excluded_extensions' => $excludedExtensions,
                'document_filter_enabled' => $documentFilterEnabled,
                'buffer_mib' => $bufferMiB,
                'connect_timeout' => $connectTimeout,
                'read_timeout' => $readTimeout,
                'upload_idle_timeout' => $uploadIdleTimeout,
                'diagnostics_enabled' => $diagnosticsEnabled,
                'federated_folder_download_protection_enabled' => $federatedFolderDownloadProtectionEnabled,
                'federated_folder_download_limit_mib' => $federatedFolderDownloadLimitMiB,
            ]);
        } catch (InvalidArgumentException $exception) {
            return new DataResponse(['message' => $exception->getMessage()], Http::STATUS_BAD_REQUEST);
        }

        return new DataResponse(['message' => $this->l->t('Settings saved.'), 'settings' => $this->config->getSettings()]);
    }

    public function reset(): DataResponse {
        if (!$this->isAdmin()) {
            return new DataResponse(['message' => $this->l->t('Administrator access required.')], Http::STATUS_FORBIDDEN);
        }

        $this->config->restoreDefaultExtensions();
        return new DataResponse(['message' => $this->l->t('Recommended file extension list restored.'), 'settings' => $this->config->getSettings()]);
    }

    private function isAdmin(): bool {
        $user = $this->userSession->getUser();
        return $user !== null && $this->groupManager->isAdmin($user->getUID());
    }
}
