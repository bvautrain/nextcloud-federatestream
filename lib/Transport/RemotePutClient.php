<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Transport;

use OCA\FederatedStream\Upload\UploadAttempt;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * One-shot WebDAV PUT client for Nextcloud 35 federated storage.
 *
 * The input is a non-replayable request stream. It is never copied into a
 * string, temporary file, PSR-7 replay buffer or automatic retry middleware.
 * The caller owns stream closure so antivirus/CallbackWrapper close hooks run
 * exactly once after the remote operation has completed.
 */
final class RemotePutClient {
    private IClient $client;
    private ?int $lastHttpStatus = null;

    public function __construct(
        IClientService $clientService,
        private RemoteFileContext $context,
        private int $connectTimeout,
        private int $preflightTimeout,
        private int $idleTimeout,
        private LoggerInterface $logger,
    ) {
        $this->client = $clientService->newClient();
    }

    /**
     * @param resource $stream
     */
    public function upload($stream, ?int $size, string $contentType, UploadAttempt $attempt): int {
        if (!is_resource($stream)) {
            throw new RuntimeException('Le corps PUT fédéré doit être un flux PHP lisible.');
        }

        if ($size === null) {
            $size = $this->inferRemainingSize($stream);
        }
        if ($size === null || $size < 0) {
            throw new RuntimeException('La taille de l’upload fédéré est inconnue ; aucun PUT sans Content-Length ne sera tenté.');
        }
        if ($attempt->expectedBytes !== null && $attempt->expectedBytes !== $size) {
            throw new RuntimeException('La taille du flux ne correspond pas à la taille annoncée par Nextcloud.');
        }

        $this->preflightAuthentication($attempt);

        $headers = [
            'Content-Type' => $contentType !== '' ? $contentType : 'application/octet-stream',
            'Accept-Encoding' => 'identity',
            'Content-Length' => (string)$size,
        ];

        $startedAt = hrtime(true);
        $lastProgressLogAt = 0.0;
        $lastProgressBytes = 0;
        $progressObserved = false;
        $maxUploadedBytes = 0;
        $progress = function (
            float $downloadTotal,
            float $downloadedBytes,
            float $uploadTotal,
            float $uploadedBytes,
        ) use ($attempt, &$lastProgressLogAt, &$lastProgressBytes, &$progressObserved, &$maxUploadedBytes): void {
            // Detect browser disconnects where PHP/FPM can observe them. This is
            // best-effort: a proxy may keep its upstream connection alive after
            // the browser has gone away.
            if (function_exists('connection_aborted') && connection_aborted() !== 0) {
                throw new RuntimeException('Le client HTTP a interrompu l’upload.');
            }

            $progressObserved = true;
            $maxUploadedBytes = max($maxUploadedBytes, (int)$uploadedBytes);
            $now = microtime(true);
            $delta = (int)$uploadedBytes - $lastProgressBytes;
            if ($delta >= 64 * 1_048_576 || ($uploadedBytes > 0 && $now - $lastProgressLogAt >= 30)) {
                $this->logger->debug('FederatedStream: progression du PUT distant.', [
                    'app' => 'federatedstream',
                    'stage' => 'remote_put_progress',
                    'upload_id' => $attempt->id,
                    'uploaded_bytes' => (int)$uploadedBytes,
                    'expected_bytes' => $uploadTotal > 0 ? $uploadTotal : $attempt->expectedBytes,
                ]);
                $lastProgressLogAt = $now;
                $lastProgressBytes = (int)$uploadedBytes;
            }
        };

        $options = $this->context->requestOptions(
            $headers,
            $this->connectTimeout,
            $this->preflightTimeout,
            [
                'body' => $stream,
                // No total timeout: multi-GiB uploads can legitimately run for
                // hours. The connect timeout and cURL low-speed timer bound
                // connection setup and inactivity instead.
                'timeout' => 0,
                'http_errors' => false,
                'expect' => false,
                'version' => '1.1',
                'progress' => $progress,
                'curl' => $this->curlOptions(),
            ],
        );

        $attempt->beginPut();
        $this->logger->debug('FederatedStream: début de l’envoi du corps PUT vers A.', [
            'app' => 'federatedstream',
            'stage' => 'remote_put_body_start',
            'upload_id' => $attempt->id,
            'expected_bytes' => $size,
            'http_version' => '1.1',
            'idle_timeout_seconds' => $this->idleTimeout,
        ]);

        try {
            $response = $this->client->put($this->context->url, $options);
        } catch (Throwable $exception) {
            $this->logger->warning('FederatedStream: exception pendant le PUT distant.', [
                'app' => 'federatedstream',
                'stage' => 'remote_put_body_failed',
                'upload_id' => $attempt->id,
                'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 1),
                'exception_class' => $exception::class,
                'curl_errno' => $this->extractCurlErrno($exception),
            ]);
            throw $exception;
        }

        $status = $response->getStatusCode();
        $this->lastHttpStatus = $status;
        $this->closeResponseBody($response);

        if (!in_array($status, [200, 201, 204], true)) {
            $this->logger->warning('FederatedStream: le serveur DAV distant a refusé le PUT.', [
                'app' => 'federatedstream',
                'stage' => 'remote_put_http_failed',
                'upload_id' => $attempt->id,
                'remote_http_status' => $status,
                'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 1),
            ]);
            throw new RemoteDavException($status, 'PUT');
        }

        if ($size > 0 && $progressObserved && $maxUploadedBytes < $size) {
            $this->logger->warning('FederatedStream: réponse DAV positive reçue avant confirmation de tous les octets du corps.', [
                'app' => 'federatedstream',
                'stage' => 'remote_put_short_body',
                'upload_id' => $attempt->id,
                'remote_http_status' => $status,
                'uploaded_bytes' => $maxUploadedBytes,
                'expected_bytes' => $size,
            ]);
            throw new RuntimeException('Le serveur distant a répondu avant que tous les octets annoncés soient transmis.');
        }

        if ($size > 0 && !$progressObserved) {
            // Nextcloud 35 uses the cURL-backed HTTP client. Keep the 2xx result
            // but make the missing telemetry explicit rather than claiming that
            // the returned Content-Length is an independently measured count.
            $this->logger->warning('FederatedStream: progression cURL indisponible ; taille distante non mesurée indépendamment.', [
                'app' => 'federatedstream',
                'stage' => 'remote_put_progress_unavailable',
                'upload_id' => $attempt->id,
                'expected_bytes' => $size,
            ]);
        }

        $attempt->completePut();
        $this->logger->debug('FederatedStream: le serveur DAV distant a confirmé le PUT.', [
            'app' => 'federatedstream',
            'stage' => 'remote_put_complete',
            'upload_id' => $attempt->id,
            'remote_http_status' => $status,
            'reported_bytes' => $size,
            'curl_uploaded_bytes' => $progressObserved ? $maxUploadedBytes : null,
            'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 1),
        ]);

        // Return the measured cURL upload count when available. The remote 2xx
        // response remains mandatory; a progress/body-length mismatch above
        // is treated as an incomplete upload and is never published.
        return $progressObserved ? $maxUploadedBytes : $size;
    }

