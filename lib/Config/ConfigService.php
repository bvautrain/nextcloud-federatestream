<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Config;

use InvalidArgumentException;
use OCA\FederatedStream\Policy\ExtensionFilter;

/** Stores administrator preferences. This component does not start transfers. */
final class ConfigService {
    public const DEFAULT_BUFFER_MIB = 4;
    public const DEFAULT_CONNECT_TIMEOUT = 15;
    public const DEFAULT_READ_TIMEOUT = 300;
    public const DEFAULT_UPLOAD_IDLE_TIMEOUT = 180;
    public const DEFAULT_FEDERATED_FOLDER_LIMIT_MIB = 100;

    /** @var array<string, string> */
    private const DEFAULTS = [
        'streaming_enabled' => '1',
        'document_filter_enabled' => '0',
        'excluded_extensions' => '',
        'buffer_mib' => '4',
        'connect_timeout' => '15',
        'read_timeout' => '300',
        'upload_idle_timeout' => '180',
        'diagnostics_enabled' => '0',
        'federated_folder_download_protection_enabled' => '0',
        'upload_streaming_enabled' => '1',
        'federated_folder_download_limit_mib' => '100',
    ];

    public function __construct(
        private ConfigStore $store,
        private ExtensionFilter $extensionFilter,
    ) {
    }

    public function initializeDefaults(): void {
        foreach (self::DEFAULTS as $key => $default) {
            $sentinel = "__federatedstream_missing_" . $key . "__";
            if ($this->store->get($key, $sentinel) === $sentinel) {
                $value = $key === 'excluded_extensions'
                    ? implode("\n", $this->extensionFilter->defaultExtensions())
                    : $default;
                $this->store->set($key, $value);
            }
        }

        // 0.4.0: folder ZIPs are now streamed natively by Nextcloud while each
        // federated file is read through the bounded-range storage wrapper.
        // The old default-on protection would otherwise keep blocking the new
        // feature after an upgrade. Preserve explicit administrator choices
        // from installations that already have a schema marker.
        $schemaVersion = (int)$this->store->get('settings_schema_version', '0');
        if ($schemaVersion < 1) {
            $this->store->set('federated_folder_download_protection_enabled', '0');
            $this->store->set('settings_schema_version', '1');
        }
    }

    /** @return array{streaming_enabled:bool,upload_streaming_enabled:bool,document_filter_enabled:bool,excluded_extensions:list<string>,buffer_mib:int,connect_timeout:int,read_timeout:int,upload_idle_timeout:int,diagnostics_enabled:bool,federated_folder_download_protection_enabled:bool,federated_folder_download_limit_mib:int} */
    public function getSettings(): array {
        $rawExtensions = $this->store->get(
            'excluded_extensions',
            implode("\n", $this->extensionFilter->defaultExtensions())
        );

        return [
            'streaming_enabled' => $this->boolValue('streaming_enabled', true),
            'document_filter_enabled' => $this->boolValue('document_filter_enabled', false),
            'excluded_extensions' => $this->extensionFilter->parseLines($rawExtensions),
            'buffer_mib' => $this->intValue('buffer_mib', self::DEFAULT_BUFFER_MIB),
            'connect_timeout' => $this->intValue('connect_timeout', self::DEFAULT_CONNECT_TIMEOUT),
            'read_timeout' => $this->intValue('read_timeout', self::DEFAULT_READ_TIMEOUT),
            'upload_idle_timeout' => $this->intValue('upload_idle_timeout', self::DEFAULT_UPLOAD_IDLE_TIMEOUT),
            'diagnostics_enabled' => $this->boolValue('diagnostics_enabled', false),
            'federated_folder_download_protection_enabled' => $this->boolValue('federated_folder_download_protection_enabled', false),
            'upload_streaming_enabled' => $this->boolValue('upload_streaming_enabled', true),
            'federated_folder_download_limit_mib' => $this->intValue('federated_folder_download_limit_mib', self::DEFAULT_FEDERATED_FOLDER_LIMIT_MIB),
        ];
    }

    /** @param array<string, mixed> $input */
    public function save(array $input): void {
        $extensions = $this->extensionFilter->parseLines((string)($input['excluded_extensions'] ?? ''));
        if (count($extensions) > 500) {
            throw new InvalidArgumentException('La liste ne peut pas contenir plus de 500 extensions.');
        }

        $buffer = $this->boundedInt($input['buffer_mib'] ?? self::DEFAULT_BUFFER_MIB, 1, 16, 'buffer_mib');
        $connect = $this->boundedInt($input['connect_timeout'] ?? self::DEFAULT_CONNECT_TIMEOUT, 1, 120, 'connect_timeout');
        $read = $this->boundedInt($input['read_timeout'] ?? self::DEFAULT_READ_TIMEOUT, 1, 3600, 'read_timeout');
        $uploadIdle = $this->boundedInt($input['upload_idle_timeout'] ?? self::DEFAULT_UPLOAD_IDLE_TIMEOUT, 30, 900, 'upload_idle_timeout');
        $folderLimit = $this->boundedInt(
            $input['federated_folder_download_limit_mib'] ?? self::DEFAULT_FEDERATED_FOLDER_LIMIT_MIB,
            1,
            1_048_576,
            'federated_folder_download_limit_mib'
        );

        $this->store->set('streaming_enabled', !empty($input['streaming_enabled']) ? '1' : '0');
        $this->store->set('upload_streaming_enabled', !empty($input['upload_streaming_enabled']) ? '1' : '0');
        $this->store->set('document_filter_enabled', !empty($input['document_filter_enabled']) ? '1' : '0');
        $this->store->set('excluded_extensions', implode("\n", $extensions));
        $this->store->set('buffer_mib', (string)$buffer);
        $this->store->set('connect_timeout', (string)$connect);
        $this->store->set('read_timeout', (string)$read);
        $this->store->set('upload_idle_timeout', (string)$uploadIdle);
        $this->store->set('diagnostics_enabled', !empty($input['diagnostics_enabled']) ? '1' : '0');
        $this->store->set('federated_folder_download_protection_enabled', !empty($input['federated_folder_download_protection_enabled']) ? '1' : '0');
        $this->store->set('federated_folder_download_limit_mib', (string)$folderLimit);
    }

    public function restoreDefaultExtensions(): void {
        // Restore only the recommended list. Never silently enable the filter.
        $this->store->set('excluded_extensions', implode("\n", $this->extensionFilter->defaultExtensions()));
    }

    public function isDiagnosticsEnabled(): bool {
        return $this->boolValue('diagnostics_enabled', false);
    }

    private function boolValue(string $key, bool $default): bool {
        return $this->store->get($key, $default ? '1' : '0') === '1';
    }

    private function intValue(string $key, int $default): int {
        $value = filter_var($this->store->get($key, (string)$default), FILTER_VALIDATE_INT);
        return $value === false ? $default : $value;
    }

    private function boundedInt(mixed $value, int $min, int $max, string $name): int {
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed < $min || $parsed > $max) {
            throw new InvalidArgumentException(sprintf('%s doit être compris entre %d et %d.', $name, $min, $max));
        }
        return $parsed;
    }
}
