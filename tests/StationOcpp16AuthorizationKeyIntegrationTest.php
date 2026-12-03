<?php

declare(strict_types=1);

it('accepts AuthorizationKey, reconnects with its decoded password and redacts it from logs', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-ocpp16-authorization-key-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $connectionCountPath = $directory . '/auth-connection-count';
    $updateSentPath = $directory . '/authorization-key-update-sent';
    $stationIdentity = 'Ocpp16AuthorizationKeyStation';
    $initialPassword = 'initial-ocpp16-password-123';
    $newPassword = 'OCA_OCTT_admin_test';
    $mockCsms = null;
    $worker = null;
    $app = null;

    try {
        $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_BASIC_AUTH_STATION' => $stationIdentity,
            'MOCK_CSMS_BASIC_AUTH_PASSWORD' => $initialPassword,
            'MOCK_CSMS_BASIC_AUTH_PASSWORD_NEXT' => $newPassword,
            'MOCK_CSMS_BASIC_AUTH_CONNECTION_COUNT_PATH' => $connectionCountPath,
            'MOCK_CSMS_SEND_OCPP16_AUTHORIZATION_KEY_UPDATE' => '1',
            'MOCK_CSMS_OCPP16_AUTHORIZATION_KEY_UPDATE_SENT_PATH' => $updateSentPath,
            'MOCK_CSMS_OCPP16_AUTHORIZATION_KEY' => bin2hex($newPassword),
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
            'station_identity' => $stationIdentity,
            'csms_password' => $initialPassword,
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'OCPP 1.6 AuthorizationKey Test Model',
            'serial_number' => 'OCPP16-AUTHKEY-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The AuthorizationKey test charger should save.');

        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The AuthorizationKey test charger should boot.');

        $output = waitForProcessOutput($mockCsms, 'BasicAuth accepted connection #2', 8_000);
        waitForBootStatus($appPort, $chargerId, 'Accepted', 5_000);
        [$finalStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $finalState = is_string($finalStateBody) ? json_decode($finalStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $database = new PDO('sqlite:' . $databasePath);
        $storedPassword = $database->query('SELECT csms_password FROM charger WHERE id = ' . $chargerId)->fetchColumn();
        $messages = json_encode($finalState['chargers'][0]['entries'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        expect($output)->toContain('OCPP 1.6 AuthorizationKey station response: ')
            ->toContain('BasicAuth accepted connection #2')
            ->and($storedPassword)->toBe($newPassword)
            ->and($finalState['chargers'][0]['connection_status'] ?? null)->toBe('Connected')
            ->and($messages)->toContain('[redacted]')
            ->not->toContain(bin2hex($newPassword));
    } finally {
        foreach ([$app, $worker, $mockCsms] as $process) {
            if (is_resource($process)) {
                stopProcess($process);
            }
        }
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $connectionCountPath, $updateSentPath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');
