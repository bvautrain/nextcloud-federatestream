<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Transport;

use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Psr\Log\LoggerInterface;

/**
 * Requests bounded byte ranges from the authenticated remote DAV endpoint.
 * Every response must be an exact 206 with a matching Content-Range and
 * Content-Length before any bytes are accepted.
 */
final class RemoteRangeClient implements RemoteRangeProviderInterface {
    private IClient $client;
    private ?string $lastHeadFailureCode = null;
    private ?string $lastHeadExceptionClass = null;
    private ?int $lastHeadHttpStatus = null;

    public function chunkBytes(): int {
        return $this->chunkBytes;
    }

    public function __construct(
        IClientService $clientService,
        private RemoteFileContext $context,
        private int $connectTimeout,
        private int $readTimeout,
        private int $chunkBytes = 4_194_304,
        private ?LoggerInterface $logger = null,
    ) {
        if ($this->chunkBytes < 1_048_576 || $this->chunkBytes > 16_777_216) {
            throw new \InvalidArgumentException('La taille de bloc doit être comprise entre 1 et 16 Mio.');
        }
        $this->client = $clientService->newClient();
    }

    public function getLastHeadFailureCode(): string {
        return $this->lastHeadFailureCode ?? 'head_unknown_failure';
    }

    public function getLastHeadExceptionClass(): ?string {
        return $this->lastHeadExceptionClass;
    }

    public function getLastHeadHttpStatus(): ?int {
        return $this->lastHeadHttpStatus;
    }

    public function head(): ?RemoteFileMetadata {
        $this->lastHeadFailureCode = null;
        $this->lastHeadExceptionClass = null;
        $this->lastHeadHttpStatus = null;
        try {
            $response = $this->context->withNativeAuthRetry(function () {
                return $this->client->head(
                    $this->context->url,
                    $this->context->requestOptions(
                        ['Accept-Encoding' => 'identity'],
                        $this->connectTimeout,
                        $this->readTimeout,
                        ['http_errors' => true]
                    )
                );
            });

            if ($response->getStatusCode() !== 200) {
                $this->lastHeadHttpStatus = $response->getStatusCode();
                $this->lastHeadFailureCode = 'head_http_status_' . $this->lastHeadHttpStatus;
                return null;
            }
            $lengthHeader = trim($response->getHeader('Content-Length'));
            if ($lengthHeader === '' || !ctype_digit($lengthHeader)) {
                $this->lastHeadFailureCode = $lengthHeader === '' ? 'head_content_length_missing' : 'head_content_length_invalid';
                return null;
            }
            $size = filter_var($lengthHeader, FILTER_VALIDATE_INT);
            if ($size === false || $size < 0) {
                $this->lastHeadFailureCode = 'head_content_length_out_of_range';
                return null;
            }
            $etag = trim($response->getHeader('ETag'));
            // Stable entity validator is mandatory so all blocks belong to the
            // same remote version. Weak validators are insufficient for If-Match.
            if (!preg_match('/^"[\x21\x23-\x7E\x80-\xFF]*"$/D', $etag)) {
                $this->lastHeadFailureCode = 'head_strong_etag_missing_or_invalid';
                return null;
            }
            $lastModifiedHeader = trim($response->getHeader('Last-Modified'));
            $lastModified = $lastModifiedHeader !== '' ? strtotime($lastModifiedHeader) : null;
            $contentType = trim($response->getHeader('Content-Type'));
            if ($contentType === '' || preg_match('/[\r\n]/', $contentType)) {
                $contentType = 'application/octet-stream';
            }

            return new RemoteFileMetadata((int)$size, $etag, $lastModified === false ? null : $lastModified, $contentType);
        } catch (\Throwable $exception) {
            $this->lastHeadExceptionClass = get_class($exception);
            if ($exception instanceof \GuzzleHttp\Exception\RequestException && $exception->hasResponse()) {
                $this->lastHeadHttpStatus = $exception->getResponse()?->getStatusCode();
            }
            $this->lastHeadFailureCode = $this->lastHeadHttpStatus !== null
                ? 'head_http_status_' . $this->lastHeadHttpStatus
                : 'head_request_exception';
            return null;
        }
    }

