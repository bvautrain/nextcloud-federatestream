<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Stream;

use OCA\FederatedStream\Transport\RemoteFileMetadata;
use OCA\FederatedStream\Transport\RemoteRangeProviderInterface;
use RuntimeException;

/**
 * Pull-based reader: the next remote range is requested only when the DAV
 * response consumer reads past the current block. At most one 1 MiB block is
 * held by this session at any moment.
 */
final class RemoteRangeSession {
    /** @var resource|null */
    private $current = null;
    private int $currentRemaining = 0;
    private int $nextOffset;
    private int $position = 0;
    private bool $closed = false;

    public function __construct(
        private RemoteRangeProviderInterface $client,
        private RemoteFileMetadata $metadata,
        private int $start,
        private int $end,
    ) {
        $this->nextOffset = $start;
    }

    public function prime(): void {
        if ($this->end < $this->start) {
            return;
        }
        $this->loadNextBlock();
    }

    public function read(int $length): string {
        if ($this->closed || $length <= 0 || $this->eof()) {
            return '';
        }
        if (connection_aborted()) {
            $this->close();
            return '';
        }
        if (!is_resource($this->current) && !$this->loadNextBlock()) {
            return '';
        }

        $readLength = min($length, $this->currentRemaining);
        $data = fread($this->current, $readLength);
        if ($data === false || $data === '') {
            throw new RuntimeException('Le flux distant s’est interrompu avant la fin du bloc.');
        }
        $actualLength = strlen($data);
        $this->currentRemaining -= $actualLength;
        $this->position += $actualLength;

        if ($this->currentRemaining === 0) {
            // Enforce the advertised Content-Length; extra bytes are not silently
            // accepted, even if a remote DAV implementation is malformed.
            $extra = fread($this->current, 1);
            if ($extra !== '' && $extra !== false) {
                throw new RuntimeException('Le serveur distant a envoyé plus d’octets que la plage annoncée.');
            }
            fclose($this->current);
            $this->current = null;
        }
        return $data;
    }

    public function eof(): bool {
        return $this->closed || $this->nextOffset > $this->end && !is_resource($this->current);
    }

    public function tell(): int {
        return $this->position;
    }

    public function size(): int {
        return max(0, $this->end - $this->start + 1);
    }

    public function close(): void {
        if (is_resource($this->current)) {
            fclose($this->current);
        }
        $this->current = null;
        $this->currentRemaining = 0;
        $this->closed = true;
    }

    private function loadNextBlock(): bool {
        if ($this->closed || $this->nextOffset > $this->end) {
            return false;
        }
        if (connection_aborted()) {
            $this->close();
            return false;
        }

        $blockEnd = min($this->end, $this->nextOffset + $this->client->chunkBytes() - 1);
        $this->current = $this->client->fetchBlock($this->metadata, $this->nextOffset, $blockEnd);
        $this->currentRemaining = $blockEnd - $this->nextOffset + 1;
        $this->nextOffset = $blockEnd + 1;
        return true;
    }
}
