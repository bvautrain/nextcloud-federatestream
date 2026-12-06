<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Policy;

/** Helpers for the temporary filename used by Nextcloud 35 DAV PUT. */
final class FederatedUploadPath {
    private const HASHED_PART_PATTERN = '/\A([a-f0-9]{32})\.ocTransferId([0-9]+)\.part\z/iD';

    public static function isPartFile(string $path): bool {
        $basename = basename(str_replace('\\', '/', $path));
        return preg_match(self::HASHED_PART_PATTERN, $basename) === 1;
    }

    /**
     * Map Nextcloud's local .part staging name to a remote name accepted by
     * Nextcloud's public DAV endpoint. Nextcloud always forbids the .part
     * extension, even if it is omitted from forbidden_filename_extensions.
     * The remote file is renamed to the final target after the PUT succeeds.
     */
    public static function remoteStagingPath(string $path): ?string {
        $normalized = str_replace('\\', '/', $path);
        $basename = basename($normalized);
        if (preg_match(self::HASHED_PART_PATTERN, $basename, $matches) !== 1) {
            return null;
        }

        $remoteBasename = 'federatedstream-' . strtolower($matches[1]) . '-' . $matches[2] . '.fstmp';
        $lastSlash = strrpos($normalized, '/');
        if ($lastSlash === false) {
            return $remoteBasename;
        }
        return substr($normalized, 0, $lastSlash + 1) . $remoteBasename;
    }

    /**
     * Nextcloud 35.0.3 hashes the original basename with xxh128 when
     * part_file_in_storage=true. Match that hash against the current DAV URI
     * basename before using its extension for the upload exclusion policy.
     * The request path is used only for this comparison, never to build a URL.
     */
    public static function matchesOriginalFilename(string $partPath, string $requestPath): bool {
        if (!self::isPartFile($partPath)) {
            return false;
        }

        $partBasename = basename(str_replace('\\', '/', $partPath));
        if (preg_match(self::HASHED_PART_PATTERN, $partBasename, $matches) !== 1) {
            return false;
        }

        $requestPath = str_replace('\\', '/', $requestPath);
        $filename = basename($requestPath);
        if ($filename === '' || $filename === '.' || $filename === '..') {
            return false;
        }

        return hash_equals(strtolower($matches[1]), hash('xxh128', $filename));
    }
}
