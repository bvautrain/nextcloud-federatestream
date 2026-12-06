<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Listener;

use OCA\FederatedStream\Config\ConfigService;
use OCA\FederatedStream\Policy\ExtensionFilter;
use OCA\FederatedStream\Storage\FederatedStorageStreamWrapper;
use OCA\FederatedStream\Transport\Nextcloud35FederatedStorageAdapter;
use OCA\FederatedStream\Transport\Nextcloud35FederatedWriteTransport;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\BeforeFileSystemSetupEvent;
use OCP\Files\Storage\IStorage;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IRequest;
use OCP\Files\IMimeTypeDetector;
use Psr\Log\LoggerInterface;

/** Registers read/write wrappers only on incoming federated storage mounts. */
final class BeforeFileSystemSetupListener implements IEventListener {
    private const EXTERNAL_STORAGE_CLASS = 'OCA\\Files_Sharing\\External\\Storage';

    public function __construct(
        private ConfigService $config,
        private ExtensionFilter $extensionFilter,
        private Nextcloud35FederatedStorageAdapter $adapter,
        private Nextcloud35FederatedWriteTransport $writeTransport,
        private IClientService $httpClientService,
        private IConfig $systemConfig,
        private IRequest $request,
        private IMimeTypeDetector $mimeTypeDetector,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof BeforeFileSystemSetupEvent) {
            return;
        }

        $settings = $this->config->getSettings();
        if (!$settings['streaming_enabled'] && !$settings['upload_streaming_enabled']) {
            return;
        }

        if (!class_exists(self::EXTERNAL_STORAGE_CLASS)) {
            if ($this->config->isDiagnosticsEnabled()) {
                $this->logger->warning('FederatedStream: stockage fédéré entrant indisponible pendant l’installation du système de fichiers.', [
                    'app' => 'federatedstream',
                    'stage' => 'filesystem_wrapper_registration',
                ]);
            }
            return;
        }

        $event->addStorageWrapper(
            FederatedStorageStreamWrapper::class,
            function (string $mountPoint, IStorage $storage): IStorage {
                if (!$storage->instanceOfStorage(self::EXTERNAL_STORAGE_CLASS)) {
                    return $storage;
                }

                return new FederatedStorageStreamWrapper(
                    ['storage' => $storage],
                    $this->config,
                    $this->extensionFilter,
                    $this->adapter,
                    $this->writeTransport,
                    $this->httpClientService,
                    $this->systemConfig,
                    $this->request,
                    $this->mimeTypeDetector,
                    $this->logger,
                );
            },
            // Nextcloud 35 registers Availability at priority 50 before this event.
            // Apply FederatedStream at 51 so it sits inside Availability and can
            // classify upload-only MOVE/DELETE failures before Availability caches them.
            51,
        );

        if ($this->config->isDiagnosticsEnabled()) {
            $this->logger->debug('FederatedStream: wrapper lecture/écriture enregistré pour les montages fédérés entrants.', [
                'app' => 'federatedstream',
                'read_enabled' => $settings['streaming_enabled'],
                'upload_enabled' => $settings['upload_streaming_enabled'],
            ]);
        }
    }
}
