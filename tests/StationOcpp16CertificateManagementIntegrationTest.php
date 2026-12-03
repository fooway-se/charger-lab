<?php

declare(strict_types=1);

use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;

it('installs, lists and deletes OCPP 1.6 root certificates and reports an invalid CSMS certificate', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-ocpp16-certificates-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $rootPath = __DIR__ . '/fixtures/csms-test-root.pem';
    $invalidCertificate = 'not-a-certificate';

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
            'MOCK_CSMS_SEND_OCPP16_CERTIFICATE_FLOW' => '1',
            'MOCK_CSMS_OCPP16_ROOT_CERTIFICATE_PATH' => $rootPath,
            'MOCK_CSMS_OCPP16_INVALID_CERTIFICATE' => $invalidCertificate,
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
            'station_identity' => 'Ocpp16CertificateStation',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'OCPP 1.6 Certificate Test Model',
            'serial_number' => 'OCPP16-CERT-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 certificate charger should save.');
        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($chargerPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 certificate charger should boot.');

        $output = waitForProcessOutput($mockCsms, 'OCPP 1.6 GetInstalled after CentralSystem Delete station response:', 8_000);
        $output .= waitForProcessOutput($mockCsms, 'SecurityEventNotification CALL:', 3_000);
        $responses = [];
        foreach ([
            'Install ManufacturerRootCertificate',
            'GetInstalled ManufacturerRootCertificate',
            'Delete ManufacturerRootCertificate',
            'GetInstalled after Manufacturer Delete',
            'Install CentralSystemRootCertificate',
            'GetInstalled CentralSystemRootCertificate',
            'Delete CentralSystemRootCertificate',
            'GetInstalled after CentralSystem Delete',
            'Install invalid CentralSystemRootCertificate',
        ] as $label) {
            preg_match('/OCPP 1\.6 ' . preg_quote($label, '/') . ' station response: (\[[^\r\n]+\])/', $output, $matches);
            $responses[$label] = json_decode($matches[1] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        }

        $database = new PDO('sqlite:' . $databasePath);
        $storedCertificates = $database->query(
            'SELECT certificate_type FROM ocpp_certificate WHERE charger_id = ' . $chargerId . ' ORDER BY certificate_type',
        )->fetchAll(PDO::FETCH_COLUMN);

        expect($responses['Install ManufacturerRootCertificate'][2]['status'] ?? null)->toBe('Accepted')
            ->and($responses['GetInstalled ManufacturerRootCertificate'][2]['status'] ?? null)->toBe('Accepted')
            ->and($responses['GetInstalled ManufacturerRootCertificate'][2]['certificateHashData'] ?? [])->not->toBe([])
            ->and($responses['Delete ManufacturerRootCertificate'][2]['status'] ?? null)->toBe('Accepted')
            ->and($responses['GetInstalled after Manufacturer Delete'][2]['status'] ?? null)->toBe('NotFound')
            ->and($responses['Install CentralSystemRootCertificate'][2]['status'] ?? null)->toBe('Accepted')
            ->and($responses['GetInstalled CentralSystemRootCertificate'][2]['status'] ?? null)->toBe('Accepted')
            ->and($responses['GetInstalled CentralSystemRootCertificate'][2]['certificateHashData'] ?? [])->not->toBe([])
            ->and($responses['Delete CentralSystemRootCertificate'][2]['status'] ?? null)->toBe('Accepted')
            ->and($responses['GetInstalled after CentralSystem Delete'][2]['status'] ?? null)->toBe('NotFound')
            ->and($responses['Install invalid CentralSystemRootCertificate'][2]['status'] ?? null)->toBe('Rejected')
            ->and($storedCertificates)->toBe([])
            ->and($output)->toContain('"type":"InvalidCentralSystemCertificate"');
    } finally {
        foreach ([$app, $worker, $mockCsms] as $process) {
            if (is_resource($process)) {
                stopProcess($process);
            }
        }
        foreach (glob($directory . '/*') ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');
