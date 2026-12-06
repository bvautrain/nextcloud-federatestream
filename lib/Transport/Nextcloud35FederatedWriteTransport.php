<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Transport;

use OCA\FederatedStream\Upload\UploadAttempt;
use OCP\Files\GenericFileException;
use OCP\Files\Storage\IStorage;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;
use Throwable;
use RuntimeException;

/** Nextcloud 35-specific adapter for direct, streamed PUT writes. */
final class Nextcloud35FederatedWriteTransport {
    public function __construct(
        private Nextcloud35FederatedStorageAdapter $adapter,
        private IClientService $httpClientService,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param resource $stream
     * @param array{connect_timeout:int,read_timeout:int,idle_timeout:int} $settings
     */
    public function writeStream(
        IStorage $storage,
        string $path,
        $stream,
        ?int $size,
        string $contentType,
        array $settings,
        UploadAttempt $attempt,
    ): int {
        $context = $this->adapter->describe($storage, $path);
        if ($context === null) {
            $exception = new RuntimeException('Le stockage fédéré ne peut pas être résolu pour cet upload.');
            $attempt->fail($exception);
            $this->logger->warning('FederatedStream: impossible de résoudre le stockage distant pour un upload direct.', [
                'app' => 'federatedstream',
                'stage' => 'upload_adapter',
                'upload_id' => $attempt->id,
                'reason_code' => $this->adapter->getLastFailureCode(),
            ]);
            throw $exception;
        }

        // Match Nextcloud's native DAV write behaviour: invalidate potentially
        // stale stat/file metadata before and after the remote mutation.
        $context->invalidateStorageCaches($path);
        $startedAt = hrtime(true);
        $client = null;

        try {
            // The configured read timeout belongs to range reads. For the
            // small PROPFIND preflight, cap it to 60 s; the actual PUT has no
            // total-duration timeout and is bounded by the idle-speed timer.
            $preflightTimeout = max(10, min($settings['read_timeout'], 60));
            $client = new RemotePutClient(
                $this->httpClientService,
                $context,
                $settings['connect_timeout'],
                $preflightTimeout,
                $settings['idle_timeout'],
                $this->logger,
            );

            return $client->upload($stream, $size, $contentType, $attempt);
        } catch (Throwable $exception) {
            $attempt->fail($exception);
            $logContext = [
                'app' => 'federatedstream',
                'stage' => 'upload_transport_failed',
                'upload_id' => $attempt->id,
                'upload_phase' => $attempt->getFailurePhase() ?? $attempt->getPhase(),
                'transport_error_class' => $exception::class,
                'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 1),
            ];
            $remoteStatus = $exception instanceof RemoteDavException
                ? $exception->httpStatus
                : ($client instanceof RemotePutClient ? $client->getLastHttpStatus() : null);
            if ($remoteStatus !== null) {
                $logContext['remote_http_status'] = $remoteStatus;
            }
            $curlErrno = $this->extractCurlErrno($exception);
            if ($curlErrno !== null) {
                $logContext['curl_errno'] = $curlErrno;
            }
            $this->logger->warning('FederatedStream: échec du transport PUT fédéré.', $logContext);

            // Preserve native antivirus/content-validation exceptions. They are
            // not transport failures and Nextcloud must keep its own handling.
            $fileException = $this->findGenericFileException($exception);
            if ($fileException !== null) {
                throw $fileException;
            }

            throw new RuntimeException('Le transfert du fichier vers le stockage fédéré a échoué.', 0, $exception);
        } finally {
            $context->invalidateStorageCaches($path);
        }
    }

    private function findGenericFileException(Throwable $exception): ?GenericFileException {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof GenericFileException) {
                return $current;
            }
        }
        return null;
    }

    private function extractCurlErrno(Throwable $exception): ?int {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if (!method_exists($current, 'getHandlerContext')) {
                continue;
            }
            try {
                $context = $current->getHandlerContext();
                if (is_array($context) && isset($context['errno']) && is_numeric($context['errno'])) {
                    return (int)$context['errno'];
                }
            } catch (Throwable) {
                // Diagnostic enrichment must never replace the upload failure.
            }
        }
        return null;
    }
}
