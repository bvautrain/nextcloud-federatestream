<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Storage;

use OCA\FederatedStream\Config\ConfigService;
use OCA\FederatedStream\Exception\FederatedUploadException;
use OCA\FederatedStream\Policy\ExtensionFilter;
use OCA\FederatedStream\Policy\FederatedUploadPath;
use OCA\FederatedStream\Stream\RangeStreamWrapper;
use OCA\FederatedStream\Stream\RemoteRangeSession;
use OCA\FederatedStream\Transport\Nextcloud35FederatedStorageAdapter;
use OCA\FederatedStream\Transport\Nextcloud35FederatedWriteTransport;
use OCA\FederatedStream\Transport\RemoteRangeClient;
use OCA\FederatedStream\Upload\UploadAttempt;
use OCP\Files\Storage\IStorage;
use OCP\Files\Storage\IWriteStreamStorage;
use OCP\Files\GenericFileException;
use OCP\Files\StorageNotAvailableException;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IRequest;
use OCP\Files\IMimeTypeDetector;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Wraps only incoming federated storage mounts. It provides bounded reads for
 * Nextcloud's ZIP folder streamer and atomic .part -> MOVE writes for direct uploads.
 * The wrapper does not change folder traversal, DAV permissions or mount ACLs.
 */
final class FederatedStorageStreamWrapper extends \OC\Files\Storage\Wrapper\Wrapper implements IWriteStreamStorage {
    /** @var array<string,true> Direct uploads refused before reading the body because wrapper order is unsafe. */
    private array $pendingNoRemoteStage = [];

    private bool $availabilityInsideWrapper;

    /** @var array<string,UploadAttempt> Current request-local DAV upload transactions keyed by native part path. */
    private array $uploadAttempts = [];

    public function __construct(
        array $parameters,
        private ConfigService $config,
        private ExtensionFilter $extensionFilter,
        private Nextcloud35FederatedStorageAdapter $adapter,
        private Nextcloud35FederatedWriteTransport $writeTransport,
        private IClientService $httpClientService,
        private IConfig $systemConfig,
        private IRequest $request,
        private IMimeTypeDetector $mimeTypeDetector,
        private LoggerInterface $logger,
    ) {
        parent::__construct($parameters);
        $this->availabilityInsideWrapper = $this->hasAvailabilityInsideWrapper();
    }

    /**
     * Existing mounts can be wrapped immediately by StorageFactory before its
     * priority sort is applied. Detect that case so a direct PUT is not started
     * when Availability is already inside this wrapper and could cache a later
     * staging DELETE/MOVE failure before FederatedStream can classify it.
     */
    private function hasAvailabilityInsideWrapper(): bool {
        $storage = $this->getWrapperStorage();
        while ($storage instanceof \OC\Files\Storage\Wrapper\Wrapper) {
            if ($storage instanceof \OC\Files\Storage\Wrapper\Availability) {
                return true;
            }
            $storage = $storage->getWrapperStorage();
        }
        return false;
    }

    public function fopen(string $path, string $mode) {
        $settings = $this->config->getSettings();
        if (!in_array($mode, ['r', 'rb'], true)
            || !$settings['streaming_enabled']
            || !$this->isStreamCandidate($path, $settings)) {
            return parent::fopen($path, $mode);
        }

        $storage = $this->getWrapperStorage();
        $context = $this->adapter->describe($storage, $path);
        if ($context === null) {
            $this->logReadFailure('folder_read_adapter', $this->adapter->getLastFailureCode());
            throw new StorageNotAvailableException('Le flux du fichier fédéré ne peut pas être résolu.');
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
            $this->logReadFailure('folder_read_head', $remote->getLastHeadFailureCode());
            throw new StorageNotAvailableException('Les métadonnées du fichier fédéré ne permettent pas un flux borné.');
        }

        try {
            $session = new RemoteRangeSession($remote, $metadata, 0, $metadata->size - 1);
            $session->prime();
            return RangeStreamWrapper::open($session);
        } catch (Throwable $exception) {
            $this->logger->warning('FederatedStream: impossible d’ouvrir un flux par plages pour un fichier de dossier.', [
                'app' => 'federatedstream',
                'stage' => 'folder_read_initial_range',
                'exception_class' => get_class($exception),
            ]);
            throw new StorageNotAvailableException('Le flux du fichier fédéré ne peut pas être ouvert sans spool disque.');
        }
    }

