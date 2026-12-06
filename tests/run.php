<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/Policy/FederatedUploadPath.php';
require_once __DIR__ . '/../lib/Policy/ExtensionFilter.php';
require_once __DIR__ . '/../lib/Config/ConfigStore.php';
require_once __DIR__ . '/../lib/Config/ConfigService.php';
require_once __DIR__ . '/../lib/Exception/FederatedUploadException.php';
require_once __DIR__ . '/../lib/Upload/UploadAttempt.php';
require_once __DIR__ . '/upload_transport.php';

use OCA\FederatedStream\Exception\FederatedUploadException;
use OCA\FederatedStream\Config\ConfigService;
use OCA\FederatedStream\Config\ConfigStore;
use OCA\FederatedStream\Policy\ExtensionFilter;
use OCA\FederatedStream\Policy\FederatedUploadPath;
use OCA\FederatedStream\Upload\UploadAttempt;

$cases = [
    [
        'input' => 'e9f8b7d030549c6bf3f93098d08040af.ocTransferId333986504.part',
        'expected' => 'federatedstream-e9f8b7d030549c6bf3f93098d08040af-333986504.fstmp',
    ],
    [
        'input' => 'Shared/5G/47967183bf2925d2a603a9171de3645e.ocTransferId530442174.part',
        'expected' => 'Shared/5G/federatedstream-47967183bf2925d2a603a9171de3645e-530442174.fstmp',
    ],
    [
        'input' => 'Shared/5G/not-a-native-part.part',
        'expected' => null,
    ],
    [
        'input' => 'Shared/5G/47967183bf2925d2a603a9171de3645e.ocTransferId530442174.fstmp',
        'expected' => null,
    ],
];

$assertions = 0;
foreach ($cases as $index => $case) {
    $actual = FederatedUploadPath::remoteStagingPath($case['input']);
    $assertions++;
    if ($actual !== $case['expected']) {
        fwrite(STDERR, sprintf("FAIL case %d: expected %s, got %s\n", $index + 1, var_export($case['expected'], true), var_export($actual, true)));
        exit(1);
    }
}

$filename = 'archive-test.bin';
$nativePartPath = 'Shared/large/' . hash('xxh128', $filename) . '.ocTransferId987654.part';
$requestPath = '/remote.php/dav/files/alice/Shared/large/' . $filename;
$assertions++;
if (!FederatedUploadPath::matchesOriginalFilename($nativePartPath, $requestPath)) {
    fwrite(STDERR, "FAIL: matching original DAV filename was rejected\n");
    exit(1);
}
$assertions++;
if (FederatedUploadPath::matchesOriginalFilename($nativePartPath, $requestPath . '.different')) {
    fwrite(STDERR, "FAIL: mismatched original DAV filename was accepted\n");
    exit(1);
}

$cause = new RuntimeException('simulated remote transport failure');
$uploadException = new FederatedUploadException('direct upload failed', 0, $cause);
$assertions++;
if (!$uploadException instanceof RuntimeException || $uploadException->getPrevious() !== $cause) {
    fwrite(STDERR, "FAIL: upload exception does not preserve its cause\n");
    exit(1);
}

$attempt = new UploadAttempt('test', 'part', 'stage', 100);
$attempt->beginPreflight();
$attempt->fail($cause);
$assertions++;
if ($attempt->getFailurePhase() !== UploadAttempt::PREFLIGHT || $attempt->remoteObjectMayExist()) {
    fwrite(STDERR, "FAIL: preflight failure state is incorrect\n");
    exit(1);
}

// Fresh-install defaults and the extension-list reset behaviour.
$configStore = new class implements ConfigStore {
    /** @var array<string, string> */
    public array $values = [];
    public function get(string $key, string $default): string {
        return $this->values[$key] ?? $default;
    }
    public function set(string $key, string $value): void {
        $this->values[$key] = $value;
    }
};
$configService = new ConfigService($configStore, new ExtensionFilter());
$configService->initializeDefaults();
$defaultSettings = $configService->getSettings();
$assertions++;
if ($defaultSettings['streaming_enabled'] !== true) {
    fwrite(STDERR, "FAIL: federated download optimisation must be enabled by default\n");
    exit(1);
}
$assertions++;
if ($defaultSettings['upload_streaming_enabled'] !== true) {
    fwrite(STDERR, "FAIL: direct upload optimisation must be enabled by default\n");
    exit(1);
}
$assertions++;
if ($defaultSettings['document_filter_enabled'] !== false) {
    fwrite(STDERR, "FAIL: document exclusion must be disabled by default\n");
    exit(1);
}
$configService->restoreDefaultExtensions();
$assertions++;
if ($configService->getSettings()['document_filter_enabled'] !== false) {
    fwrite(STDERR, "FAIL: restoring extension defaults must not enable the document filter\n");
    exit(1);
}

$uploadTests = OCA\FederatedStream\Tests\runUploadTransportTests();
$assertions += $uploadTests['assertions'];

echo sprintf(
    "OK: %d path cases, DAV filename binding, error preservation, upload state and %d transport tests plus configuration defaults (%d assertions total)\n",
    count($cases),
    $uploadTests['tests'],
    $assertions,
);
