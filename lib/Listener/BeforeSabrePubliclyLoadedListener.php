<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Listener;

use OCA\FederatedStream\Config\ConfigService;
use OCA\FederatedStream\Policy\ExtensionFilter;
use OCA\FederatedStream\Sabre\FederatedStreamingPlugin;
use OCP\BeforeSabrePubliclyLoadedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

final class BeforeSabrePubliclyLoadedListener implements IEventListener {
    public function __construct(
        private ConfigService $config,
        private ExtensionFilter $extensionFilter,
        private IClientService $httpClientService,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof BeforeSabrePubliclyLoadedEvent) {
            return;
        }

        $settings = $this->config->getSettings();
        if (!$settings['streaming_enabled']) {
            return;
        }

        try {
            $event->getServer()->addPlugin(new FederatedStreamingPlugin(
                $this->config,
                $this->extensionFilter,
                $this->httpClientService,
                $this->logger,
            ));
            if ($this->config->isDiagnosticsEnabled()) {
                $this->logger->debug('FederatedStream: plugin GET ajouté au DAV public (adaptateur Nextcloud 35).', [
                    'app' => 'federatedstream',
                ]);
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('FederatedStream: impossible d’ajouter le plugin DAV; traitement natif conservé.', [
                'app' => 'federatedstream',
                'reason' => get_class($exception),
            ]);
        }
    }
}
