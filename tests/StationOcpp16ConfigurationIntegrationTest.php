<?php

declare(strict_types=1);

use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;

it('serves OCPP 1.6 GetConfiguration and ChangeConfiguration requests over the station session', function (): void {
    $GLOBALS['testProcesses'] = [];
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $directory = sys_get_temp_dir() . '/charger-ocpp16-configuration-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);

    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = null;
    $worker = null;
    $app = null;

    try {
        $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
            'MOCK_CSMS_SEND_OCPP16_CONFIGURATION' => '1',
        ]);
        waitUntilAvailable($mockCsmsPort);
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
            'station_identity' => 'Ocpp16ConfigurationStation',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'OCPP 1.6 Configuration Test Model',
            'serial_number' => 'OCPP16-CONFIG-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse();

        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse();

        $mockOutput = waitForProcessOutput($mockCsms, 'OCPP 1.6 ChangeConfiguration unsupported response:', 4_000);
        $allMockOutput = $GLOBALS['capturedMockCsmsOutput'] ?? $mockOutput;
        expect($allMockOutput)->toContain('OCPP 1.6 GetConfiguration station response:')
            ->and($allMockOutput)->toContain('"value":"30"')
            ->and($allMockOutput)->toContain('"readonly":true')
            ->and($allMockOutput)->toContain('"value":"Core"')
            ->and($allMockOutput)->toContain('"key":"AuthorizeRemoteTxRequests"')
            ->and($allMockOutput)->toContain('"key":"ClockAlignedDataInterval"')
            ->and($allMockOutput)->toContain('"key":"UnlockConnectorOnEVSideDisconnect"')
            ->and($allMockOutput)->toContain('"unknownKey":["UnknownCoreKey"]')
            ->and($allMockOutput)->toContain('OCPP 1.6 ChangeConfiguration station response: [3,')
            ->and($allMockOutput)->toContain('"status":"Accepted"')
            ->and($allMockOutput)->toContain('"value":"60"')
            ->and($allMockOutput)->toContain('OCPP 1.6 ChangeConfiguration security profile upgrade response: [3,')
            ->and($allMockOutput)->toContain('"key":"SecurityProfile","value":"2","readonly":false')
            ->and($allMockOutput)->toContain('OCPP 1.6 ChangeConfiguration security profile downgrade response: [3,')
            ->and($allMockOutput)->toContain('"status":"Rejected"')
            ->and($allMockOutput)->toContain('"status":"NotSupported"');

        $settings = new DeviceModelSettingsRepository(Database::connect($databasePath));
        expect($settings->get($chargerId, 'HeartbeatInterval'))->toBe('60')
            ->and($settings->get($chargerId, 'TxUpdatedInterval'))->toBe('60')
            ->and($settings->get($chargerId, 'SecurityProfile'))->toBe('2');
    } finally {
        if ($app !== null) {
            stopProcess($app);
        }
        if ($worker !== null) {
            stopProcess($worker);
        }
        stopProcess($mockCsms);
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
});
