<?php

declare(strict_types=1);

use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;

it('reconnects an OCPP 1.6 station over WSS after upgrading SecurityProfile and receiving a hard reset', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-ocpp16-security-profile-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $certificatePath = $directory . '/secure-csms.pem';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $stationIdentity = 'Ocpp16SecurityProfileStation';
    $csmsPassword = 'ocpp16-security-profile-secret';
    $plainMock = null;
    $secureMock = null;
    $worker = null;
    $app = null;

    $privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    expect(!is_object($privateKey))->toBeFalse('Could not generate the local TLS test key.');
    $request = openssl_csr_new(['commonName' => 'localhost'], $privateKey);
    $certificate = openssl_csr_sign($request, null, $privateKey, 1);
    expect(!is_object($certificate))->toBeFalse('Could not generate the local TLS test certificate.');
    openssl_x509_export($certificate, $certificatePem);
    openssl_pkey_export($privateKey, $privateKeyPem);
    file_put_contents($certificatePath, $privateKeyPem . $certificatePem);

    try {
        $plainMock = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
            'MOCK_CSMS_SEND_OCPP16_SECURITY_PROFILE_UPGRADE' => '1',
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

        [$tlsSettingsBody, $tlsSettingsHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/settings/tls",
            'POST',
            json_encode(['tls_server_name' => 'localhost', 'tls_ca_certificate' => $certificatePem], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($tlsSettingsHeaders[0] ?? '', '200') || !is_string($tlsSettingsBody))
            ->toBeFalse('The test CA should be trusted by workspace TLS settings.');

        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargerId = (int) ($state['chargers'][0]['id'] ?? 0);
        $chargerPayload = [
            'charger_id' => $chargerId,
            'protocol_version' => 'ocpp1.6',
            'uses_default_csms' => false,
            'station_identity' => $stationIdentity,
            'csms_password' => $csmsPassword,
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'OCPP 1.6 Security Profile Test Model',
            'serial_number' => 'OCPP16-SEC-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The security-profile test charger should save.');

        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The plaintext CSMS should accept the initial boot.');

        $plainOutput = waitForProcessOutput($plainMock, 'Reset station response: ', 8_000);
        expect($plainOutput)
            ->toContain('OCPP 1.6 SecurityProfile upgrade response: ')
            ->toContain('"status":"Accepted"')
            ->toContain('Reset station response: ');

        stopProcess($plainMock);
        $plainMock = null;
        $secureMock = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_TLS_CERTIFICATE' => $certificatePath,
            'MOCK_CSMS_BASIC_AUTH_STATION' => $stationIdentity,
            'MOCK_CSMS_BASIC_AUTH_PASSWORD' => $csmsPassword,
            'MOCK_CSMS_BASIC_AUTH_PASSWORD_NEXT' => $csmsPassword,
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        ]);
        $secureReady = waitForProcessOutput($secureMock, 'Mock CSMS listening', 4_000);
        expect($secureReady)->toContain('Mock CSMS listening');

        $secureOutput = waitForProcessOutput(
            $secureMock,
            "Connected GET /ocpp/{$stationIdentity} HTTP/1.1",
            12_000,
        );
        $secureOutput .= waitForProcessOutput($secureMock, '"BootNotification"', 5_000);
        expect($secureOutput)
            ->toContain("Connected GET /ocpp/{$stationIdentity} HTTP/1.1")
            ->toContain('BasicAuth accepted connection')
            ->toContain('"BootNotification"');

        $settings = new DeviceModelSettingsRepository(Database::connect($databasePath));
        expect($settings->get($chargerId, 'SecurityProfile'))->toBe('2');
        waitForBootStatus($appPort, $chargerId, 'Accepted', 5_000);
    } finally {
        foreach ([$app, $worker, $plainMock, $secureMock] as $process) {
            if (is_resource($process)) {
                stopProcess($process);
            }
        }
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $certificatePath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');
