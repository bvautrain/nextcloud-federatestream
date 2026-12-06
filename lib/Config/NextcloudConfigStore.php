<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Config;

use OCP\IConfig;

final class NextcloudConfigStore implements ConfigStore {
    private const APP_ID = 'federatedstream';

    public function __construct(private IConfig $config) {
    }

    public function get(string $key, string $default): string {
        return $this->config->getAppValue(self::APP_ID, $key, $default);
    }

    public function set(string $key, string $value): void {
        $this->config->setAppValue(self::APP_ID, $key, $value);
    }
}
