<?php

declare(strict_types=1);

use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\ExchangeRepository;

it('answers OCPP 1.6 GetLog for a security log and reports upload status', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-ocpp16-security-log-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $capturePath = $directory . '/uploaded-security.log';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $uploadPort = findOpenPort();
    $mockCsms = null;
    $uploadServer = null;
    $worker = null;
    $app = null;

    try {
        $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
            'MOCK_CSMS_SEND_OCPP16_SECURITY_LOG' => '1',
            'MOCK_CSMS_OCPP16_SECURITY_LOG_LOCATION' => "http://127.0.0.1:{$uploadPort}/security/",
        ]);
        waitUntilAvailable($mockCsmsPort);
        $uploadServer = startProcess([PHP_BINARY, '-S', "127.0.0.1:{$uploadPort}", __DIR__ . '/fixtures/log-upload-server.php'], [
            'PATH' => (string) getenv('PATH'),
            'LOG_UPLOAD_CAPTURE_PATH' => $capturePath,
        ]);
        waitUntilAvailable($uploadPort);
        $worker = startProcess([PHP_BINARY, __DIR__ . '/../bin/station-worker.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        waitUntilDatabaseReady($databasePath);
        $app = startProcess([PHP_BINARY, '-S', "127.0.0.1:{$appPort}", '-t', __DIR__ . '/../public', __DIR__ . '/../public/router.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        waitUntilAvailable($appPort);

        [$initialStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $initialState = is_string($initialStateBody) ? json_decode($initialStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargerId = (int) ($initialState['chargers'][0]['id'] ?? 0);
        expect($chargerId)->toBeGreaterThan(0);

        $chargerPayload = [
            'charger_id' => $chargerId,
            'protocol_version' => 'ocpp1.6',
            'uses_default_csms' => false,
            'station_identity' => 'Ocpp16SecurityLogStation',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'OCPP 1.6 Security Log Test Model',
            'serial_number' => 'OCPP16-SECLOG-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The security-log test charger should save.');

        (new ExchangeRepository(Database::connect($databasePath)))->record(
            $chargerId,
            'outgoing',
            'SecurityEventNotification',
            '[2,"security-event","SecurityEventNotification",{"type":"TestSecurityEvent"}]',
        );

        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The security-log test charger should boot.');

        $output = waitForProcessOutput($mockCsms, 'OCPP 1.6 GetLog station response:', 8_000);
        $deadline = microtime(true) + 8;
        do {
            $output .= drainProcessOutput($mockCsms);
            if (str_contains($output, 'LogStatusNotification CALL:') && str_contains($output, '"status":"Uploaded"')) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        $uploadedLog = is_file($capturePath) ? file_get_contents($capturePath) : false;
        expect($output)->toContain('"status":"Accepted"')
            ->toContain('LogStatusNotification CALL: ')
            ->toContain('"status":"Uploading"')
            ->toContain('"status":"Uploaded"')
            ->and($uploadedLog)->toBeString()->toContain('SecurityEventNotification');
    } finally {
        foreach ([$app, $worker, $mockCsms, $uploadServer] as $process) {
            if (is_resource($process)) {
                stopProcess($process);
            }
        }
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $capturePath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');
