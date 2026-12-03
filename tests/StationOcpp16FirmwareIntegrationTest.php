<?php

declare(strict_types=1);

use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;

it('handles signed OCPP 1.6 firmware updates and invalid signatures', function (bool $validSignature): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-ocpp16-firmware-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $packagePath = $directory . '/firmware.bin';
    $package = 'OCPP 1.6 signed simulator firmware package';
    file_put_contents($packagePath, $package);
    $identityPath = __DIR__ . '/fixtures/csms-test-identity.pem';
    $rootPath = __DIR__ . '/fixtures/csms-test-root.pem';
    $identityPem = file_get_contents($identityPath);
    $rootPem = file_get_contents($rootPath);
    $identity = is_string($identityPem) ? openssl_x509_read($identityPem) : false;
    $signerKey = is_string($identityPem) ? openssl_pkey_get_private($identityPem) : false;
    expect($identity)->not->toBeFalse()
        ->and($signerKey)->not->toBeFalse()
        ->and(is_string($rootPem))->toBeTrue();
    openssl_x509_export($identity, $signingCertificate);
    $signature = signFirmwareRsaPss($package, $signerKey);
    if (!$validSignature) {
        $signature = signFirmwareRsaPss('a different OCPP 1.6 firmware image', $signerKey);
    }

    $firmwarePort = findOpenPort();
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $firmwareServer = null;
    $mockCsms = null;
    $worker = null;
    $app = null;

    try {
        $firmwareServer = startProcess([
            PHP_BINARY,
            __DIR__ . '/fixtures/firmware-server.php',
            (string) $firmwarePort,
            $identityPath,
            $packagePath,
        ], ['PATH' => (string) getenv('PATH')]);
        $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
            'MOCK_CSMS_SEND_OCPP16_SIGNED_FIRMWARE_UPDATE' => '1',
            'MOCK_CSMS_OCPP16_SIGNED_FIRMWARE_SENT_PATH' => $directory . '/signed-firmware-sent',
            'MOCK_CSMS_OCPP16_SIGNED_FIRMWARE_JSON' => json_encode([
                'requestId' => 801,
                'firmware' => [
                    'location' => "https://127.0.0.1:{$firmwarePort}/firmware.bin",
                    'retrieveDateTime' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 7_200),
                    'installDateTime' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 7_200),
                    'signingCertificate' => $signingCertificate,
                    'signature' => base64_encode($signature),
                ],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ]);
        waitForProcessOutput($firmwareServer, 'Firmware test server listening', 3_000);
        waitUntilAvailable($mockCsmsPort);

        $database = Database::connect($databasePath);
        (new ChargerRepository($database))->all();
        $chargerId = (int) $database->query('SELECT id FROM charger ORDER BY id LIMIT 1')->fetchColumn();
        (new WorkspaceSettingsRepository($database))->saveTlsSettings('127.0.0.1', $rootPem);
        unset($database);

        $worker = startProcess([PHP_BINARY, __DIR__ . '/../bin/station-worker.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
            'FIRMWARE_SIGNING_ROOTS_PATH' => $rootPath,
        ]);
        waitUntilDatabaseReady($databasePath);
        $app = startProcess([PHP_BINARY, '-S', "127.0.0.1:{$appPort}", '-t', __DIR__ . '/../public', __DIR__ . '/../public/router.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        waitUntilAvailable($appPort);

        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargerId = (int) ($state['chargers'][0]['id'] ?? $chargerId);
        $chargerPayload = [
            'charger_id' => $chargerId,
            'protocol_version' => 'ocpp1.6',
            'uses_default_csms' => false,
            'station_identity' => 'Ocpp16FirmwareStation',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'OCPP 1.6 Firmware Test Model',
            'serial_number' => 'OCPP16-FW-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 firmware charger should save.');
        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 firmware charger should boot.');

        $responseOutput = waitForProcessOutput($mockCsms, 'SignedUpdateFirmware station response:', 8_000);
        expect($responseOutput)->toContain('SignedUpdateFirmware station response: [3,')
            ->toContain('"status":"Accepted"');
        $database = new PDO('sqlite:' . $databasePath);
        $deadline = microtime(true) + 15;
        do {
            $firmwareState = $database->query('SELECT state, firmware_version, last_error FROM firmware_state WHERE charger_id = ' . $chargerId)->fetch(PDO::FETCH_ASSOC);
            if (in_array($firmwareState['state'] ?? null, ['Installed', 'DownloadFailed', 'InvalidSignature', 'InstallationFailed', 'InstallVerificationFailed'], true)) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        $messages = $database->query(
            'SELECT direction, action, message FROM exchange_log WHERE charger_id = ' . $chargerId . ' ORDER BY id',
        )->fetchAll(PDO::FETCH_ASSOC);
        $calls = array_map(
            static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter($messages, static fn (array $entry): bool => $entry['direction'] === 'outgoing')),
        );
        $firmwareStatuses = array_values(array_map(
            static fn (array $call): mixed => $call[3]['status'] ?? null,
            array_filter($calls, static fn (array $call): bool => ($call[2] ?? null) === 'SignedFirmwareStatusNotification'),
        ));
        $securityEvents = array_values(array_map(
            static fn (array $call): mixed => $call[3]['type'] ?? null,
            array_filter($calls, static fn (array $call): bool => ($call[2] ?? null) === 'SecurityEventNotification'),
        ));
        $availableStatuses = array_values(array_filter($calls, static fn (array $call): bool =>
            ($call[2] ?? null) === 'StatusNotification'
            && ($call[3]['status'] ?? null) === 'Available'
        ));

        if (!in_array('Downloading', $firmwareStatuses, true)) {
            throw new RuntimeException(
                'OCPP 1.6 firmware update did not report Downloading. State: '
                . json_encode($firmwareState, JSON_THROW_ON_ERROR)
                . '; statuses: ' . json_encode($firmwareStatuses, JSON_THROW_ON_ERROR)
                . "\n" . ($GLOBALS['capturedMockCsmsOutput'] ?? ''),
            );
        }

        expect($firmwareStatuses)->toContain('Downloading', 'Downloaded')
            ->and($firmwareState['state'] ?? null)->toBe($validSignature ? 'Installed' : 'InvalidSignature')
            ->and($securityEvents)->toContain($validSignature ? 'FirmwareUpdated' : 'InvalidFirmwareSignature')
            ->and($availableStatuses)->not->toBe([]);

        if ($validSignature) {
            expect($firmwareStatuses)->toContain('SignatureVerified', 'Installing', 'InstallRebooting', 'Installed')
                ->and($firmwareState['firmware_version'] ?? null)->toStartWith('sim-');
        } else {
            expect($firmwareStatuses)->toContain('InvalidSignature')
                ->and($firmwareState['firmware_version'] ?? null)->toBe('1.0.0');
        }
    } finally {
        foreach ([$app, $worker, $mockCsms, $firmwareServer] as $process) {
            if (is_resource($process)) {
                stopProcess($process);
            }
        }
        foreach (glob($directory . '/*') ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        foreach (glob($directory . '/firmware/*') ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        if (is_dir($directory . '/firmware')) {
            rmdir($directory . '/firmware');
        }
        rmdir($directory);
    }
})->with([
    'valid signed update' => true,
    'invalid firmware signature' => false,
])->group('integration');
