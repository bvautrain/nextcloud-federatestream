<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Exception;

use RuntimeException;

/**
 * A direct remote PUT failed, but the federated mount itself is not necessarily
 * unavailable. Keep this distinct from StorageNotAvailableException so DAV can
 * report the write failure without classifying the whole storage as offline.
 */
final class FederatedUploadException extends RuntimeException {
}
