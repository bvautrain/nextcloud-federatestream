<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Policy;

/**
 * Decision policy for whole-folder archive downloads from federated shares.
 * Unknown folder sizes are blocked while protection is enabled (fail closed).
 */
final class FederatedFolderDownloadPolicy {
    public const BYTES_PER_MIB = 1_048_576;

    public function shouldBlock(
        bool $enabled,
        bool $isFederatedMount,
        bool $isWholeFolderDownload,
        int|float|null $folderSizeBytes,
        int $limitMiB,
    ): bool {
        if (!$enabled || !$isFederatedMount || !$isWholeFolderDownload) {
            return false;
        }

        // A missing, negative, or non-finite size cannot safely be treated as small.
        if ($folderSizeBytes === null || !is_finite((float)$folderSizeBytes) || $folderSizeBytes < 0) {
            return true;
        }

        $limitBytes = $limitMiB * self::BYTES_PER_MIB;
        return $folderSizeBytes > $limitBytes;
    }
}