    /**
     * Nextcloud calls this from File::put() after performing its DAV permission,
     * lock and hook checks. Eligible bodies are relayed once to A; the native
     * Nextcloud part-file -> MOVE -> finalize sequence remains responsible for
     * publishing the destination on A.
     *
     * @param resource $stream
     */
    public function writeStream(string $path, $stream, ?int $size = null): int {
        $settings = $this->config->getSettings();
        $isNativePartFile = FederatedUploadPath::isPartFile($path);

        try {
            $requestPath = $this->request->getPathInfo();
        } catch (Throwable) {
            $requestPath = false;
        }

        $requestFilename = is_string($requestPath)
            ? basename(str_replace('\\', '/', $requestPath))
            : null;
        $originalFilename = is_string($requestPath)
            && FederatedUploadPath::matchesOriginalFilename($path, $requestPath)
                ? $requestFilename
                : null;

        $uploadMimeType = 'application/octet-stream';
        if ($requestFilename !== null && $requestFilename !== '' && $requestFilename !== '.' && $requestFilename !== '..') {
            try {
                $detectedMimeType = $this->mimeTypeDetector->detectPath($requestFilename);
                if (is_string($detectedMimeType) && $detectedMimeType !== '') {
                    $uploadMimeType = $detectedMimeType;
                }
            } catch (Throwable) {
                // Extension policy remains authoritative if MIME detection fails.
            }
        }

        $requestIsSimpleDavPut = $this->isSimpleDavFilePut($requestPath);
        $requestIsStreamCandidate = $requestFilename !== null
            && $requestFilename !== ''
            && $requestFilename !== '.'
            && $requestFilename !== '..'
            && $this->isStreamCandidate($requestFilename, $settings, $uploadMimeType);

        $remoteStagingPath = $settings['upload_streaming_enabled']
            && $this->systemConfig->getSystemValueBool('part_file_in_storage', true)
                ? FederatedUploadPath::remoteStagingPath($path)
                : null;
        $storageWritePath = $remoteStagingPath ?? $path;

        $directStreaming = $settings['upload_streaming_enabled']
            && $isNativePartFile
            && $remoteStagingPath !== null
            && $originalFilename !== null
            && $requestIsStreamCandidate;

        // Fail closed for a regular DAV PUT of an eligible file when Nextcloud
        // did not give us the native in-storage part file, or when the part
        // filename cannot be tied to the requested filename. Otherwise a
        // seemingly successful fallback would invoke DAV::writeStream(), which
        // can materialise a complete temporary copy on B. Chunk-v2 requests use
        // /dav/uploads/ and are deliberately outside this direct-PUT path.
        if ($settings['upload_streaming_enabled']
            && $requestIsSimpleDavPut
            && $requestIsStreamCandidate
            && !$directStreaming) {
            $this->pendingNoRemoteStage[$path] = true;
            $this->logger->warning('FederatedStream: PUT DAV éligible refusé car le part file natif ne peut pas être relayé sans spool local.', [
                'app' => 'federatedstream',
                'stage' => 'upload_partfile_unavailable',
                'native_part_file' => $isNativePartFile,
                'part_file_in_storage' => $this->systemConfig->getSystemValueBool('part_file_in_storage', true),
                'filename_binding_valid' => $originalFilename !== null,
            ]);
            throw new FederatedUploadException(
                'Le PUT direct est refusé : Nextcloud n’a pas fourni un part file DAV compatible avec le relais sans spool local.',
            );
        }

        if (!$directStreaming) {
            // Deliberately keep excluded document types on Nextcloud's native
            // federated DAV write-back path (Euro-Office owns their processing).
            // Non-eligible files do not inherit the direct-streaming guarantee.
            return parent::writeStream($storageWritePath, $stream, $size);
        }

        $uploadId = bin2hex(random_bytes(8));
        if ($this->availabilityInsideWrapper) {
            // StorageFactory applies wrappers immediately to mounts which were
            // already built; priority sorting cannot repair that chain. Fail
            // before consuming the body rather than risk caching a failed MOVE
            // as an unavailable storage or silently spooling the whole file.
            $this->pendingNoRemoteStage[$path] = true;
            $this->logger->warning('FederatedStream: PUT direct refusé avant lecture du corps car Availability est déjà à l’intérieur du wrapper.', [
                'app' => 'federatedstream',
                'stage' => 'upload_wrapper_order',
                'upload_id' => $uploadId,
            ]);
            throw new FederatedUploadException(
                'Le PUT direct est désactivé pour ce montage : ordre des wrappers incompatible avec Availability.',
            );
        }

        $attempt = new UploadAttempt($uploadId, $path, $storageWritePath, $size);
        $this->uploadAttempts[$path] = $attempt;
        $this->logger->debug('FederatedStream: transaction d’upload fédéré démarrée.', [
            'app' => 'federatedstream',
            'stage' => 'upload_start',
            'upload_id' => $uploadId,
            'announced_bytes' => $size,
        ]);

        $written = null;
        $primaryException = null;
        try {
            $written = $this->writeTransport->writeStream(
                $this->getWrapperStorage(),
                $storageWritePath,
                $stream,
                $size,
                $uploadMimeType,
                [
                    'connect_timeout' => $settings['connect_timeout'],
                    'read_timeout' => $settings['read_timeout'],
                    'idle_timeout' => $settings['upload_idle_timeout'],
                ],
                $attempt,
            );
        } catch (Throwable $exception) {
            $primaryException = $exception;
        }

        // The wrapper owns the input stream. RemotePutClient never closes it;
        // this guarantees that Sabre/antivirus close callbacks run exactly once
        // and that a close-time content rejection is not hidden by transport.
        if (is_resource($stream)) {
            try {
                fclose($stream);
            } catch (Throwable $closeException) {
                $this->logger->warning('FederatedStream: exception à la fermeture du flux source après le PUT.', [
                    'app' => 'federatedstream',
                    'stage' => 'upload_stream_close',
                    'upload_id' => $uploadId,
                    'exception_class' => $closeException::class,
                ]);
                if ($closeException instanceof GenericFileException || $primaryException === null) {
                    $primaryException = $closeException;
                }
            }
        }

        if ($primaryException !== null) {
            $attempt->fail($primaryException, $primaryException instanceof GenericFileException);
            $this->logger->warning('FederatedStream: transaction d’upload fédéré échouée.', [
                'app' => 'federatedstream',
                'stage' => 'upload_failed',
                'upload_id' => $uploadId,
                'failed_phase' => $attempt->getFailurePhase(),
                'remote_object_may_exist' => $attempt->remoteObjectMayExist(),
                'exception_class' => $primaryException::class,
            ]);

            if ($primaryException instanceof GenericFileException) {
                throw $primaryException;
            }
            throw new FederatedUploadException(
                'Le transfert direct vers le stockage fédéré a échoué.',
                0,
                $primaryException,
            );
        }

        $this->logger->debug('FederatedStream: staging distant confirmé ; Nextcloud peut effectuer le MOVE natif.', [
            'app' => 'federatedstream',
            'stage' => 'upload_staged',
            'upload_id' => $uploadId,
            'reported_bytes' => $written,
        ]);

        return $written;
    }

