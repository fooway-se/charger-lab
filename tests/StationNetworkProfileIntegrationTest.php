<?php

declare(strict_types=1);

use ChargerEmulator\Domain\CertificateManagementManager;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;
use ChargerEmulator\Storage\NetworkProfileRepository;
use ChargerEmulator\Storage\OcppCertificateRepository;
use ChargerEmulator\Storage\TransactionEventOutboxRepository;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;

it('reconnects with a RemoteReset BootNotification after an idle Immediate reset', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-reset-immediate-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $resetSentPath = $directory . '/reset-sent';
    $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_RESET' => '1',
        'MOCK_CSMS_RESET_SENT_PATH' => $resetSentPath,
        'MOCK_CSMS_SEND_NETWORK_PROFILE' => '1',
        'MOCK_CSMS_NETWORK_PROFILE_URL' => "ws://127.0.0.1:{$mockCsmsPort}/backup",
    ]);
    $worker = null;
    $app = null;

    try {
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

        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargerId = (int) ($state['chargers'][0]['id'] ?? 0);
        $chargerPayload = json_encode([
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'ResetIntegrationCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Reset Test Model',
            'serial_number' => 'RESET-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');

        [, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The CSMS should accept the initial boot.');

        $resetResponseOutput = waitForProcessOutput($mockCsms, 'Reset station response: ', 3_000);
        expect($resetResponseOutput)->toContain('Reset station response: ')
            ->toContain('"status":"Accepted"');

        $resetBootOutput = waitForProcessOutput($mockCsms, 'RemoteReset', 4_000);
        expect($resetBootOutput)->toContain('RemoteReset');
        expect((string) ($GLOBALS['capturedMockCsmsOutput'] ?? ''))
            ->toContain('Connected GET /backup/ResetIntegrationCharger');
        waitForBootStatus($appPort, $chargerId, 'Accepted', 3_000);
    } finally {
        if (is_resource($app)) {
            stopProcess($app);
        }
        if (is_resource($worker)) {
            stopProcess($worker);
        }
        stopProcess($mockCsms);
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $resetSentPath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');

it('retries an OCPP 1.6J boot using newly saved CSMS credentials after a failed handshake', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-updated-csms-credentials-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $stationIdentity = 'UpdatedCredentialsOcpp16Station';
    $oldPassword = 'stale-basic-auth-password-123';
    $newPassword = 'refreshed-basic-auth-password-456';
    $mockCsms = null;
    $worker = null;
    $app = null;

    try {
        $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_BASIC_AUTH_STATION' => $stationIdentity,
            'MOCK_CSMS_BASIC_AUTH_PASSWORD' => $newPassword,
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

        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $charger = $state['chargers'][0] ?? [];
        $chargerId = (int) ($charger['id'] ?? 0);
        $configuration = [
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => $stationIdentity,
            'csms_password' => $oldPassword,
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'protocol_version' => 'ocpp1.6',
            'vendor_name' => 'Test Vendor',
            'model' => 'Updated Credentials OCPP 1.6 Model',
            'serial_number' => 'UPDATED-CREDENTIALS-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect($chargerId)->toBeGreaterThan(0)
            ->and($saveHeaders[0] ?? '')->toContain('200');

        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect($bootHeaders[0] ?? '')->toContain('502');
        waitForBootStatus($appPort, $chargerId, 'Connection failed', 3_000);

        $configuration['csms_password'] = $newPassword;
        [, $updatedSaveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect($updatedSaveHeaders[0] ?? '')->toContain('200');
        [, $connectionTestHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/connection/test",
            'POST',
            json_encode(['charger_id' => $chargerId], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect($connectionTestHeaders[0] ?? '')->toContain('200');

        [$retryBootBody, $retryBootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect($retryBootHeaders[0] ?? '')->toContain('200')
            ->and($retryBootBody)->not->toContain('HTTP 401');
        waitForBootStatus($appPort, $chargerId, 'Accepted', 5_000);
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
        foreach (glob($directory . '/*') ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
})->group('integration');

it('reports a rejected TLS version after reconnecting to a secure fallback profile', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-invalid-tls-version-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $certificatePath = $directory . '/secure-csms.pem';
    $legacyTlsPort = 0;
    $secureMockPort = findOpenPort();
    $appPort = findOpenPort();

    $privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    expect(!is_object($privateKey))->toBeFalse('Could not generate the local TLS test key.');
    $request = openssl_csr_new(['commonName' => 'localhost'], $privateKey);
    $certificate = openssl_csr_sign($request, null, $privateKey, 1);
    expect(!is_object($certificate))->toBeFalse('Could not generate the local TLS test certificate.');
    openssl_x509_export($certificate, $certificatePem);
    openssl_pkey_export($privateKey, $privateKeyPem);
    file_put_contents($certificatePath, $privateKeyPem . $certificatePem);

    $legacyTlsPeer = startProcess([PHP_BINARY, __DIR__ . '/fixtures/websocket-peer.php'], [
        'PATH' => (string) getenv('PATH'),
        'WEBSOCKET_TEST_MODE' => 'tls-version-too-low',
    ]);
    $secureMock = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $secureMockPort,
        'MOCK_CSMS_TLS_CERTIFICATE' => $certificatePath,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
    ]);
    $worker = null;
    $app = null;

    try {
        $legacyReady = waitForProcessOutput($legacyTlsPeer, 'READY:', 4_000);
        expect(!preg_match('/READY:(\d+):([A-Za-z0-9+\/]+=*)/', $legacyReady, $legacyReadyMatch))->toBeFalse();
        $legacyTlsPort = (int) $legacyReadyMatch[1];
        $secureReady = waitForProcessOutput($secureMock, 'Mock CSMS listening', 4_000);
        expect($secureReady)->toContain('Mock CSMS listening');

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

        [, $tlsSettingsHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/settings/tls",
            'POST',
            json_encode(['tls_server_name' => 'localhost', 'tls_ca_certificate' => $certificatePem], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($tlsSettingsHeaders[0] ?? '', '200'))->toBeFalse('The test CA should be trusted by workspace TLS settings.');

        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargerId = (int) ($state['chargers'][0]['id'] ?? 0);
        $legacyUrl = "wss://127.0.0.1:{$legacyTlsPort}/legacy";
        $secureUrl = "wss://127.0.0.1:{$secureMockPort}/secure";
        $chargerPayload = json_encode([
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'InvalidTlsVersionCharger',
            'csms_url' => $legacyUrl,
            'vendor_name' => 'Test Vendor',
            'model' => 'TLS Version Test Model',
            'serial_number' => 'TLS-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');

        $database = new PDO('sqlite:' . $databasePath);
        $profiles = new NetworkProfileRepository($database);
        $profileTemplate = [
            'ocppVersion' => 'OCPP20',
            'ocppTransport' => 'JSON',
            'messageTimeout' => 8,
            'securityProfile' => 2,
            'ocppInterface' => 'Wired0',
        ];
        $profiles->set($chargerId, [...$profileTemplate, 'ocppCsmsUrl' => $legacyUrl], 1);
        $profiles->set($chargerId, [...$profileTemplate, 'ocppCsmsUrl' => $secureUrl], 2);
        $deviceSettings = new DeviceModelSettingsRepository($database);
        $deviceSettings->set($chargerId, 'NetworkConfigurationPriority', '1,2');
        $deviceSettings->set($chargerId, 'NetworkProfileConnectionAttempts', '1');
        $deviceSettings->set($chargerId, 'RetryBackOffWaitMinimum', '1');
        $deviceSettings->set($chargerId, 'RetryBackOffRandomRange', '0');
        expect($deviceSettings->get($chargerId, 'NetworkConfigurationPriority'))->toBe('1,2')
            ->and($deviceSettings->get($chargerId, 'NetworkProfileConnectionAttempts'))->toBe('1')
            ->and($profiles->prioritized($chargerId, (new ChargerRepository($database))->get($chargerId), '1,2'))->toHaveCount(2);
        unset($database);

        [, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        expect(str_contains($bootHeaders[0] ?? '', '502'))->toBeTrue('The minimum TLS version should reject the first connection.');

        $securityEventOutput = waitForProcessOutput($secureMock, '"type":"InvalidTLSVersion"', 8_000);
        expect($securityEventOutput)->toContain('SecurityEventNotification CALL: ')
            ->toContain('"type":"InvalidTLSVersion"');
    } finally {
        if (is_resource($app)) {
            stopProcess($app);
        }
        if (is_resource($worker)) {
            stopProcess($worker);
        }
        stopProcess($legacyTlsPeer);
        stopProcess($secureMock);
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $certificatePath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');

it('reconnects to a Security Profile 2 WSS network profile after reset', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-security-profile-2-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $certificatePath = $directory . '/secure-csms.pem';
    $resetSentPath = $directory . '/reset-sent';
    $plainMockPort = findOpenPort();
    $secureMockPort = findOpenPort();
    $appPort = findOpenPort();

    $privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    expect(!is_object($privateKey))->toBeFalse('Could not generate the local TLS test key.');
    $request = openssl_csr_new(['commonName' => 'localhost'], $privateKey);
    $certificate = openssl_csr_sign($request, null, $privateKey, 1);
    expect(!is_object($certificate))->toBeFalse('Could not generate the local TLS test certificate.');
    openssl_x509_export($certificate, $certificatePem);
    openssl_pkey_export($privateKey, $privateKeyPem);
    file_put_contents($certificatePath, $privateKeyPem . $certificatePem);

    $plainMock = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $plainMockPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_RESET' => '1',
        'MOCK_CSMS_RESET_SENT_PATH' => $resetSentPath,
        'MOCK_CSMS_SEND_NETWORK_PROFILE' => '1',
        'MOCK_CSMS_NETWORK_PROFILE_URL' => "wss://127.0.0.1:{$secureMockPort}/secure",
        'MOCK_CSMS_NETWORK_PROFILE_SECURITY' => '2',
    ]);
    $secureMock = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $secureMockPort,
        'MOCK_CSMS_TLS_CERTIFICATE' => $certificatePath,
        'MOCK_CSMS_BASIC_AUTH_STATION' => 'SecurityProfileTwoCharger',
        'MOCK_CSMS_BASIC_AUTH_PASSWORD' => 'security-profile-two-secret',
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_SECURITY_PROFILE_DOWNGRADE' => '1',
    ]);
    $worker = null;
    $app = null;

    try {
        waitUntilAvailable($plainMockPort);
        $secureReady = waitForProcessOutput($secureMock, 'Mock CSMS listening', 4_000);
        expect($secureReady)->toContain('Mock CSMS listening');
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
        $chargerPayload = json_encode([
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'SecurityProfileTwoCharger',
            'csms_password' => 'security-profile-two-secret',
            'csms_url' => "ws://127.0.0.1:{$plainMockPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Security Profile Test Model',
            'serial_number' => 'SEC-002',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');

        [, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The plaintext CSMS should accept the initial boot.');

        $resetResponse = waitForProcessOutput($plainMock, 'Reset station response: ', 3_000);
        expect($resetResponse)->toContain('"status":"Accepted"');

        $secureOutput = waitForProcessOutput($secureMock, '"reason":"RemoteReset"', 5_000);
        $secureOutput .= drainProcessOutput($secureMock);
        expect($secureOutput)
            ->toContain('Connected GET /secure/SecurityProfileTwoCharger HTTP/1.1')
            ->toContain('Security profile downgrade station response: ')
            ->toContain('"status":"Rejected"')
            ->toContain('"reason":"RemoteReset"');

        $database = new PDO('sqlite:' . $databasePath);
        $profile = json_decode((string) $database->query(
            "SELECT connection_data FROM network_profile WHERE charger_id = {$chargerId} AND configuration_slot = 1",
        )->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
        expect($profile['securityProfile'] ?? null)->toBe(2)
            ->and($profile['ocppCsmsUrl'] ?? null)->toBe("wss://127.0.0.1:{$secureMockPort}/secure");
        unset($database);
        waitForBootStatus($appPort, $chargerId, 'Accepted', 3_000);
    } finally {
        if (is_resource($app)) {
            stopProcess($app);
        }
        if (is_resource($worker)) {
            stopProcess($worker);
        }
        stopProcess($plainMock);
        stopProcess($secureMock);
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $resetSentPath, $certificatePath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');

it('updates BasicAuthPassword, reconnects with it, and keeps password values out of exchange logs', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-basic-auth-rotation-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $connectionCountPath = $directory . '/auth-connection-count';
    $stationIdentity = 'BasicAuthRotationCharger';
    $initialPassword = 'initial-basic-auth-password-123';
    $invalidPassword = 'too-short';
    $newPassword = 'rotated-basic-auth-password-456';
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
            'MOCK_CSMS_SET_INVALID_BASIC_AUTH_PASSWORD' => $invalidPassword,
            'MOCK_CSMS_SET_BASIC_AUTH_PASSWORD' => $newPassword,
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
        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $charger = $state['chargers'][0] ?? [];
        $chargerId = (int) ($charger['id'] ?? 0);
        $configuration = [
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => $stationIdentity,
            'csms_password' => $initialPassword,
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Basic Auth Rotation Test Model',
            'serial_number' => 'BASIC-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect($chargerId)->toBeGreaterThan(0)
            ->and($saveHeaders[0] ?? '')->toContain('200');

        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect($bootHeaders[0] ?? '')->toContain('200');
        waitForBootStatus($appPort, $chargerId, 'Accepted', 5_000);

        waitForProcessOutput($mockCsms, 'Invalid BasicAuthPassword station response: ', 3_000);
        $capturedOutput = (string) ($GLOBALS['capturedMockCsmsOutput'] ?? '');
        if (!str_contains($capturedOutput, 'BasicAuthPassword station response: ')) {
            waitForProcessOutput($mockCsms, 'BasicAuthPassword station response: ', 3_000);
        }
        $capturedOutput = (string) ($GLOBALS['capturedMockCsmsOutput'] ?? '');
        if (!str_contains($capturedOutput, 'BasicAuth accepted connection #2')) {
            waitForProcessOutput($mockCsms, 'BasicAuth accepted connection #2', 3_000);
        }
        $capturedOutput = (string) ($GLOBALS['capturedMockCsmsOutput'] ?? '');
        $invalidResponse = current(array_values(array_filter(
            explode("\n", $capturedOutput),
            static fn (string $line): bool => str_starts_with($line, 'Invalid BasicAuthPassword station response: '),
        ))) ?: '';
        $validResponse = current(array_values(array_filter(
            explode("\n", $capturedOutput),
            static fn (string $line): bool => str_starts_with($line, 'BasicAuthPassword station response: '),
        ))) ?: '';
        [$finalStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $finalState = is_string($finalStateBody) ? json_decode($finalStateBody, true, flags: JSON_THROW_ON_ERROR) : [];

        expect($invalidResponse)->toContain('"attributeStatus":"Rejected"')
            ->and($validResponse)->toContain('"attributeStatus":"Accepted"')
            ->and($capturedOutput)->toContain('BasicAuth accepted connection #2')
            ->and(json_encode($finalState['chargers'][0]['entries'] ?? [], JSON_THROW_ON_ERROR))->not->toContain($newPassword);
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
        foreach (glob($directory . '/*') ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
})->group('integration');

it('falls back to the last successful profile when the prioritized profile cannot connect', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-network-profile-fallback-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $unreachablePort = findOpenPort();
    $appPort = findOpenPort();
    $resetSentPath = $directory . '/reset-sent';
    $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_RESET' => '1',
        'MOCK_CSMS_RESET_SENT_PATH' => $resetSentPath,
        'MOCK_CSMS_SEND_NETWORK_PROFILE' => '1',
        'MOCK_CSMS_NETWORK_PROFILE_URL' => "ws://127.0.0.1:{$unreachablePort}/unreachable",
        'MOCK_CSMS_NETWORK_PRIORITY' => '1',
        'MOCK_CSMS_NETWORK_PROFILE_ATTEMPTS' => '1',
    ]);
    $worker = null;
    $app = null;

    try {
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

        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargerId = (int) ($state['chargers'][0]['id'] ?? 0);
        $chargerPayload = json_encode([
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'ProfileFallbackCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Network Profile Fallback Model',
            'serial_number' => 'PROFILE-FALLBACK-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');
        [, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The CSMS should accept the initial boot.');

        waitForProcessOutput($mockCsms, 'Reset station response: ', 3_000);
        $fallbackOutput = waitForProcessOutput($mockCsms, 'Connected GET /ocpp/ProfileFallbackCharger', 10_000);
        waitForBootStatus($appPort, $chargerId, 'Accepted', 3_000);
        $output = $fallbackOutput . (string) ($GLOBALS['capturedMockCsmsOutput'] ?? '');
        expect(substr_count($output, 'Connected GET /ocpp/ProfileFallbackCharger'))
            ->toBeGreaterThanOrEqual(2, 'After slot 1 fails, the station should reconnect with its last successful slot 0 profile.');
    } finally {
        if (is_resource($app)) {
            stopProcess($app);
        }
        if (is_resource($worker)) {
            stopProcess($worker);
        }
        stopProcess($mockCsms);
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $resetSentPath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');

it('migrates to the configured network profile after an OnIdle reset', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-network-profile-migration-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $sourcePort = findOpenPort();
    $targetPort = findOpenPort();
    $appPort = findOpenPort();
    $resetSentPath = $directory . '/reset-sent';
    $sourceCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $sourcePort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_RESET' => '1',
        'MOCK_CSMS_RESET_TYPE' => 'OnIdle',
        'MOCK_CSMS_RESET_SENT_PATH' => $resetSentPath,
        'MOCK_CSMS_SEND_NETWORK_PROFILE' => '1',
        'MOCK_CSMS_NETWORK_PROFILE_URL' => "wss://127.0.0.1:{$targetPort}/ocpp",
        'MOCK_CSMS_NETWORK_PROFILE_SECURITY' => '2',
        'MOCK_CSMS_NETWORK_PRIORITY' => '1,0',
    ]);
    $targetCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $targetPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_TLS_CERTIFICATE' => __DIR__ . '/fixtures/csms-test-identity.pem',
    ]);
    $worker = null;
    $app = null;

    try {
        waitUntilAvailable($sourcePort);
        waitForProcessOutput($targetCsms, 'Mock CSMS listening on ', 3_000);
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

        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargerId = (int) ($state['chargers'][0]['id'] ?? 0);
        $csmsRoot = file_get_contents(__DIR__ . '/fixtures/csms-test-root.pem');
        expect(is_string($csmsRoot))->toBeTrue();
        $certificateManagement = new CertificateManagementManager(new OcppCertificateRepository(Database::connect($databasePath)));
        expect($certificateManagement->install($chargerId, [
            'certificateType' => 'CSMSRootCertificate',
            'certificate' => $csmsRoot,
        ]))->toBe(['status' => 'Accepted']);
        $chargerPayload = json_encode([
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'ProfileMigrationCharger',
            'csms_url' => "ws://127.0.0.1:{$sourcePort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Network Profile Migration Model',
            'serial_number' => 'PROFILE-MIGRATION-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The migration charger should save before booting.');
        [, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The source CSMS should accept the initial boot.');

        $sourceOutput = waitForProcessOutput($sourceCsms, 'Reset station response: ', 5_000);
        $targetOutput = waitForProcessOutput($targetCsms, 'OCPP in: ', 10_000);
        waitForBootStatus($appPort, $chargerId, 'Accepted', 3_000);
        $activeProfile = (new DeviceModelSettingsRepository(Database::connect($databasePath)))->get($chargerId, 'ActiveNetworkProfile');

        expect($sourceOutput)->toContain('Network priority station response: ')
            ->and($sourceOutput)->toContain('"attributeStatus":"Accepted"')
            ->and($activeProfile)->toBe('1')
            ->and($targetOutput)->toContain('"BootNotification"')
            ->and($targetOutput)->toContain('"reason":"RemoteReset"');
    } finally {
        if (is_resource($app)) {
            stopProcess($app);
        }
        if (is_resource($worker)) {
            stopProcess($worker);
        }
        stopProcess($sourceCsms);
        stopProcess($targetCsms);
        foreach (glob($directory . '/*') ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');

it('honors the requested reset timing with an active transaction ({type})', function (
    string $resetType,
    string $expectedStatus,
    string $expectedStoppedReason,
): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-reset-on-idle-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $resetSentPath = $directory . '/reset-sent';
    $remoteStartSentPath = $directory . '/remote-start-sent';
    $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_CALL' => '1',
        'MOCK_CSMS_SEND_REMOTE_START' => '1',
        'MOCK_CSMS_REMOTE_STOP_BEFORE_PLUG' => '1',
        'MOCK_CSMS_SEND_RESET_AFTER_REMOTE_START' => '1',
        'MOCK_CSMS_RESET_TYPE' => $resetType,
        'MOCK_CSMS_RESET_SENT_PATH' => $resetSentPath,
        'MOCK_CSMS_REMOTE_START_SENT_PATH' => $remoteStartSentPath,
    ]);
    $worker = null;
    $app = null;

    try {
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

        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargerId = (int) ($state['chargers'][0]['id'] ?? 0);
        $chargerPayload = json_encode([
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'ResetOnIdleCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Reset Test Model',
            'serial_number' => 'RESET-IDLE-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');
        [, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The CSMS should accept the initial boot.');

        $resetOutput = waitForProcessOutput($mockCsms, 'RemoteReset', 5_000);
        expect($resetOutput)->toContain('RemoteStart TransactionEvent: ')
            ->toContain('Reset station response: ')
            ->toContain('"status":"' . $expectedStatus . '"')
            ->toContain('RemoteReset');
        waitForBootStatus($appPort, $chargerId, 'Accepted', 3_000);

        [$resetStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $resetState = is_string($resetStateBody) ? json_decode($resetStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $entries = $resetState['chargers'][0]['entries'] ?? [];
        $resetOutlet = $resetState['chargers'][0]['outlets'][0] ?? [];
        $endedEntries = array_values(array_filter($entries, static function (array $entry): bool {
            if (($entry['action'] ?? null) !== 'TransactionEvent' || ($entry['direction'] ?? null) !== 'outgoing') {
                return false;
            }

            $call = json_decode($entry['message'], true);

            return ($call[3]['eventType'] ?? null) === 'Ended';
        }));
        $resetBootEntries = array_values(array_filter($entries, static function (array $entry): bool {
            if (($entry['action'] ?? null) !== 'BootNotification' || ($entry['direction'] ?? null) !== 'outgoing') {
                return false;
            }

            $call = json_decode($entry['message'], true);

            return ($call[3]['reason'] ?? null) === 'RemoteReset';
        }));
        $endedCall = json_decode($endedEntries[0]['message'] ?? 'null', true);
        $endedPosition = array_search($endedEntries[0] ?? null, $entries, true);
        $resetBootPosition = array_search($resetBootEntries[0] ?? null, $entries, true);

        expect($endedEntries)->toHaveCount(1)
            ->and($endedCall[3]['transactionInfo']['stoppedReason'] ?? null)->toBe($expectedStoppedReason)
            ->and($resetBootEntries)->not->toBeEmpty()
            ->and($resetOutlet['connector_status'] ?? null)->toBe('Available')
            ->and($resetOutlet['can_start_transaction'] ?? null)->toBeTrue()
            ->and($endedPosition)->toBeLessThan($resetBootPosition, 'The RemoteReset BootNotification must follow the Ended event.');
    } finally {
        if (is_resource($app)) {
            stopProcess($app);
        }
        if (is_resource($worker)) {
            stopProcess($worker);
        }
        stopProcess($mockCsms);
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $resetSentPath, $remoteStartSentPath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->with([
    ['OnIdle', 'Scheduled', 'Remote'],
    ['Immediate', 'Accepted', 'ImmediateReset'],
])->group('integration');

it('preserves an OnIdle reset across worker restart without booting before the transaction ends', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-reset-restart-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $resetSentPath = $directory . '/reset-sent';
    $remoteStartSentPath = $directory . '/remote-start-sent';
    $continuePath = $directory . '/remote-start-continue';
    $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_CALL' => '1',
        'MOCK_CSMS_SEND_REMOTE_START' => '1',
        'MOCK_CSMS_SEND_RESET_AFTER_REMOTE_START' => '1',
        'MOCK_CSMS_RESET_TYPE' => 'OnIdle',
        'MOCK_CSMS_RESET_SENT_PATH' => $resetSentPath,
        'MOCK_CSMS_REMOTE_START_SENT_PATH' => $remoteStartSentPath,
        'MOCK_CSMS_REMOTE_START_CONTINUE_PATH' => $continuePath,
        'MOCK_CSMS_SET_METER_SETTINGS' => '1',
    ]);
    $worker = null;
    $app = null;

    try {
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

        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargerId = (int) ($state['chargers'][0]['id'] ?? 0);
        $chargerPayload = json_encode([
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'ResetRestartCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Reset Test Model',
            'serial_number' => 'RESET-RESTART-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');
        [, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The CSMS should accept the initial boot.');

        $resetResponseOutput = waitForProcessOutput($mockCsms, 'Reset station response: ', 5_000);
        expect($resetResponseOutput)->toContain('"status":"Scheduled"');
        $database = new PDO('sqlite:' . $databasePath);
        $persistedReset = $database->query(
            "SELECT reset_type, response_status FROM reset_request WHERE charger_id = {$chargerId}",
        )->fetch(PDO::FETCH_ASSOC);
        unset($database);
        expect($persistedReset)->toBe(['reset_type' => 'OnIdle', 'response_status' => 'Scheduled']);

        drainProcessOutput($mockCsms);
        stopProcess($worker);
        drainProcessOutput($mockCsms);
        $worker = startProcess([PHP_BINARY, __DIR__ . '/../bin/station-worker.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        waitUntilDatabaseReady($databasePath);
        $reconnectOutput = waitForProcessOutput($mockCsms, 'Connected GET /ocpp/ResetRestartCharger HTTP/1.1', 4_000);
        expect($reconnectOutput)->toContain('Connected GET /ocpp/ResetRestartCharger HTTP/1.1')
            ->not->toContain('"reason":"RemoteReset"');
        [$waitingStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $waitingState = is_string($waitingStateBody) ? json_decode($waitingStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect($waitingState['chargers'][0]['outlets'][0]['remote_start_pending'] ?? null)->toBeTrue();

        [, $plugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($plugHeaders[0] ?? '', '200'))->toBeFalse('The already active remote-start transaction may still receive its vehicle.');
        [, $authorizeHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            json_encode(['charger_id' => $chargerId, 'rfid_token' => '04A1B2C3D4'], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($authorizeHeaders[0] ?? '', '200'))->toBeFalse('The vehicle token should be authorized before unplugging.');
        [, $unplugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/unplug",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($unplugHeaders[0] ?? '', '200'))->toBeFalse('The active transaction should end before the reset.');

        $resetBootOutput = waitForProcessOutput($mockCsms, 'RemoteReset', 5_000);
        expect($resetBootOutput)->toContain('RemoteReset');
        waitForBootStatus($appPort, $chargerId, 'Accepted', 3_000);
        [$finalStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $finalState = is_string($finalStateBody) ? json_decode($finalStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $entries = $finalState['chargers'][0]['entries'] ?? [];
        $remoteStarted = array_values(array_filter($entries, static function (array $entry): bool {
            if (($entry['action'] ?? null) !== 'TransactionEvent' || ($entry['direction'] ?? null) !== 'outgoing') {
                return false;
            }

            $call = json_decode($entry['message'], true);

            return ($call[3]['eventType'] ?? null) === 'Started'
                && ($call[3]['triggerReason'] ?? null) === 'RemoteStart';
        }));
        $endedEvents = array_values(array_filter($entries, static function (array $entry): bool {
            if (($entry['action'] ?? null) !== 'TransactionEvent' || ($entry['direction'] ?? null) !== 'outgoing') {
                return false;
            }

            $call = json_decode($entry['message'], true);

            return ($call[3]['eventType'] ?? null) === 'Ended';
        }));
        $database = new PDO('sqlite:' . $databasePath);
        $bootCount = (int) $database->query(
            "SELECT COUNT(*) FROM exchange_log WHERE charger_id = {$chargerId} AND action = 'BootNotification' AND direction = 'outgoing'",
        )->fetchColumn();
        $pendingResetCount = (int) $database->query(
            "SELECT COUNT(*) FROM reset_request WHERE charger_id = {$chargerId}",
        )->fetchColumn();
        unset($database);

        expect($remoteStarted)->toHaveCount(1)
            ->and($endedEvents)->toHaveCount(1)
            ->and($bootCount)->toBe(2, 'The worker restart must not add a BootNotification; only RemoteReset does.')
            ->and($pendingResetCount)->toBe(0);
    } finally {
        if (is_resource($app)) {
            stopProcess($app);
        }
        if (is_resource($worker)) {
            stopProcess($worker);
        }
        stopProcess($mockCsms);
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $resetSentPath, $remoteStartSentPath, $continuePath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');
