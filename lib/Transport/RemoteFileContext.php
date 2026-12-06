<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Transport;

use ReflectionMethod;
use ReflectionProperty;

/**
 * A short-lived, version-specific view of an authenticated Nextcloud 35
 * federated storage. Credentials are kept in-memory and are never logged.
 *
 * This deliberately adapts internal Nextcloud classes. It is not a public API
 * and must be revalidated for every Nextcloud minor/major upgrade.
 */
final class RemoteFileContext {
    /** @param array{0:string,1:string}|null $basicAuth */
    public function __construct(
        public readonly object $storage,
        public readonly string $url,
        private readonly bool $bearerAuth,
        private readonly ?array $basicAuth,
        public readonly bool $verifyTls,
    ) {
    }

    /** @param array<string,string> $headers @return array<string,mixed> */
    public function requestOptions(array $headers, int $connectTimeout, int $requestTimeout, array $extra = []): array {
        $authHeaders = [];
        $auth = null;
        if ($this->bearerAuth) {
            $token = $this->readProtectedProperty('bearerToken');
            if (!is_string($token) || $token === '') {
                throw new \RuntimeException('Le jeton fédéré Bearer n’est pas disponible.');
            }
            $authHeaders['Authorization'] = 'Bearer ' . $token;
        } else {
            $auth = $this->basicAuth ?? [];
        }

        $options = [
            'headers' => array_merge($authHeaders, $headers),
            'verify' => $this->verifyTls,
            'connect_timeout' => $connectTimeout,
            'timeout' => $requestTimeout,
            // Never forward share credentials to a redirect target.
            'allow_redirects' => false,
            'decode_content' => false,
        ];
        if (!$this->bearerAuth) {
            $options['auth'] = $auth;
        }

        return array_replace_recursive($options, $extra);
    }

    /**
     * Invalidate the DAV metadata and temporary-file caches after a remote write.
     * Native OC\Files\Storage\DAV::uploadFile() does this around its PUT.
     */
    public function invalidateStorageCaches(string $path): void {
        if (method_exists($this->storage, 'clearStatCache')) {
            try {
                $this->storage->clearStatCache();
            } catch (\Throwable) {
                // Cache invalidation must not hide the actual remote PUT result.
            }
        }

        if (method_exists($this->storage, 'removeCachedFile')) {
            try {
                $method = new ReflectionMethod($this->storage, 'removeCachedFile');
                $method->setAccessible(true);
                $method->invoke($this->storage, $path);
            } catch (\Throwable) {
                // This is an internal Nextcloud cache helper; clearStatCache is the primary guard.
            }
        }
    }

    /**
     * Uses Nextcloud's own bearer refresh/retry path for this storage.
     * For Basic authentication the operation is executed once.
     */
    public function withNativeAuthRetry(callable $operation): mixed {
        if (!$this->bearerAuth) {
            return $operation();
        }

        $method = new ReflectionMethod(\OC\Files\Storage\DAV::class, 'withAuthRetry');
        $method->setAccessible(true);
        return $method->invoke($this->storage, $operation);
    }

    private function readProtectedProperty(string $name): mixed {
        $property = new ReflectionProperty(\OC\Files\Storage\DAV::class, $name);
        $property->setAccessible(true);
        return $property->getValue($this->storage);
    }
}
