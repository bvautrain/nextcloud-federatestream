<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Sabre;

use OCA\FederatedStream\Config\ConfigService;
use OCA\FederatedStream\Policy\ExtensionFilter;
use OCA\FederatedStream\Stream\RangeStreamWrapper;
use OCA\FederatedStream\Stream\RemoteRangeSession;
use OCA\FederatedStream\Transport\Nextcloud35FederatedStorageAdapter;
use OCA\FederatedStream\Transport\RemoteRangeClient;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * Overrides only GET for readable files on Nextcloud's incoming federated
 * storage on either the authenticated DAV endpoint or a public-share DAV
 * endpoint. The appropriate Nextcloud DAV bootstrap performs authentication
 * and permission checks before the Sabre method:GET handler is invoked.
 */
final class FederatedStreamingPlugin extends ServerPlugin {
    private Server $server;
    private RangeHeaderParser $rangeParser;

    public function __construct(
        private ConfigService $config,
        private ExtensionFilter $extensionFilter,
        private IClientService $httpClientService,
        private LoggerInterface $logger,
        private bool $authenticatedDav = false,
    ) {
        $this->rangeParser = new RangeHeaderParser();
    }

    public function initialize(Server $server): void {
        $this->server = $server;
        // Sabre core GET runs at priority 100. We retain all earlier
        // beforeMethod/precondition/ACL processing and only take over the body.
        $server->on('method:GET', [$this, 'httpGet'], 90);
    }

    public function getPluginName(): string {
        return 'federatedstream';
    }

