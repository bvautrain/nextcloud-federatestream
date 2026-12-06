<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Transport;

interface RemoteRangeProviderInterface {
    public function chunkBytes(): int;

    /** @return resource One response body for exactly the requested byte range. */
    public function fetchBlock(RemoteFileMetadata $metadata, int $start, int $end);
}