    /**
     * Map the native source part path to the remote-safe staging object and let
     * the underlying federated DAV storage perform the actual MOVE on A.
     */
    public function rename(string $source, string $target): bool {
        $remoteSource = $this->remoteStagingPathForNativePart($source);
        $attempt = $this->uploadAttempts[$source] ?? null;
        if ($attempt !== null) {
            $attempt->beginPublish();
            $this->logger->debug('FederatedStream: publication DAV du staging démarrée.', [
                'app' => 'federatedstream',
                'stage' => 'publish_move_start',
                'upload_id' => $attempt->id,
            ]);
        }

        try {
            $result = parent::rename($remoteSource ?? $source, $target);
            if ($attempt !== null && $result) {
                $attempt->completePublish();
                $this->logger->debug('FederatedStream: publication DAV du fichier terminée.', [
                    'app' => 'federatedstream',
                    'stage' => 'publish_move_complete',
                    'upload_id' => $attempt->id,
                ]);
                unset($this->uploadAttempts[$source]);
            } elseif ($attempt !== null) {
                $failure = new \RuntimeException('Le MOVE DAV distant du staging a retourné false.');
                $attempt->fail($failure);
                $this->logger->warning('FederatedStream: le MOVE DAV distant du staging a échoué.', [
                    'app' => 'federatedstream',
                    'stage' => 'publish_move_failed',
                    'upload_id' => $attempt->id,
                ]);
            }
            return $result;
        } catch (Throwable $exception) {
            if ($attempt !== null) {
                $attempt->fail($exception);
                $this->logger->warning('FederatedStream: exception pendant le MOVE DAV de publication.', [
                    'app' => 'federatedstream',
                    'stage' => 'publish_move_failed',
                    'upload_id' => $attempt->id,
                    'exception_class' => $exception::class,
                ]);
                // FederatedStream is meant to sit inside Nextcloud's
                // Availability wrapper (priority 51 vs 50). Convert a write-
                // only failure before Availability can mark the mount offline.
                if ($exception instanceof StorageNotAvailableException) {
                    throw new FederatedUploadException(
                        'La publication DAV distante du staging a échoué.',
                        0,
                        $exception,
                    );
                }
            }
            throw $exception;
        }
    }

