<?php

declare(strict_types=1);

namespace Psr\Log {
    interface LoggerInterface {
        public function debug(string|\Stringable $message, array $context = []): void;
        public function warning(string|\Stringable $message, array $context = []): void;
    }
}

namespace OCP\Http\Client {
    interface IClient {
        public function put(string $url, array $options): object;
        public function request(string $method, string $url, array $options): object;
    }

    interface IClientService {
        public function newClient(): IClient;
    }
}

namespace OCA\FederatedStream\Tests {
    use OCA\FederatedStream\Transport\RemoteDavException;
    use OCA\FederatedStream\Transport\RemoteFileContext;
    use OCA\FederatedStream\Transport\RemotePutClient;
    use OCA\FederatedStream\Upload\UploadAttempt;
    use OCP\Http\Client\IClient;
    use OCP\Http\Client\IClientService;
    use Psr\Log\LoggerInterface;
    use RuntimeException;

    require_once __DIR__ . '/../lib/Upload/UploadAttempt.php';
    require_once __DIR__ . '/../lib/Transport/RemoteDavException.php';
    require_once __DIR__ . '/../lib/Transport/RemoteFileContext.php';
    require_once __DIR__ . '/../lib/Transport/RemotePutClient.php';

    final class FakeBody {
        public bool $closed = false;
        public function close(): void { $this->closed = true; }
    }

    final class FakeResponse {
        public FakeBody $body;
        public function __construct(private int $status) { $this->body = new FakeBody(); }
        public function getStatusCode(): int { return $this->status; }
        public function getBody(): FakeBody { return $this->body; }
    }

    final class FakeLogger implements LoggerInterface {
        /** @var list<array{level:string,message:string,context:array}> */
        public array $records = [];
        public function debug(string|\Stringable $message, array $context = []): void {
            $this->records[] = ['level' => 'debug', 'message' => (string)$message, 'context' => $context];
        }
        public function warning(string|\Stringable $message, array $context = []): void {
            $this->records[] = ['level' => 'warning', 'message' => (string)$message, 'context' => $context];
        }
    }

    final class FakeClient implements IClient {
        public int $putCalls = 0;
        public int $preflightCalls = 0;
        public int $uploadedBytes = 0;
        public array $lastPutOptions = [];
        public array $lastPreflightOptions = [];
        public function __construct(
            public int $preflightStatus = 207,
            public int $putStatus = 201,
            public ?int $consumeLimit = null,
            public bool $emitProgress = true,
        ) {}

        public function request(string $method, string $url, array $options): object {
            if ($method !== 'PROPFIND') {
                throw new RuntimeException('Unexpected non-PROPFIND request');
            }
            $this->preflightCalls++;
            $this->lastPreflightOptions = $options;
            if (($options['headers']['Depth'] ?? null) !== '0') {
                throw new RuntimeException('PROPFIND must use Depth: 0');
            }
            return new FakeResponse($this->preflightStatus);
        }

        public function put(string $url, array $options): object {
            $this->putCalls++;
            $this->lastPutOptions = $options;
            if (!is_resource($options['body'] ?? null)) {
                throw new RuntimeException('PUT body must remain a stream resource');
            }
            while (!feof($options['body'])) {
                $chunk = fread($options['body'], 8192);
                if ($chunk === false) {
                    throw new RuntimeException('Failed to read body stream');
                }
                $remaining = $this->consumeLimit === null ? null : $this->consumeLimit - $this->uploadedBytes;
                if ($remaining !== null && $remaining >= 0 && strlen($chunk) > $remaining) {
                    $chunk = substr($chunk, 0, $remaining);
                }
                $this->uploadedBytes += strlen($chunk);
                if ($this->consumeLimit !== null && $this->uploadedBytes >= $this->consumeLimit) {
                    break;
                }
                if ($chunk === '' && !feof($options['body'])) {
                    break;
                }
            }
            if ($this->emitProgress && isset($options['progress']) && is_callable($options['progress'])) {
                $total = (float)($options['headers']['Content-Length'] ?? 0);
                ($options['progress'])(0.0, 0.0, $total, (float)$this->uploadedBytes);
            }
            return new FakeResponse($this->putStatus);
        }
    }

    final class FakeClientService implements IClientService {
        public function __construct(public FakeClient $client) {}
        public function newClient(): IClient { return $this->client; }
    }