    public function httpGet(RequestInterface $request, ResponseInterface $response): bool {
        $settings = $this->config->getSettings();
        if (!$settings['streaming_enabled']) {
            return true;
        }

        $isFederatedCandidate = false;
        try {
            // The authenticated server also serves calendars and address books.
            // Restrict that registration to the files/{user}/ subtree. Public DAV
            // has a different root (the public share itself), so it is not subject
            // to this path prefix check.
            if ($this->authenticatedDav
                && !AuthenticatedDavPathScope::isUserFilesPath($request->getPath())) {
                return true;
            }

            $sabreNode = $this->server->tree->getNodeForPath($request->getPath());
            // Nextcloud's DAV file node exposes the FileInfo object resolved by
            // the authenticated DAV tree after the request's auth/ACL stage.
            if (!is_a($sabreNode, 'OCA\\DAV\\Connector\\Sabre\\File') || !method_exists($sabreNode, 'getFileInfo')) {
                return true;
            }
            $info = $sabreNode->getFileInfo();
            if (!$info->isReadable() || $info->getType() !== \OCP\Files\FileInfo::TYPE_FILE) {
                return true;
            }

            $storage = $info->getStorage();
            $federatedStorageClass = 'OCA\\Files_Sharing\\External\\Storage';
            if (!class_exists($federatedStorageClass) || !$storage->instanceOfStorage($federatedStorageClass)) {
                return true;
            }
            $isFederatedCandidate = true;

            if ($this->config->isDiagnosticsEnabled()) {
                $this->logger->debug('FederatedStream: fichier fédéré lisible détecté sur DAV.', [
                    'app' => 'federatedstream',
                    'dav_scope' => $this->authenticatedDav ? 'authenticated' : 'public',
                    'file_extension' => strtolower(pathinfo($info->getName(), PATHINFO_EXTENSION)),
                ]);
            }

            if (!$this->extensionFilter->isStreamCandidate(
                $info->getName(),
                $info->getMimetype(),
                $settings['document_filter_enabled'],
                $settings['excluded_extensions']
            )) {
                return true;
            }

            $adapter = new Nextcloud35FederatedStorageAdapter();
            $context = $adapter->describe($storage, $info->getInternalPath());
            if ($context === null) {
                if ($this->config->isDiagnosticsEnabled()) {
                    $this->logger->warning('FederatedStream: adaptateur du stockage fédéré indisponible.', [
                        'app' => 'federatedstream',
                        'stage' => 'storage_adapter',
                        'reason_code' => $adapter->getLastFailureCode(),
                    ]);
                }
                return $this->serviceUnavailable($response);
            }

            $remote = new RemoteRangeClient(
                $this->httpClientService,
                $context,
                $settings['connect_timeout'],
                $settings['read_timeout'],
                $settings['buffer_mib'] * 1_048_576,
                $this->logger,
            );
            $metadata = $remote->head();
            if ($metadata === null) {
                if ($this->config->isDiagnosticsEnabled()) {
                    $this->logger->warning('FederatedStream: HEAD distant refusé ou métadonnées insuffisantes.', [
                        'app' => 'federatedstream',
                        'stage' => 'remote_head',
                        'reason_code' => $remote->getLastHeadFailureCode(),
                        'http_status' => $remote->getLastHeadHttpStatus(),
                        'exception_class' => $remote->getLastHeadExceptionClass(),
                    ]);
                }
                return $this->serviceUnavailable($response);
            }

            $this->setRepresentationHeaders($response, $metadata->contentType, $metadata->etag, $metadata->lastModifiedHeader());
            $filename = $info->getName();
            $fallbackName = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'download';
            $response->setHeader(
                'Content-Disposition',
                'attachment; filename*=UTF-8\'\'' . rawurlencode($filename) . '; filename="' . $fallbackName . '"'
            );

            $originalMethod = strtoupper((string)$request->getHeader('X-Sabre-Original-Method'));
            $isHead = $originalMethod === 'HEAD';
            $condition = $this->preconditionStatus($request, $metadata);
            if ($condition !== null) {
                $response->setStatus($condition);
                if ($condition === 412) {
                    $response->setHeader('Content-Length', '0');
                }
                $response->setBody('');
                return false;
            }

            if ($isHead) {
                $response->setStatus(200);
                $response->setHeader('Content-Length', (string)$metadata->size);
                $response->setBody('');
                return false;
            }

            $range = null;
            try {
                $range = $this->rangeParser->parse($request->getHeader('Range'), $metadata->size);
            } catch (UnsatisfiableRangeException) {
                $response->setStatus(416);
                $response->setHeader('Content-Range', 'bytes */' . $metadata->size);
                $response->setHeader('Content-Length', '0');
                $response->setBody('');
                return false;
            }

            if ($range !== null && !$this->ifRangeMatches($request, $metadata->etag, $metadata->lastModified)) {
                $range = null;
            }

            $start = $range['start'] ?? 0;
            $end = $range['end'] ?? max(0, $metadata->size - 1);
            $length = $metadata->size === 0 ? 0 : ($end - $start + 1);

            if ($range !== null) {
                $response->setStatus(206);
                $response->setHeader('Content-Range', sprintf('bytes %d-%d/%d', $start, $end, $metadata->size));
            } else {
                $response->setStatus(200);
            }
            $response->setHeader('Content-Length', (string)$length);

            if ($length === 0) {
                $response->setBody('');
                return false;
            }

            $session = new RemoteRangeSession($remote, $metadata, $start, $end);
            // Fetch/validate the first range before committing headers. If the
            // remote does not honor Range, the catch path returns 503 rather than
            // invoking a native full-file GET that may stage the entire file.
            $session->prime();
            $body = RangeStreamWrapper::open($session);
            $response->setBody($body);
            return false;
        } catch (\Throwable $exception) {
            if ($this->config->isDiagnosticsEnabled()) {
                $this->logger->warning('FederatedStream: échec du relais après reconnaissance du fichier; réponse refusée pour éviter le GET natif volumineux.', [
                    'app' => 'federatedstream',
                    'stage' => 'initial_range_or_response_setup',
                    'exception_class' => get_class($exception),
                ]);
            }
            // Once an incoming federated storage and eligible file are
            // recognized, never fall back to the native full-body path: that
            // path can stage the complete remote file on the intermediary disk.
            if ($isFederatedCandidate) {
                return $this->serviceUnavailable($response);
            }
            return true;
        }
    }

    private function serviceUnavailable(ResponseInterface $response): bool {
        $message = 'Le relais FederatedStream ne peut pas garantir un transfert par plages pour ce fichier distant. Réessayez plus tard ou contactez l’administrateur.';
        $response->setStatus(503);
        $response->setHeader('Content-Type', 'text/plain; charset=utf-8');
        $response->setHeader('Cache-Control', 'no-store');
        $response->setHeader('Content-Length', (string)strlen($message));
        $response->setBody($message);
        return false;
    }

