<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Transport;

final class RemoteFileMetadata {
    public function __construct(
        public readonly int $size,
        public readonly string $etag,
        public readonly ?int $lastModified,
        public readonly string $contentType,
    ) {
    }

    public function lastModifiedHeader(): ?string {
        return $this->lastModified !== null ? gmdate('D, d M Y H:i:s', $this->lastModified) . ' GMT' : null;
    }
}