    /** @return array{tests:int,assertions:int} */
    function runUploadTransportTests(): array {
        $assertions = 0;
        $tests = 0;
        $assert = static function (bool $condition, string $message) use (&$assertions): void {
            $assertions++;
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };

        // State transitions retain whether a remote object may exist after a
        // body-started failure, so cleanup is attempted only when needed.
        $attempt = new UploadAttempt('unit-test-1', 'folder/part.ocTransferId1.part', 'folder/stage.fstmp', 11);
        $assert($attempt->getPhase() === UploadAttempt::CREATED, 'initial attempt state');
        $assert(!$attempt->remoteObjectMayExist(), 'no remote object before PUT');
        $attempt->beginPreflight();
        $attempt->completePreflight();
        $attempt->beginPut();
        $assert($attempt->remoteObjectMayExist(), 'remote object is possible after PUT starts');
        $attempt->completePut();
        $attempt->beginPublish();
        $attempt->completePublish();
        $assert($attempt->getPhase() === UploadAttempt::PUBLISHED, 'published state');
        $assert(!$attempt->remoteObjectMayExist(), 'remote staging no longer exists after MOVE');
        $tests++;

        // Preflight failure must not launch PUT and must not require remote
        // staging cleanup.
        $preflightClient = new FakeClient(403, 201);
        $logger = new FakeLogger();
        $preflightAttempt = new UploadAttempt('unit-test-2', 'file.part', 'stage.fstmp', 3);
        $preflightTransport = new RemotePutClient(
            new FakeClientService($preflightClient),
            new RemoteFileContext(new \stdClass(), 'https://remote.example/dav/files/share/folder/stage.fstmp', false, ['token', 'secret'], true),
            5,
            60,
            30,
            $logger,
        );
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'abc');
        rewind($stream);
        $preflightFailed = false;
        try {
            $preflightTransport->upload($stream, 3, 'application/octet-stream', $preflightAttempt);
        } catch (RemoteDavException $exception) {
            $preflightFailed = $exception->httpStatus === 403;
        }
        $assert($preflightFailed, '403 preflight must fail');
        $assert($preflightClient->preflightCalls === 1, 'one preflight request');
        $assert($preflightClient->putCalls === 0, 'no PUT after failed preflight');
        $assert(!$preflightAttempt->remoteObjectMayExist(), 'no remote cleanup after preflight failure');
        fclose($stream);
        $tests++;

