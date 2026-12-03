<?php

declare(strict_types=1);

use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;

it('reports InvalidCentralSystemCertificate after rejecting a CSMS certificate and reconnecting', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-ocpp16-invalid-csms-certificate-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $trustedCertificatePath = $directory . '/trusted-csms.pem';
    $untrustedCertificatePath = $directory . '/untrusted-csms.pem';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $stationIdentity = 'Ocpp16InvalidCsmsCertificateStation';
    $csmsPassword = 'ocpp16-invalid-certificate-secret';
    $trustedMock = null;
    $untrustedMock = null;
    $recoveredMock = null;
    $worker = null;
    $app = null;

    $createCertificate = static function (string $commonName): array {
        $privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        expect(!is_object($privateKey))->toBeFalse('Could not generate the local TLS test key.');
        $request = openssl_csr_new(['commonName' => $commonName], $privateKey);
        $certificate = openssl_csr_sign($request, null, $privateKey, 1);
        expect(!is_object($certificate))->toBeFalse('Could not generate the local TLS test certificate.');
        openssl_x509_export($certificate, $certificatePem);
        openssl_pkey_export($privateKey, $privateKeyPem);

        return [$certificatePem, $privateKeyPem . $certificatePem];
    };
    [$trustedCertificatePem, $trustedKeyAndCertificate] = $createCertificate('localhost');
    [, $untrustedKeyAndCertificate] = $createCertificate('untrusted.example');
    file_put_contents($trustedCertificatePath, $trustedKeyAndCertificate);
    file_put_contents($untrustedCertificatePath, $untrustedKeyAndCertificate);

    try {
        $trustedMock = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_TLS_CERTIFICATE' => $trustedCertificatePath,
            'MOCK_CSMS_BASIC_AUTH_STATION' => $stationIdentity,
            'MOCK_CSMS_BASIC_AUTH_PASSWORD' => $csmsPassword,
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        ]);
        $trustedReady = waitForProcessOutput($trustedMock, 'Mock CSMS listening', 4_000);
        expect($trustedReady)->toContain('Mock CSMS listening');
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
            json_encode(['tls_server_name' => 'localhost', 'tls_ca_certificate' => $trustedCertificatePem], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($tlsSettingsHeaders[0] ?? '', '200') || !is_string($tlsSettingsBody))
            ->toBeFalse('The trusted test CA should save.');

        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargerId = (int) ($state['chargers'][0]['id'] ?? 0);
        $chargerPayload = [
            'charger_id' => $chargerId,
            'protocol_version' => 'ocpp1.6',
            'uses_default_csms' => false,
            'station_identity' => $stationIdentity,
            'csms_password' => $csmsPassword,
            'csms_url' => "wss://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'OCPP 1.6 Invalid CSMS Certificate Test Model',
            'serial_number' => 'OCPP16-CERT-INVALID-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 certificate test charger should save.');

        $settings = new DeviceModelSettingsRepository(Database::connect($databasePath));
        $settings->set($chargerId, 'RetryBackOffWaitMinimum', '1');
        $settings->set($chargerId, 'RetryBackOffRandomRange', '0');

        [$bootBody, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($bootHeaders[0] ?? '', '200'))
            ->toBeFalse('The trusted CSMS should accept the initial boot. '
                . (is_string($bootBody) ? $bootBody : '') . ' '
                . drainProcessOutput($trustedMock));
        waitForBootStatus($appPort, $chargerId, 'Accepted', 5_000);

        stopProcess($trustedMock);
        $trustedMock = null;
        $untrustedMock = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_TLS_CERTIFICATE' => $untrustedCertificatePath,
            'MOCK_CSMS_BASIC_AUTH_STATION' => $stationIdentity,
            'MOCK_CSMS_BASIC_AUTH_PASSWORD' => $csmsPassword,
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        ]);
        $untrustedReady = waitForProcessOutput($untrustedMock, 'Mock CSMS listening', 4_000);
        expect($untrustedReady)->toContain('Mock CSMS listening');

        $database = new PDO('sqlite:' . $databasePath);
        $tlsFailure = '';
        $deadline = microtime(true) + 6;
        do {
            $messages = $database->query(
                "SELECT message FROM exchange_log WHERE charger_id = {$chargerId} ORDER BY id DESC LIMIT 20",
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($messages as $message) {
                if (str_contains((string) $message, 'invalid TLS server certificate')) {
                    $tlsFailure = (string) $message;
                    break 2;
                }
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        expect($tlsFailure)->toContain('invalid TLS server certificate');

        stopProcess($untrustedMock);
        $untrustedMock = null;
        $recoveredMock = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_TLS_CERTIFICATE' => $trustedCertificatePath,
            'MOCK_CSMS_BASIC_AUTH_STATION' => $stationIdentity,
            'MOCK_CSMS_BASIC_AUTH_PASSWORD' => $csmsPassword,
            'MOCK_CSMS_BASIC_AUTH_PASSWORD_NEXT' => $csmsPassword,
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        ]);
        $eventOutput = waitForProcessOutput($recoveredMock, 'InvalidCentralSystemCertificate', 8_000);
        expect($eventOutput)
            ->toContain('SecurityEventNotification CALL:')
            ->toContain('"type":"InvalidCentralSystemCertificate"');
    } finally {
        foreach ([$app, $worker, $trustedMock, $untrustedMock, $recoveredMock] as $process) {
            if (is_resource($process)) {
                stopProcess($process);
            }
        }
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $trustedCertificatePath, $untrustedCertificatePath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');
