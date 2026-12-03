<?php

declare(strict_types=1);

it('boots an OCPP 1.6J charger and reports connector status using 1.6 fields', function (): void {
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-ocpp16-boot-' . bin2hex(random_bytes(6));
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
            'MOCK_CSMS_PROTOCOL_VERSION' => 'ocpp1.6',
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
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
        expect($chargerId < 1)->toBeFalse('The test workspace should initialize a charger.');

        $chargerPayload = [
            'charger_id' => $chargerId,
            'protocol_version' => 'ocpp1.6',
            'uses_default_csms' => false,
            'station_identity' => 'Ocpp16BootStation',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'OCPP 1.6 Test Model',
            'serial_number' => 'OCPP16-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [$saveBody, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 charger configuration should save.');

        [$bootBody, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        $bootResponse = is_string($bootBody) ? json_decode($bootBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 CSMS should accept BootNotification.');

        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $charger = $state['chargers'][0] ?? [];
        $messages = array_map(
            static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter($charger['entries'] ?? [], static fn (array $entry): bool => $entry['direction'] === 'outgoing')),
        );
        $bootCall = array_values(array_filter($messages, static fn (array $message): bool => ($message[2] ?? null) === 'BootNotification'))[0] ?? [];
        $statusCall = array_values(array_filter($messages, static fn (array $message): bool => ($message[2] ?? null) === 'StatusNotification'))[0] ?? [];

        expect($bootResponse['result']['status'] ?? null)->toBe('Accepted')
            ->and($charger['protocol_version'] ?? null)->toBe('ocpp1.6')
            ->and($charger['boot_status'] ?? null)->toBe('Accepted')
            ->and($charger['connection_status'] ?? null)->toBe('Connected')
            ->and($bootCall[3]['chargePointVendor'] ?? null)->toBe('Test Vendor')
            ->and($bootCall[3]['chargePointModel'] ?? null)->toBe('OCPP 1.6 Test Model')
            ->and(array_key_exists('chargingStation', $bootCall[3] ?? []))->toBeFalse()
            ->and($statusCall[3]['connectorId'] ?? null)->toBe(1)
            ->and($statusCall[3]['errorCode'] ?? null)->toBe('NoError')
            ->and($statusCall[3]['status'] ?? null)->toBe('Available');
    } finally {
        if (is_resource($app)) {
            stopProcess($app);
        }
        if (is_resource($worker)) {
            stopProcess($worker);
        }
        if (is_resource($mockCsms)) {
            stopProcess($mockCsms);
        }
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');