    /**
     * @return resource A seekable in-memory stream for one verified block.
     */
    public function fetchBlock(RemoteFileMetadata $metadata, int $start, int $end) {
        if ($start < 0 || $end < $start || $end >= $metadata->size || ($end - $start + 1) > $this->chunkBytes) {
            throw new RuntimeException('Plage distante invalide.');
        }
        $expectedLength = $end - $start + 1;
        $rangeHeader = sprintf('bytes=%d-%d', $start, $end);
        $sink = null;

        $headers = [
            'Accept-Encoding' => 'identity',
            'Range' => $rangeHeader,
            'If-Match' => $metadata->etag,
        ];
        $responseStatus = null;
        $rangeFailureCode = null;
        $receivedRange = '';
        $receivedLength = '';
        $receivedEncoding = '';
        $etagMatches = false;
        $onHeaders = static function (ResponseInterface $response) use ($start, $end, $metadata, $expectedLength, &$responseStatus, &$rangeFailureCode, &$receivedRange, &$receivedLength, &$receivedEncoding, &$etagMatches): void {
            $responseStatus = $response->getStatusCode();
            // Let Guzzle's http_errors middleware turn 401 into ClientException;
            // Nextcloud's withAuthRetry() can then refresh an expired Bearer token.
            // A small error body is bounded by the progress callback below.
            if ($responseStatus === 401) {
                return;
            }
            $expectedRange = sprintf('bytes %d-%d/%d', $start, $end, $metadata->size);
            $actualRange = trim($response->getHeaderLine('Content-Range'));
            $contentLength = trim($response->getHeaderLine('Content-Length'));
            $encoding = strtolower(trim($response->getHeaderLine('Content-Encoding')));
            $responseEtag = trim($response->getHeaderLine('ETag'));
            $receivedRange = $actualRange;
            $receivedLength = $contentLength;
            $receivedEncoding = $encoding;
            $etagMatches = hash_equals($metadata->etag, $responseEtag);
            if ($responseStatus !== 206) {
                $rangeFailureCode = 'range_http_status_' . $responseStatus;
            } elseif ($actualRange !== $expectedRange) {
                $rangeFailureCode = 'range_content_range_mismatch';
            } elseif ($contentLength !== (string)$expectedLength) {
                $rangeFailureCode = 'range_content_length_mismatch';
            } elseif ($encoding !== '' && $encoding !== 'identity') {
                $rangeFailureCode = 'range_content_encoding_unsupported';
            } elseif (!$etagMatches) {
                $rangeFailureCode = 'range_etag_mismatch';
            }
            if ($rangeFailureCode !== null) {
                throw new RuntimeException('Le serveur distant ne respecte pas strictement la plage demandée.');
            }
        };
        $progress = static function ($downloadTotal, $downloaded, $uploadTotal, $uploaded) use (&$responseStatus, $expectedLength): void {
            // Error responses should be tiny; never let a remote 401 body grow
            // the memory sink without bound while Nextcloud prepares token refresh.
            $maximum = $responseStatus === 401 ? 65_536 : $expectedLength;
            if ($downloaded > $maximum) {
                throw new RuntimeException('Réponse distante trop volumineuse pour le buffer borné.');
            }
        };

        try {
            $response = $this->context->withNativeAuthRetry(function () use ($headers, &$sink, &$responseStatus, $onHeaders, $progress) {
                $responseStatus = null;
                // A failed Bearer request may write its 401 body to the sink
                // before Nextcloud refreshes the token. Create a fresh memory
                // stream on every attempt so a retry cannot append to it.
                if (is_resource($sink)) {
                    fclose($sink);
                }
                $sink = fopen('php://memory', 'w+b');
                if (!is_resource($sink)) {
                    throw new RuntimeException('Impossible de créer le buffer mémoire borné.');
                }
                // stream=true makes Nextcloud's IResponse expose the underlying
                // resource instead of converting the block into a PHP string.
                // The explicit sink is php://memory, and Range caps it to the
                // configured block size (1–16 MiB).
                $options = $this->context->requestOptions($headers, $this->connectTimeout, $this->readTimeout, [
                    'stream' => true,
                    'sink' => $sink,
                    'on_headers' => $onHeaders,
                    'progress' => $progress,
                    'http_errors' => true,
                ]);
                return $this->client->get($this->context->url, $options);
            });
            if ($response->getStatusCode() !== 206
                || trim($response->getHeader('Content-Range')) !== sprintf('bytes %d-%d/%d', $start, $end, $metadata->size)
                || trim($response->getHeader('Content-Length')) !== (string)$expectedLength
                || !hash_equals($metadata->etag, trim($response->getHeader('ETag')))) {
                throw new RuntimeException('Réponse distante de plage invalide.');
            }

            $body = $response->getBody();
            if (is_resource($body) && $body !== $sink) {
                // The selected transport must write into our explicit
                // php://memory sink. Refuse unknown streams: they may be backed
                // by php://temp or another disk-spooled implementation.
                fclose($body);
                throw new RuntimeException('Le client HTTP n’a pas utilisé le buffer mémoire imposé.');
            }
            if (is_string($body)) {
                // Defensive fallback for a client wrapper returning a string.
                // Rewrite the sink so a pre-populated sink cannot duplicate it.
                if (!rewind($sink) || !ftruncate($sink, 0)
                    || strlen($body) !== $expectedLength
                    || fwrite($sink, $body) !== $expectedLength) {
                    throw new RuntimeException('Taille de bloc distante incorrecte.');
                }
            }

            if (!is_resource($sink) || !rewind($sink)) {
                throw new RuntimeException('Impossible de repositionner le bloc mémoire.');
            }
            $stat = fstat($sink);
            if (!is_array($stat) || !isset($stat['size']) || (int)$stat['size'] !== $expectedLength) {
                throw new RuntimeException('Le bloc mémoire ne correspond pas exactement à la longueur annoncée.');
            }
            $meta = stream_get_meta_data($sink);
            if (($meta['uri'] ?? '') !== 'php://memory' || ($meta['seekable'] ?? false) !== true) {
                throw new RuntimeException('Le buffer de réponse n’est pas un flux mémoire seekable.');
            }
            $stream = $sink;
            $sink = null;
            return $stream;
        } catch (\Throwable $exception) {
            $httpStatus = $responseStatus;
            if ($httpStatus === null && $exception instanceof \GuzzleHttp\Exception\RequestException && $exception->hasResponse()) {
                $httpStatus = $exception->getResponse()?->getStatusCode();
            }
            $this->logger?->warning('FederatedStream: échec d’une plage distante.', [
                'app' => 'federatedstream',
                'stage' => 'remote_range',
                'reason_code' => $rangeFailureCode ?? 'range_request_exception',
                'exception_class' => get_class($exception),
                'http_status' => $httpStatus,
                'range_start' => $start,
                'range_end' => $end,
                'file_size' => $metadata->size,
                'received_content_range' => $receivedRange,
                'received_content_length' => $receivedLength,
                'received_content_encoding' => $receivedEncoding,
                'etag_matches' => $etagMatches,
            ]);
            if (isset($stream) && is_resource($stream)) {
                fclose($stream);
            }
            if (is_resource($sink)) {
                fclose($sink);
            }
            throw $exception;
        }
    }
}
