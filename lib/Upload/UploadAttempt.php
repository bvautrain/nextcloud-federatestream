<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Upload;

use Throwable;

/**
 * Request-local state for one native Nextcloud DAV part-file upload.
 *
 * The object deliberately does not own the input stream. The storage wrapper
 * owns and closes that stream exactly once after the remote transport returns.
 */
final class UploadAttempt {
    public const CREATED = 'created';
    public const PREFLIGHT = 'preflight';
    public const PREFLIGHT_OK = 'preflight_ok';
    public const PUT_STARTED = 'put_started';
    public const STAGED = 'staged';
    public const PUBLISHING = 'publishing';
    public const PUBLISHED = 'published';
    public const FAILED = 'failed';

    private string $phase = self::CREATED;
    private bool $remoteObjectMayExist = false;
    private ?Throwable $failure = null;
    private ?string $failurePhase = null;

    public function __construct(
        public readonly string $id,
        public readonly string $localPartPath,
        public readonly string $remoteStagingPath,
        public readonly ?int $expectedBytes,
    ) {
    }

    public function beginPreflight(): void {
        $this->requirePhase(self::CREATED);
        $this->phase = self::PREFLIGHT;
    }

    public function completePreflight(): void {
        $this->requirePhase(self::PREFLIGHT);
        $this->phase = self::PREFLIGHT_OK;
    }

    public function beginPut(): void {
        $this->requirePhase(self::PREFLIGHT_OK);
        $this->phase = self::PUT_STARTED;
        // Once the request body may have reached A, a failed/ambiguous request
        // must be cleaned up remotely. Do not retry or replay the input stream.
        $this->remoteObjectMayExist = true;
    }

    public function completePut(): void {
        $this->requirePhase(self::PUT_STARTED);
        $this->phase = self::STAGED;
        $this->remoteObjectMayExist = true;
    }

    public function beginPublish(): void {
        $this->requirePhase(self::STAGED);
        $this->phase = self::PUBLISHING;
    }

    public function completePublish(): void {
        $this->requirePhase(self::PUBLISHING);
        $this->phase = self::PUBLISHED;
        $this->remoteObjectMayExist = false;
    }

    public function fail(Throwable $failure, bool $replacePrevious = false): void {
        if ($this->phase !== self::FAILED) {
            $this->failurePhase = $this->phase;
        }
        $this->phase = self::FAILED;
        if ($this->failure === null || $replacePrevious) {
            $this->failure = $failure;
        }
    }

    private function requirePhase(string $expected): void {
        if ($this->phase !== $expected) {
            throw new \LogicException(sprintf(
                'Transition upload invalide : phase %s, phase attendue %s.',
                $this->phase,
                $expected,
            ));
        }
    }

    public function getPhase(): string {
        return $this->phase;
    }

    public function getFailure(): ?Throwable {
        return $this->failure;
    }

    public function getFailurePhase(): ?string {
        return $this->failurePhase;
    }

    public function remoteObjectMayExist(): bool {
        return $this->remoteObjectMayExist;
    }

    public function getFailureClass(): ?string {
        return $this->failure === null ? null : $this->failure::class;
    }
}
