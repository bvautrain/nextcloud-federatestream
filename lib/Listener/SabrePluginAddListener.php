<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Listener;

use OCA\FederatedStream\Config\ConfigService;
use OCA\FederatedStream\Policy\ExtensionFilter;
use OCA\FederatedStream\Sabre\FederatedStreamingPlugin;
use OCA\DAV\Events\SabrePluginAddEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

/**
 * Registers the streaming plugin on the authenticated /remote.php/dav server.
 *
 * This is the important registration path for files mounted from an incoming
 * federated share. BeforeSabrePubliclyLoadedEvent only covers public-share DAV
 * and cannot intercept the authenticated DAV requests made by a logged-in
 * recipient at /remote.php/dav/files/{user}/....
 *
 * @template-implements IEventListener<SabrePluginAddEvent>
 */
final class SabrePluginAddListener implements IEventListener {
    public function __construct(
        private ConfigService $config,
        private ExtensionFilter $extensionFilter,
        private IClientService $httpClientService,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof SabrePluginAddEvent) {
            return;
        }

        if (!$this->config->getSettings()['streaming_enabled']) {
            return;
        }

        try {
            $event->getServer()->addPlugin(new FederatedStreamingPlugin(
                $this->config,
                $this->extensionFilter,
                $this->httpClientService,
                $this->logger,
                true,
            ));

            if ($this->config->isDiagnosticsEnabled()) {
                $this->logger->debug('FederatedStream: plugin enregistré sur le DAV authentifié /remote.php/dav.', [
                    'app' => 'federatedstream',
                    'dav_scope' => 'authenticated',
                ]);
            }
        } catch (\Throwable $exception) {
            $this->logger->error('FederatedStream: impossible d’enregistrer le plugin sur le DAV authentifié; traitement natif conservé.', [
                'app' => 'federatedstream',
                'dav_scope' => 'authenticated',
                'exception_class' => get_class($exception),
            ]);
        }
    }
}
