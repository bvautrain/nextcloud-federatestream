<?php

declare(strict_types=1);

namespace OCA\FederatedStream\AppInfo;

use OCA\FederatedStream\Listener\BeforeSabrePubliclyLoadedListener;
use OCA\FederatedStream\Listener\BeforeZipCreatedListener;
use OCA\FederatedStream\Listener\BeforeFileSystemSetupListener;
use OCA\FederatedStream\Listener\SabrePluginAddListener;
use OCA\FederatedStream\Config\ConfigService;
use OCA\FederatedStream\Config\ConfigStore;
use OCA\FederatedStream\Config\NextcloudConfigStore;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\BeforeSabrePubliclyLoadedEvent;
use OCA\DAV\Events\SabrePluginAddEvent;
use OCP\Files\Events\BeforeZipCreatedEvent;
use OCP\Files\Events\BeforeFileSystemSetupEvent;

/**
 * Application bootstrap for the Nextcloud 35 compatibility target.
 */
final class Application extends App implements IBootstrap {
    public const APP_ID = 'federatedstream';

    public function __construct(array $urlParams = []) {
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(IRegistrationContext $context): void {
        $context->registerServiceAlias(ConfigStore::class, NextcloudConfigStore::class);
        // Public DAV: /public.php/dav/files/{token} and the legacy public DAV endpoint.
        $context->registerEventListener(
            BeforeSabrePubliclyLoadedEvent::class,
            BeforeSabrePubliclyLoadedListener::class
        );
        // Authenticated DAV: /remote.php/dav/files/{user}/... (the user-file path).
        // This is the event missing from the first FederatedStream releases.
        $context->registerEventListener(
            SabrePluginAddEvent::class,
            SabrePluginAddListener::class
        );
        // Priority 0: run after Nextcloud's priority-5 sharing permission checks.
        $context->registerEventListener(
            BeforeZipCreatedEvent::class,
            BeforeZipCreatedListener::class,
            0
        );
        // Register a wrapper on incoming federated mounts for ZIP reads and direct PUT writes.
        $context->registerEventListener(
            BeforeFileSystemSetupEvent::class,
            BeforeFileSystemSetupListener::class
        );
    }

    public function boot(IBootContext $context): void {
        /** @var ConfigService $config */
        $config = $context->getAppContainer()->query(ConfigService::class);
        $config->initializeDefaults();
    }
}
