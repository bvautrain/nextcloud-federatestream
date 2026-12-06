<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Transport;

use OCP\Files\Storage\IStorage;
use ReflectionMethod;
use ReflectionProperty;

/** Nextcloud 35-only adapter for incoming federated share storage. */
final class Nextcloud35FederatedStorageAdapter {
    private ?string $lastFailureCode = null;

    public function getLastFailureCode(): string {
        return $this->lastFailureCode ?? 'adapter_unknown_failure';
    }

    public function describe(IStorage $candidateStorage, string $internalPath): ?RemoteFileContext {
        $this->lastFailureCode = null;
        $externalStorageClass = 'OCA\\Files_Sharing\\External\\Storage';
        if (!class_exists($externalStorageClass)) {
            $this->lastFailureCode = 'federated_storage_class_unavailable';
            return null;
        }
        if (!$candidateStorage->instanceOfStorage($externalStorageClass)) {
            $this->lastFailureCode = 'storage_not_federated';
            return null;
        }

        // Nextcloud 35 storage wrappers expose this internal unwrapping helper.
        if (method_exists($candidateStorage, 'getInstanceOfStorage')) {
            $storage = $candidateStorage->getInstanceOfStorage($externalStorageClass);
        } elseif ($candidateStorage instanceof $externalStorageClass) {
            $storage = $candidateStorage;
        } else {
            $this->lastFailureCode = 'storage_cannot_be_unwrapped';
            return null;
        }
        if (!$storage instanceof $externalStorageClass) {
            $this->lastFailureCode = 'unwrapped_storage_type_mismatch';
            return null;
        }

        $path = ltrim($internalPath, '/');
        if ($path === '' || str_contains($path, "\0")) {
            $this->lastFailureCode = 'invalid_internal_path';
            return null;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                $this->lastFailureCode = 'unsafe_internal_path';
                return null;
            }
        }

        if (!method_exists($storage, 'createBaseUri') || !method_exists($storage, 'getToken') || !method_exists($storage, 'getPassword')) {
            $this->lastFailureCode = 'required_storage_methods_missing';
            return null;
        }

        try {
            // Init is needed for bearer shares: it resolves/refreshes the access
            // token using Nextcloud's existing federation implementation.
            $init = new ReflectionMethod(\OC\Files\Storage\DAV::class, 'init');
            $init->setAccessible(true);
            $init->invoke($storage);

            $baseUri = $storage->createBaseUri();
            $baseParts = parse_url($baseUri);
            if (!is_array($baseParts)
                || strtolower((string)($baseParts['scheme'] ?? '')) !== 'https'
                || empty($baseParts['host'])
                || isset($baseParts['user']) || isset($baseParts['pass'])
                || isset($baseParts['query']) || isset($baseParts['fragment'])) {
                // OCM discovery may intentionally expose a WebDAV endpoint on
                // a different host. Its URL comes from the already-configured
                // storage object; Nextcloud's HTTP client still applies its
                // DNS/local-address/SSRF policy to every actual request.
                $this->lastFailureCode = 'remote_base_uri_rejected';
                return null;
            }

            $authType = $this->readProperty($storage, 'authType');
            $bearerFlag = defined('OC\\Files\\Storage\\BearerAuthAwareSabreClient::AUTH_BEARER')
                ? constant('OC\\Files\\Storage\\BearerAuthAwareSabreClient::AUTH_BEARER')
                : 8;
            $bearer = is_int($authType) && (($authType & $bearerFlag) === $bearerFlag);

            $verify = $this->readProperty($storage, 'verify');
            // Nextcloud 35.0.3 does not expose an allowLocalAddress property on
            // OC\Files\Storage\DAV. Do not invent one or override the policy.
            // IClientService applies Nextcloud's normal remote-host validator,
            // DNS pinning and the global allow_local_remote_servers setting.
            if (!is_bool($verify)) {
                $this->lastFailureCode = 'tls_verification_setting_unavailable';
                return null;
            }

            $basicAuth = null;
            if (!$bearer) {
                $token = $storage->getToken();
                $password = $storage->getPassword();
                if (!is_string($token) || $token === '') {
                    $this->lastFailureCode = 'basic_auth_token_unavailable';
                    return null;
                }
                $basicAuth = [$token, is_string($password) ? $password : ''];
            } else {
                $bearerToken = $this->readProperty($storage, 'bearerToken');
                if (!is_string($bearerToken) || $bearerToken === '') {
                    $this->lastFailureCode = 'bearer_token_unavailable';
                    return null;
                }
            }

            // Same path encoding as OC\Files\Storage\DAV::encodePath().
            $encodedPath = str_replace('%2F', '/', rawurlencode($path));
            return new RemoteFileContext(
                $storage,
                rtrim($baseUri, '/') . '/' . $encodedPath,
                $bearer,
                $basicAuth,
                $verify,
            );
        } catch (\Throwable $exception) {
            // Deliberately keep only the exception class. Messages may contain
            // remote URLs or authentication details and must not enter logs.
            $this->lastFailureCode = 'adapter_exception_' . str_replace('\\', '_', get_class($exception));
            return null;
        }
    }

    private function readProperty(object $object, string $name): mixed {
        $property = new ReflectionProperty(\OC\Files\Storage\DAV::class, $name);
        $property->setAccessible(true);
        return $property->getValue($object);
    }
}
