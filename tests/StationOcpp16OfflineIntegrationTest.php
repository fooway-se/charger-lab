<?php

declare(strict_types=1);

use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;
use ChargerEmulator\Storage\Ocpp16TransactionMessageRepository;

it('authorizes from cache and replays offline StartTransaction and StopTransaction in order', function (): void {
    $GLOBALS['testProcesses'] = [];
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $directory = sys_get_temp_dir() . '/charger-ocpp16-offline-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);

    $databasePath = $directory . '/emulator.sqlite';
    $closeSignalPath = $directory . '/close-csms-connection';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = null;
    $worker = null;
    $app = null;
    $restartedMockCsms = null;

    try {
        $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
            'MOCK_CSMS_CLOSE_AFTER_STATUS_COUNT' => '1',
            'MOCK_CSMS_CLOSE_SIGNAL_PATH' => $closeSignalPath,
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
        $chargerPayload = [
            'charger_id' => $chargerId,
            'protocol_version' => 'ocpp1.6',
            'uses_default_csms' => false,
            'station_identity' => 'Ocpp16OfflineStation',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'OCPP 1.6 Offline Test Model',
            'serial_number' => 'OCPP16-OFFLINE-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect($saveHeaders[0] ?? '')->toContain('200');
        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect($bootHeaders[0] ?? '')->toContain('200');

        [$authorizeBody, $authorizeHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            json_encode(['charger_id' => $chargerId, 'rfid_token' => 'OFFLINE-VALID-TAG'], JSON_THROW_ON_ERROR),
            'application/json',
        );
        $authorize = is_string($authorizeBody) ? json_decode($authorizeBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect($authorizeHeaders[0] ?? '')->toContain('200')
            ->and($authorize['result']['idTagInfo']['status'] ?? null)->toBe('Accepted');

        $settingsDatabase = Database::connect($databasePath);
        (new DeviceModelSettingsRepository($settingsDatabase))->set($chargerId, 'LocalAuthorizeOffline', 'true');
        unset($settingsDatabase);
        touch($closeSignalPath);

        $offlineDeadline = microtime(true) + 4;
        do {
            [$offlineStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
            $offlineState = is_string($offlineStateBody) ? json_decode($offlineStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
            if (($offlineState['chargers'][0]['connection_status'] ?? null) === 'Connection failed') {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $offlineDeadline);
        expect($offlineState['chargers'][0]['connection_status'] ?? null)->toBe('Connection failed');
        unlink($closeSignalPath);

        [$unknownAuthorizeBody, $unknownAuthorizeHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            json_encode(['charger_id' => $chargerId, 'rfid_token' => 'OFFLINE-UNKNOWN-TAG'], JSON_THROW_ON_ERROR),
            'application/json',
        );
        $unknownAuthorize = is_string($unknownAuthorizeBody) ? json_decode($unknownAuthorizeBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect($unknownAuthorizeHeaders[0] ?? '')->toContain('200')
            ->and($unknownAuthorize['result']['idTagInfo']['status'] ?? null)->toBe('Invalid');

        [, $plugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect($plugHeaders[0] ?? '')->toContain('200');
        [$offlineAuthorizeBody, $offlineAuthorizeHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1, 'rfid_token' => 'OFFLINE-VALID-TAG'], JSON_THROW_ON_ERROR),
            'application/json',
        );
        $offlineAuthorize = is_string($offlineAuthorizeBody) ? json_decode($offlineAuthorizeBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect($offlineAuthorizeHeaders[0] ?? '')->toContain('200')
            ->and($offlineAuthorize['result']['idTagInfo']['status'] ?? null)->toBe('Accepted');
        [, $unplugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/unplug",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect($unplugHeaders[0] ?? '')->toContain('200');

        $messagesDatabase = Database::connect($databasePath);
        $messages = new Ocpp16TransactionMessageRepository($messagesDatabase);
        $pending = $messages->dueForCharger($chargerId);
        expect($pending)->toHaveCount(1)
            ->and($pending[0]['start_status'])->toBe('pending')
            ->and($pending[0]['stop_status'])->toBe('pending');
        unset($messages, $messagesDatabase);

        [$unpluggedStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $unpluggedState = is_string($unpluggedStateBody) ? json_decode($unpluggedStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect($unpluggedState['chargers'][0]['outlets'][0]['connector_status'] ?? null)->toBe('Available')
            ->and($unpluggedState['chargers'][0]['outlets'][0]['transaction_id'] ?? null)->toBeNull();

        $replayOutput = waitForProcessOutput($mockCsms, 'StopTransaction', 10_000);
        $startCallPosition = strpos($replayOutput, '"StartTransaction"');
        $stopCallPosition = strpos($replayOutput, '"StopTransaction"');
        expect($replayOutput)->toContain('StartTransaction')
            ->toContain('StopTransaction')
            ->toContain('"transactionId":1');
        expect($startCallPosition !== false && $stopCallPosition !== false)->toBeTrue();
        expect($startCallPosition)->toBeLessThan($stopCallPosition);

        [$finalStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $finalState = is_string($finalStateBody) ? json_decode($finalStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $outlet = $finalState['chargers'][0]['outlets'][0] ?? [];
        $messagesDatabase = Database::connect($databasePath);
        $messages = new Ocpp16TransactionMessageRepository($messagesDatabase);
        expect($outlet['connector_status'] ?? null)->toBe('Available')
            ->and($outlet['transaction_id'] ?? null)->toBeNull()
            ->and($messages->dueForCharger($chargerId))->toBe([]);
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
        if (is_resource($restartedMockCsms)) {
            stopProcess($restartedMockCsms);
        }
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $closeSignalPath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');
