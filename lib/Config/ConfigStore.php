<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Config;

interface ConfigStore {
    public function get(string $key, string $default): string;
    public function set(string $key, string $value): void;
}