    /**
     * Nextcloud invokes unlink() on the native .part path after a failed PUT or
     * MOVE. Delete the matching remote staging object only when a PUT body may
     * actually have reached A. A preflight failure has no remote object to delete.
     */
    public function unlink(string $path): bool {
        if (isset($this->pendingNoRemoteStage[$path])) {
            unset($this->pendingNoRemoteStage[$path]);
            return false;
        }

        $attempt = $this->uploadAttempts[$path] ?? null;
        if ($attempt !== null && !$attempt->remoteObjectMayExist()) {
            unset($this->uploadAttempts[$path]);
            $this->logger->debug('FederatedStream: aucun DELETE distant requis après échec avant le début du PUT.', [
                'app' => 'federatedstream',
                'stage' => 'upload_cleanup_skipped',
                'upload_id' => $attempt->id,
                'failed_phase' => $attempt->getFailurePhase() ?? $attempt->getPhase(),
            ]);
            return false;
        }

        $remotePath = $this->remoteStagingPathForNativePart($path);
        try {
            $result = parent::unlink($remotePath ?? $path);
            if ($attempt !== null) {
                if ($result) {
                    $this->logger->debug('FederatedStream: nettoyage distant du staging terminé.', [
                        'app' => 'federatedstream',
                        'stage' => 'upload_cleanup_complete',
                        'upload_id' => $attempt->id,
                    ]);
                } else {
                    $this->logger->warning('FederatedStream: le stockage DAV distant n’a pas confirmé le nettoyage du staging.', [
                        'app' => 'federatedstream',
                        'stage' => 'upload_cleanup_not_confirmed',
                        'upload_id' => $attempt->id,
                    ]);
                }
                unset($this->uploadAttempts[$path]);
            }
            return $result;
        } catch (Throwable $cleanupException) {
            if ($attempt === null) {
                throw $cleanupException;
            }

            $this->logger->warning('FederatedStream: le nettoyage distant du staging a échoué ; l’erreur principale sera préservée.', [
                'app' => 'federatedstream',
                'stage' => 'upload_cleanup_failed',
                'upload_id' => $attempt->id,
                'primary_exception_class' => $attempt->getFailureClass() ?? 'unknown',
                'cleanup_exception_class' => $cleanupException::class,
            ]);

            // Do not let a secondary DELETE error replace the original upload
            // or antivirus error. An orphan .fstmp may need administrative GC.
            unset($this->uploadAttempts[$path]);
            return false;
        }
    }