        // Successful upload must be a single streaming PUT, retain Content-Length,
        // disable redirects/replay (owned by requestOptions), and accept only a
        // final DAV 2xx response.
        $client = new FakeClient(207, 201);
        $logger = new FakeLogger();
        $successAttempt = new UploadAttempt('unit-test-3', 'file.part', 'stage.fstmp', 11);
        $transport = new RemotePutClient(
            new FakeClientService($client),
            new RemoteFileContext(new \stdClass(), 'https://remote.example/dav/files/share/folder/stage.fstmp', false, ['token', 'secret'], true),
            5,
            60,
            30,
            $logger,
        );
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'hello world');
        rewind($stream);
        $written = $transport->upload($stream, 11, 'application/octet-stream', $successAttempt);
        $assert($written === 11, 'measured cURL byte count');
        $assert($client->uploadedBytes === 11, 'exact body bytes consumed');
        $assert($client->preflightCalls === 1 && $client->putCalls === 1, 'exactly one preflight and one PUT');
        $assert(($client->lastPreflightOptions['http_errors'] ?? null) === true, 'preflight uses native-auth-compatible HTTP errors');
        $assert(($client->lastPutOptions['headers']['Content-Length'] ?? '') === '11', 'explicit Content-Length');
        $assert(($client->lastPutOptions['expect'] ?? null) === false, 'Expect: 100-continue disabled');
        $assert(($client->lastPutOptions['timeout'] ?? null) === 0, 'long PUT has no fixed total-duration timeout');
        $assert(($client->lastPutOptions['allow_redirects'] ?? null) === false, 'remote redirects disabled');
        $assert($successAttempt->getPhase() === UploadAttempt::STAGED, 'successful PUT marks attempt staged');
        fclose($stream);
        $tests++;

        // A failed final PUT is never retried. Once body sending began, cleanup
        // is required because the remote staging object may be partial/ambiguous.
        $failedClient = new FakeClient(207, 423);
        $failedAttempt = new UploadAttempt('unit-test-4', 'file.part', 'stage.fstmp', 4);
        $failedTransport = new RemotePutClient(
            new FakeClientService($failedClient),
            new RemoteFileContext(new \stdClass(), 'https://remote.example/dav/files/share/folder/stage.fstmp', false, ['token', 'secret'], true),
            5,
            60,
            30,
            new FakeLogger(),
        );
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'data');
        rewind($stream);
        $failed = false;
        try {
            $failedTransport->upload($stream, 4, 'application/octet-stream', $failedAttempt);
        } catch (RemoteDavException $exception) {
            $failed = $exception->httpStatus === 423;
        }
        $assert($failed, 'remote 423 is surfaced');
        $assert($failedClient->putCalls === 1, 'remote PUT is never replayed');
        $assert($failedAttempt->remoteObjectMayExist(), 'ambiguous failed PUT remains cleanup eligible');
        fclose($stream);
        $tests++;

        // A remote 2xx is insufficient if cURL reports that the request body
        // stopped before the announced Content-Length. Never let the core DAV
        // layer publish a short staged object.
        $shortClient = new FakeClient(207, 201, 2);
        $shortAttempt = new UploadAttempt('unit-test-5', 'file.part', 'stage.fstmp', 4);
        $shortTransport = new RemotePutClient(
            new FakeClientService($shortClient),
            new RemoteFileContext(new \stdClass(), 'https://remote.example/dav/files/share/folder/stage.fstmp', false, ['token', 'secret'], true),
            5,
            60,
            30,
            new FakeLogger(),
        );
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'data');
        rewind($stream);
        $shortFailed = false;
        try {
            $shortTransport->upload($stream, 4, 'application/octet-stream', $shortAttempt);
        } catch (RuntimeException $exception) {
            $shortFailed = str_contains($exception->getMessage(), 'tous les octets');
        }
        $assert($shortFailed, 'short body cannot be treated as successful even after 2xx');
        $assert($shortAttempt->remoteObjectMayExist(), 'short body remains cleanup eligible');
        fclose($stream);
        $tests++;


        // A 100 Continue is an interim HTTP response, not a final DAV success.
        $continueClient = new FakeClient(207, 100);
        $continueAttempt = new UploadAttempt('unit-test-6', 'file.part', 'stage.fstmp', 4);
        $continueTransport = new RemotePutClient(
            new FakeClientService($continueClient),
            new RemoteFileContext(new \stdClass(), 'https://remote.example/dav/files/share/folder/stage.fstmp', false, ['token', 'secret'], true),
            5,
            60,
            30,
            new FakeLogger(),
        );
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'data');
        rewind($stream);
        $continueFailed = false;
        try {
            $continueTransport->upload($stream, 4, 'application/octet-stream', $continueAttempt);
        } catch (RemoteDavException $exception) {
            $continueFailed = $exception->httpStatus === 100;
        }
        $assert($continueFailed, '100 Continue must never be accepted as a final DAV success');
        $assert($continueClient->putCalls === 1, '100 Continue does not trigger a retry');
        fclose($stream);
        $tests++;

        // If the HTTP handler does not expose progress telemetry, a final DAV
        // success is still accepted but the app does not claim an independent
        // measured byte count. The warning makes that limitation observable.
        $noProgressClient = new FakeClient(207, 201, null, false);
        $noProgressLogger = new FakeLogger();
        $noProgressAttempt = new UploadAttempt('unit-test-7', 'file.part', 'stage.fstmp', 4);
        $noProgressTransport = new RemotePutClient(
            new FakeClientService($noProgressClient),
            new RemoteFileContext(new \stdClass(), 'https://remote.example/dav/files/share/folder/stage.fstmp', false, ['token', 'secret'], true),
            5,
            60,
            30,
            $noProgressLogger,
        );
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'data');
        rewind($stream);
        $noProgressWritten = $noProgressTransport->upload($stream, 4, 'application/octet-stream', $noProgressAttempt);
        $assert($noProgressWritten === 4, 'final DAV 2xx uses declared length when progress callback is unavailable');
        $assert($noProgressAttempt->getPhase() === UploadAttempt::STAGED, 'no-progress final response stages the upload');
        $assert(count(array_filter($noProgressLogger->records, static fn (array $record): bool => ($record['context']['stage'] ?? '') === 'remote_put_progress_unavailable')) === 1, 'missing progress telemetry is logged');
        fclose($stream);
        $tests++;

        // A caller-provided size mismatch is rejected before the preflight or
        // any network request, preserving the one-shot input stream untouched.
        $mismatchClient = new FakeClient(207, 201);
        $mismatchAttempt = new UploadAttempt('unit-test-8', 'file.part', 'stage.fstmp', 5);
        $mismatchTransport = new RemotePutClient(
            new FakeClientService($mismatchClient),
            new RemoteFileContext(new \stdClass(), 'https://remote.example/dav/files/share/folder/stage.fstmp', false, ['token', 'secret'], true),
            5,
            60,
            30,
            new FakeLogger(),
        );
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'data');
        rewind($stream);
        $mismatchFailed = false;
        try {
            $mismatchTransport->upload($stream, 4, 'application/octet-stream', $mismatchAttempt);
        } catch (RuntimeException $exception) {
            $mismatchFailed = str_contains($exception->getMessage(), 'taille du flux');
        }
        $assert($mismatchFailed, 'announced-size mismatch is rejected');
        $assert($mismatchClient->preflightCalls === 0 && $mismatchClient->putCalls === 0, 'size mismatch sends no request');
        fclose($stream);
        $tests++;

        return ['tests' => $tests, 'assertions' => $assertions];
    }
}
