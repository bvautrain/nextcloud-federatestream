<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Sabre;

/**
 * Restricts the authenticated DAV plugin to the current user's Files tree.
 * Sabre's RequestInterface::getPath() returns a decoded path relative to the
 * server base URI, so /remote.php/dav/files/{uid}/x becomes files/{uid}/x.
 */
final class AuthenticatedDavPathScope {
    public static function isUserFilesPath(string $relativePath): bool {
        $path = ltrim($relativePath, '/');
        if (!str_starts_with($path, 'files/')) {
            return false;
        }

        $remainder = substr($path, strlen('files/'));
        $separator = strpos($remainder, '/');
        $userId = $separator === false ? $remainder : substr($remainder, 0, $separator);

        return $userId !== '' && $userId !== '.' && $userId !== '..' && !str_contains($userId, "\0");
    }
}