    /**
     * Use Nextcloud's normal part-file -> MOVE -> finalise sequence for
     * federated writes. A failed PUT then happens before DAV upgrades the
     * final target lock to exclusive; Directory::createFile() can release its
     * shared lock normally. If upload streaming is disabled, preserve the
     * external storage's native needsPartFile() behavior.
     */
    public function needsPartFile(): bool {
        $settings = $this->config->getSettings();
        // Nextcloud's part_file_in_storage=false mode writes the temporary file
        // into the user's root storage (normally local B), not this federated
        // mount. Never enable staging in that mode, as it would spool the whole
        // upload onto B instead of A.
        if ($settings['upload_streaming_enabled']
            && $this->systemConfig->getSystemValueBool('part_file_in_storage', true)) {
            return true;
        }
        return parent::needsPartFile();
    }

    /**
     * Correct Nextcloud 35's part-file permission probe. Core asks whether the
     * not-yet-existing hashed .ocTransferId*.part file is creatable. DAV's
     * isCreatable() checks permissions on that file itself, so it returns false
     * and core falls back to writing directly to an existing final file while
     * holding its exclusive lock for the entire upload. Check CREATE on the
     * parent directory instead; the actual PUT and final MOVE still go through
     * Nextcloud's normal DAV storage and ACL checks.
     */
    public function isCreatable(string $path): bool {
        $settings = $this->config->getSettings();
        if ($settings['upload_streaming_enabled']
            && $this->systemConfig->getSystemValueBool('part_file_in_storage', true)
            && FederatedUploadPath::isPartFile($path)) {
            $parentPath = dirname($path);
            if ($parentPath === '.' || $parentPath === DIRECTORY_SEPARATOR) {
                $parentPath = '';
            }
            return parent::isCreatable($parentPath);
        }
        return parent::isCreatable($path);
    }

    /**
     * Translate Nextcloud's native hashed part filename into the safe remote
     * staging name used by FederatedStream. This also covers excluded document
     * extensions, which intentionally use the native DAV write-back path but
     * still need the same remote-safe source name for the final MOVE/cleanup.
     */
    private function remoteStagingPathForNativePart(string $path): ?string {
        return FederatedUploadPath::remoteStagingPath($path);
    }

    private function isSimpleDavFilePut(string|false $requestPath): bool {
        if (!is_string($requestPath) || !str_contains($requestPath, '/dav/files/')) {
            return false;
        }
        try {
            return strtoupper($this->request->getMethod()) === 'PUT';
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<string,mixed> $settings */
    private function isStreamCandidate(string $filename, array $settings, ?string $mimeType = null): bool {
        if (!is_string($mimeType) || $mimeType === '') {
            $mimeType = 'application/octet-stream';
        }

        return $this->extensionFilter->isStreamCandidate(
            $filename,
            $mimeType,
            $settings['document_filter_enabled'],
            $settings['excluded_extensions'],
        );
    }

    private function logReadFailure(string $stage, string $reason): void {
        if (!$this->config->isDiagnosticsEnabled()) {
            return;
        }
        $this->logger->warning('FederatedStream: lecture fédérée par plages indisponible.', [
            'app' => 'federatedstream',
            'stage' => $stage,
            'reason_code' => $reason,
        ]);
    }
}