    private function setRepresentationHeaders(
        ResponseInterface $response,
        string $contentType,
        string $etag,
        ?string $lastModified,
    ): void {
        $response->setHeader('Content-Type', $contentType);
        $response->setHeader('Accept-Ranges', 'bytes');
        $response->setHeader('X-Accel-Buffering', 'no');
        $response->setHeader('ETag', $etag);
        if ($lastModified !== null) {
            $response->setHeader('Last-Modified', $lastModified);
        }
    }

    private function preconditionStatus(RequestInterface $request, \OCA\FederatedStream\Transport\RemoteFileMetadata $metadata): ?int {
        $ifMatch = trim((string)$request->getHeader('If-Match'));
        if ($ifMatch !== '' && !$this->etagListMatches($ifMatch, $metadata->etag, false)) {
            return 412;
        }

        $ifUnmodifiedSince = trim((string)$request->getHeader('If-Unmodified-Since'));
        if ($ifMatch === '' && $ifUnmodifiedSince !== '' && $metadata->lastModified !== null) {
            $date = strtotime($ifUnmodifiedSince);
            if ($date !== false && $metadata->lastModified > $date) {
                return 412;
            }
        }

        $ifNoneMatch = trim((string)$request->getHeader('If-None-Match'));
        if ($ifNoneMatch !== '') {
            if ($this->etagListMatches($ifNoneMatch, $metadata->etag, true)) {
                return 304;
            }
        } else {
            $ifModifiedSince = trim((string)$request->getHeader('If-Modified-Since'));
            if ($ifModifiedSince !== '' && $metadata->lastModified !== null) {
                $date = strtotime($ifModifiedSince);
                if ($date !== false && $metadata->lastModified <= $date) {
                    return 304;
                }
            }
        }
        return null;
    }

    private function ifRangeMatches(RequestInterface $request, string $etag, ?int $lastModified): bool {
        $ifRange = trim((string)$request->getHeader('If-Range'));
        if ($ifRange === '') {
            return true;
        }
        if (str_starts_with(strtoupper($ifRange), 'W/')) {
            return false;
        }
        if (str_starts_with($ifRange, '"')) {
            return hash_equals($etag, $ifRange);
        }
        $date = strtotime($ifRange);
        return $date !== false && $lastModified !== null && $lastModified <= $date;
    }

    private function etagListMatches(string $header, string $etag, bool $weakComparison): bool {
        // Split entity tags without treating a comma inside the quoted opaque
        // tag as a list separator.
        $candidates = [];
        $length = strlen($header);
        $offset = 0;
        while ($offset < $length) {
            while ($offset < $length && ($header[$offset] === ' ' || $header[$offset] === "\t" || $header[$offset] === ',')) {
                $offset++;
            }
            if ($offset >= $length) {
                break;
            }
            if ($header[$offset] === '*') {
                $candidates[] = '*';
                $offset++;
            } else {
                $start = $offset;
                if (strncasecmp(substr($header, $offset, 2), 'W/', 2) === 0) {
                    $offset += 2;
                }
                if ($offset >= $length || $header[$offset] !== '"') {
                    return false;
                }
                $offset++;
                while ($offset < $length && $header[$offset] !== '"') {
                    $byte = ord($header[$offset]);
                    if ($byte < 0x21 || $byte === 0x22 || $byte === 0x7f) {
                        return false;
                    }
                    $offset++;
                }
                if ($offset >= $length) {
                    return false;
                }
                $offset++;
                $candidates[] = substr($header, $start, $offset - $start);
            }
            while ($offset < $length && ($header[$offset] === ' ' || $header[$offset] === "\t")) {
                $offset++;
            }
            if ($offset < $length && $header[$offset] !== ',') {
                return false;
            }
        }

        foreach ($candidates as $candidate) {
            if ($candidate === '*') {
                return true;
            }
            if ($weakComparison) {
                $candidate = preg_replace('/^W\//i', '', $candidate) ?? $candidate;
                $target = preg_replace('/^W\//i', '', $etag) ?? $etag;
                if (hash_equals($target, $candidate)) {
                    return true;
                }
            } elseif (hash_equals($etag, $candidate)) {
                return true;
            }
        }
        return false;
    }
}
