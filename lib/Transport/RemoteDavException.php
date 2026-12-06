<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Transport;

use RuntimeException;

final class RemoteDavException extends RuntimeException {
    public function __construct(
        public readonly int $httpStatus,
        string $operation,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(sprintf('Le serveur DAV distant a refusé %s (HTTP %d).', $operation, $httpStatus), 0, $previous);
    }
}