    public function getLastHttpStatus(): ?int {
        return $this->lastHttpStatus;
    }

    private function extractHttpStatus(Throwable $exception): ?int {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if (method_exists($current, 'getResponse')) {
                try {
                    $response = $current->getResponse();
                    if (is_object($response) && method_exists($response, 'getStatusCode')) {
                        $status = $response->getStatusCode();
                        if (is_int($status) && $status >= 100 && $status <= 599) {
                            return $status;
                        }
                    }
                } catch (Throwable) {
                    // Diagnostic inspection must not replace the real failure.
                }
            }
            if (method_exists($current, 'getHandlerContext')) {
                try {
                    $context = $current->getHandlerContext();
                    if (is_array($context) && isset($context['http_code']) && is_numeric($context['http_code'])) {
                        $status = (int)$context['http_code'];
                        if ($status >= 100 && $status <= 599) {
                            return $status;
                        }
                    }
                } catch (Throwable) {
                    // Diagnostic inspection must not replace the real failure.
                }
            }
        }
        return null;
    }

    private function preflightAuthentication(UploadAttempt $attempt): void {
        $parentUrl = $this->parentUrl($this->context->url);
        $attempt->beginPreflight();
        $startedAt = hrtime(true);
        $this->logger->debug('FederatedStream: contrôle WebDAV préalable avant consommation du flux.', [
            'app' => 'federatedstream',
            'stage' => 'remote_preflight_start',
            'upload_id' => $attempt->id,
        ]);

        try {
            $response = $this->context->withNativeAuthRetry(function () use ($parentUrl) {
                return $this->client->request(
                    'PROPFIND',
                    $parentUrl,
                    $this->context->requestOptions(
                        ['Depth' => '0', 'Accept-Encoding' => 'identity'],
                        $this->connectTimeout,
                        $this->preflightTimeout,
                        ['http_errors' => true, 'expect' => false],
                    ),
                );
            });
        } catch (Throwable $exception) {
            $status = $this->extractHttpStatus($exception);
            if ($status !== null) {
                $this->lastHttpStatus = $status;
            }
            $context = [
                'app' => 'federatedstream',
                'stage' => 'remote_preflight_failed',
                'upload_id' => $attempt->id,
                'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 1),
                'exception_class' => $exception::class,
                'curl_errno' => $this->extractCurlErrno($exception),
            ];
            if ($status !== null) {
                $context['remote_http_status'] = $status;
            }
            $this->logger->warning('FederatedStream: échec du contrôle WebDAV préalable.', $context);
            if ($status !== null) {
                throw new RemoteDavException($status, 'PROPFIND préalable', $exception);
            }
            throw $exception;
        }

        $status = $response->getStatusCode();
        $this->closeResponseBody($response);
        if (!in_array($status, [200, 207], true)) {
            $this->logger->warning('FederatedStream: contrôle WebDAV préalable refusé.', [
                'app' => 'federatedstream',
                'stage' => 'remote_preflight_http_failed',
                'upload_id' => $attempt->id,
                'remote_http_status' => $status,
                'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 1),
            ]);
            throw new RemoteDavException($status, 'PROPFIND préalable');
        }

        $attempt->completePreflight();
        $this->logger->debug('FederatedStream: contrôle WebDAV préalable accepté.', [
            'app' => 'federatedstream',
            'stage' => 'remote_preflight_complete',
            'upload_id' => $attempt->id,
            'remote_http_status' => $status,
            'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 1),
        ]);
    }

    private function parentUrl(string $url): string {
        $parts = parse_url($url);
        if (!is_array($parts)
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || !isset($parts['path'])
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('URL DAV distante non valide pour le contrôle d’accès.');
        }

        $path = (string)$parts['path'];
        $lastSlash = strrpos($path, '/');
        if ($lastSlash === false) {
            throw new RuntimeException('Chemin parent DAV absent.');
        }

        $host = (string)$parts['host'];
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }
        $authority = $host;
        if (isset($parts['port'])) {
            $authority .= ':' . $parts['port'];
        }

        return 'https://' . $authority . substr($path, 0, $lastSlash + 1);
    }

    /** @param resource $stream */
    private function inferRemainingSize($stream): ?int {
        $metadata = stream_get_meta_data($stream);
        if (!is_array($metadata) || !($metadata['seekable'] ?? false)) {
            return null;
        }
        $position = ftell($stream);
        $stat = fstat($stream);
        if (!is_int($position) || !is_array($stat) || !isset($stat['size'])) {
            return null;
        }
        $size = (int)$stat['size'] - $position;
        return $size >= 0 ? $size : null;
    }

    /** @return array<int|string,mixed> */
    private function curlOptions(): array {
        $options = [];
        if (defined('CURLOPT_HTTP_VERSION') && defined('CURL_HTTP_VERSION_1_1')) {
            $options[\CURLOPT_HTTP_VERSION] = \CURL_HTTP_VERSION_1_1;
        }
        if (defined('CURLOPT_LOW_SPEED_LIMIT')) {
            // Treat a transfer stalled below 1 KiB/s for the configured idle
            // window as failed, so the DAV lock is not held indefinitely.
            $options[\CURLOPT_LOW_SPEED_LIMIT] = 1024;
        }
        if (defined('CURLOPT_LOW_SPEED_TIME')) {
            $options[\CURLOPT_LOW_SPEED_TIME] = max(1, $this->idleTimeout);
        }
        return $options;
    }

    private function closeResponseBody(object $response): void {
        try {
            if (method_exists($response, 'getBody')) {
                $body = $response->getBody();
                if (is_object($body) && method_exists($body, 'close')) {
                    $body->close();
                }
            }
        } catch (Throwable) {
            // Closing a small response body must not mask its status/result.
        }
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
