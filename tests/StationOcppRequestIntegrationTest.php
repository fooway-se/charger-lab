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

it('reports idle EVSEs unavailable while a station-wide change is scheduled for an active transaction', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-station-availability-active-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_CALL' => '1',
        'MOCK_CSMS_SEND_REMOTE_START' => '1',
        'MOCK_CSMS_SEND_CHANGE_AFTER_REMOTE_START' => '1',
        'MOCK_CSMS_CHANGE_AVAILABILITY_STATION' => '1',
        'MOCK_CSMS_REMOTE_STOP_BEFORE_PLUG' => '1',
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
        $configuration = [
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'StationAvailabilityActiveCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Test Model',
            'serial_number' => 'STATION-AVAILABILITY-001',
            'outlet_count' => 2,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');
        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The test charger should boot.');

        $availabilityOutput = waitForProcessOutput($mockCsms, 'RemoteStop TransactionEvent: ', 10_000);
        [$finalStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $finalState = is_string($finalStateBody) ? json_decode($finalStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $outlets = $finalState['chargers'][0]['outlets'] ?? [];
        $database = new PDO('sqlite:' . $databasePath);
        $messageRows = $database->query(
            "SELECT id, action, message FROM exchange_log WHERE charger_id = {$chargerId} AND direction = 'outgoing' ORDER BY id",
        )->fetchAll(PDO::FETCH_ASSOC);
        $idleEvseStatusId = null;
        $endedTransactionId = null;
        foreach ($messageRows as $messageRow) {
            $call = json_decode($messageRow['message'], true, flags: JSON_THROW_ON_ERROR);
            if ($messageRow['action'] === 'StatusNotification'
                && ($call[3]['connectorStatus'] ?? null) === 'Unavailable'
                && ($call[3]['evseId'] ?? null) === 2
                && ($call[3]['connectorId'] ?? null) === 1) {
                $idleEvseStatusId = (int) $messageRow['id'];
            }
            if ($messageRow['action'] === 'TransactionEvent'
                && ($call[3]['eventType'] ?? null) === 'Ended') {
                $endedTransactionId = (int) $messageRow['id'];
            }
        }
        unset($database);

        expect($availabilityOutput)->toContain('ChangeAvailability station response: ')
            ->toContain('"status":"Scheduled"')
            ->and($idleEvseStatusId)->toBeInt()
            ->and($endedTransactionId)->toBeInt()
            ->and($idleEvseStatusId)->toBeLessThan($endedTransactionId)
            ->and($outlets[0]['connector_status'] ?? null)->toBe('Unavailable')
            ->and($outlets[1]['connector_status'] ?? null)->toBe('Unavailable');
    } finally {
        foreach ([$worker, $app, $mockCsms] as $process) {
            if (is_resource($process)) {
                stopProcess($process);
            }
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

it('applies CSMS ChangeAvailability and reports the connector status', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-change-availability-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $availabilitySentPath = $directory . '/availability-sent';
    $resetSentPath = $directory . '/reset-sent';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_CHANGE_AVAILABILITY' => '1',
        'MOCK_CSMS_CHANGE_AVAILABILITY_SENT_PATH' => $availabilitySentPath,
        'MOCK_CSMS_RESET_AFTER_CHANGE_AVAILABILITY' => '1',
        'MOCK_CSMS_RESET_AFTER_CHANGE_SENT_PATH' => $resetSentPath,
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
            'station_identity' => 'AvailabilityIntegrationCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Availability Test Model',
            'serial_number' => 'AVAIL-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');

        [$bootBody, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        $bootCsmsOutput = drainProcessOutput($mockCsms);
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The test charger should complete BootNotification: ' . (string) $bootBody . ' CSMS: ' . $bootCsmsOutput);
        $csmsOutput = (string) ($GLOBALS['capturedMockCsmsOutput'] ?? '');
        if (!str_contains($csmsOutput, 'ChangeAvailability status notification: ')) {
            $csmsOutput .= waitForProcessOutput($mockCsms, 'ChangeAvailability status notification: ', 3_000);
        }

        expect($csmsOutput)->toContain('ChangeAvailability station response: ')
            ->toContain('"status":"Accepted"')
            ->toContain('"connectorStatus":"Unavailable"');

        [$updatedStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $updatedState = is_string($updatedStateBody) ? json_decode($updatedStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect($updatedState['chargers'][0]['outlets'][0]['connector_status'] ?? null)->toBe('Unavailable');

        $resetOutput = (string) ($GLOBALS['capturedMockCsmsOutput'] ?? '');
        if (!str_contains($resetOutput, 'Reset station response: ')) {
            $resetOutput .= waitForProcessOutput($mockCsms, 'Reset station response: ', 5_000);
        }
        expect($resetOutput)->toContain('"status":"Accepted"');
        if (!str_contains($resetOutput, '"reason":"RemoteReset"')) {
            $resetOutput .= waitForProcessOutput($mockCsms, '"reason":"RemoteReset"', 5_000);
        }
        $rebootStatusReported = false;
        $rebootStatuses = [];
        $secondBoot = [];
        $bootRows = [];
        $deadline = microtime(true) + 5;
        do {
            $database = new PDO('sqlite:' . $databasePath);
            $bootRows = $database->query(
                "SELECT id, message FROM exchange_log WHERE charger_id = {$chargerId} AND action = 'BootNotification' AND direction = 'outgoing' ORDER BY id",
            )->fetchAll(PDO::FETCH_ASSOC);
            if (count($bootRows) >= 2) {
                $secondBoot = json_decode($bootRows[1]['message'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
                $postRebootStatuses = $database->prepare(
                    "SELECT message FROM exchange_log WHERE charger_id = :charger_id AND action = 'StatusNotification' AND direction = 'outgoing' AND id > :boot_id ORDER BY id",
                );
                $postRebootStatuses->execute(['charger_id' => $chargerId, 'boot_id' => (int) $bootRows[1]['id']]);
                $rebootStatuses = array_map(
                    static fn (string $message): array => json_decode($message, true, flags: JSON_THROW_ON_ERROR),
                    $postRebootStatuses->fetchAll(PDO::FETCH_COLUMN),
                );
                $rebootStatusReported = array_any($rebootStatuses, static fn (array $call): bool =>
                    ($call[3]['connectorStatus'] ?? null) === 'Unavailable'
                    && ($call[3]['evseId'] ?? null) === 1
                    && ($call[3]['connectorId'] ?? null) === 1);
            }
            unset($database);
            if (!$rebootStatusReported) {
                usleep(20_000);
            }
        } while (!$rebootStatusReported && microtime(true) < $deadline);
        [$rebootedStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $rebootedState = is_string($rebootedStateBody) ? json_decode($rebootedStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect($resetOutput)->toContain('RemoteReset')
            ->and($rebootStatusReported)->toBeTrue()
            ->and(count($bootRows))->toBe(2)
            ->and($secondBoot[3]['reason'] ?? null)->toBe('RemoteReset')
            ->and($rebootedState['chargers'][0]['outlets'][0]['connector_status'] ?? null)->toBe('Unavailable');

        [, $plugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($plugHeaders[0] ?? '', '409'))->toBeFalse('An inoperative outlet must reject a simulated vehicle connection.');
    } finally {
        if ($app !== null) {
            stopProcess($app);
        }
        if ($worker !== null) {
            stopProcess($worker);
        }
        stopProcess($mockCsms);
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $availabilitySentPath, $resetSentPath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');

it('answers TriggerMessage for every connector and sends each current StatusNotification', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-trigger-message-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_TRIGGER_MESSAGE' => '1',
        'MOCK_CSMS_TRIGGER_EXPECTED_STATUSES' => '2',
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
            'station_identity' => 'TriggerMessageCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Trigger Message Test Model',
            'serial_number' => 'TRIGGER-001',
            'outlet_count' => 2,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');

        [$bootBody, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        $bootCsmsOutput = drainProcessOutput($mockCsms);
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The test charger should complete BootNotification: ' . (string) $bootBody . ' CSMS: ' . $bootCsmsOutput);
        $csmsOutput = (string) ($GLOBALS['capturedMockCsmsOutput'] ?? '');
        if (!str_contains($csmsOutput, '"evseId":2,"connectorId":1')) {
            waitForProcessOutput($mockCsms, '"evseId":2,"connectorId":1', 3_000);
            usleep(50_000);
            $csmsOutput = (string) ($GLOBALS['capturedMockCsmsOutput'] ?? '') . drainProcessOutput($mockCsms);
        }
        expect($csmsOutput)->toContain('TriggerMessage CSMS call: [2,"mock-csms-trigger-message-')
            ->toContain('TriggerMessage station response: [3,"mock-csms-trigger-message-')
            ->toContain('"status":"Accepted"')
            ->toContain('"requestedMessage":"StatusNotification"')
            ->toContain('"evseId":1,"connectorId":1')
            ->toContain('"evseId":2,"connectorId":1');

        $triggerResponsePosition = strpos($csmsOutput, 'TriggerMessage station response:');
        $firstTriggeredStatusPosition = strpos($csmsOutput, 'TriggerMessage status notification:');
        expect($triggerResponsePosition)->toBeInt()
            ->and($firstTriggeredStatusPosition)->toBeInt()
            ->and($triggerResponsePosition)->toBeLessThan($firstTriggeredStatusPosition, 'The TriggerMessage response must be sent before the requested StatusNotification calls.');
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
})->group('integration');

it('sends Heartbeat after accepting a TriggerMessage and ignores its irrelevant EVSE', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-trigger-heartbeat-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_TRIGGER_MESSAGE' => '1',
        'MOCK_CSMS_TRIGGER_MESSAGE' => 'Heartbeat',
        'MOCK_CSMS_TRIGGER_EXPECTED_STATUSES' => '1',
        'MOCK_CSMS_INITIAL_STATUS_COUNT' => '2',
        'MOCK_CSMS_TRIGGER_INCLUDE_EVSE' => '1',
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
            'station_identity' => 'TriggerHeartbeatCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Trigger Heartbeat Test Model',
            'serial_number' => 'TRIGGER-HB-001',
            'outlet_count' => 2,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');

        [$bootBody, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        $bootCsmsOutput = drainProcessOutput($mockCsms);
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The test charger should complete BootNotification: ' . (string) $bootBody . ' CSMS: ' . $bootCsmsOutput);
        $csmsOutput = (string) ($GLOBALS['capturedMockCsmsOutput'] ?? '');
        if (!str_contains($csmsOutput, 'TriggerMessage Heartbeat: ')) {
            $csmsOutput .= waitForProcessOutput($mockCsms, 'TriggerMessage Heartbeat: ', 3_000);
        }

        expect($csmsOutput)->toContain('TriggerMessage CSMS call: [2,"mock-csms-trigger-message-')
            ->toContain('"requestedMessage":"Heartbeat"')
            ->toContain('"evse":{"id":99}')
            ->toContain('TriggerMessage station response: [3,"mock-csms-trigger-message-')
            ->toContain('"status":"Accepted"')
            ->toContain('TriggerMessage Heartbeat: [2,')
            ->toContain(',"Heartbeat",{}]');

        $triggerResponsePosition = strpos($csmsOutput, 'TriggerMessage station response:');
        $heartbeatPosition = strpos($csmsOutput, 'TriggerMessage Heartbeat:');
        expect($triggerResponsePosition)->toBeInt()
            ->and($heartbeatPosition)->toBeInt()
            ->and($triggerResponsePosition)->toBeLessThan($heartbeatPosition, 'The TriggerMessage response must precede the triggered Heartbeat.');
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
})->group('integration');

it('sends current MeterValues for every EVSE after accepting a TriggerMessage', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-trigger-meter-values-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_TRIGGER_MESSAGE' => '1',
        'MOCK_CSMS_TRIGGER_MESSAGE' => 'MeterValues',
        'MOCK_CSMS_TRIGGER_EXPECTED_METER_VALUES' => '2',
        'MOCK_CSMS_TRIGGER_EXPECTED_STATUSES' => '2',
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
            'station_identity' => 'TriggerMeterValuesCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Trigger Meter Values Test Model',
            'serial_number' => 'TRIGGER-MV-001',
            'outlet_count' => 2,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');

        [$bootBody, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        $bootCsmsOutput = drainProcessOutput($mockCsms);
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The test charger should complete BootNotification: ' . (string) $bootBody . ' CSMS: ' . $bootCsmsOutput);
        $csmsOutput = (string) ($GLOBALS['capturedMockCsmsOutput'] ?? '');
        if (!str_contains($csmsOutput, ',"MeterValues",{"evseId":2,"meterValue":')) {
            $csmsOutput .= waitForProcessOutput($mockCsms, ',"MeterValues",{"evseId":2,"meterValue":', 3_000);
        }

        expect($csmsOutput)->toContain('"requestedMessage":"MeterValues"')
            ->toContain('TriggerMessage station response: [3,"mock-csms-trigger-message-')
            ->toContain('"status":"Accepted"')
            ->toContain('TriggerMessage MeterValues: [2,')
            ->toContain(',"MeterValues",{"evseId":1,"meterValue":[{"timestamp":')
            ->toContain('"context":"Trigger","measurand":"Energy.Active.Import.Register"')
            ->toContain(',"MeterValues",{"evseId":2,"meterValue":[{"timestamp":');

        $triggerResponsePosition = strpos($csmsOutput, 'TriggerMessage station response:');
        $firstMeterValuesPosition = strpos($csmsOutput, 'TriggerMessage MeterValues:');
        expect($triggerResponsePosition)->toBeInt()
            ->and($firstMeterValuesPosition)->toBeInt()
            ->and($triggerResponsePosition)->toBeLessThan($firstMeterValuesPosition, 'The TriggerMessage response must precede requested MeterValues calls.');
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
})->group('integration');

it('sends clock-aligned MeterValues at the configured UTC interval boundaries', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-clock-aligned-meter-values-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
    ]);
    $worker = null;
    $app = null;

    try {
        waitUntilAvailable($mockCsmsPort);
        $database = Database::connect($databasePath);
        (new ChargerRepository($database))->all();
        $chargerId = (int) $database->query('SELECT id FROM charger ORDER BY id LIMIT 1')->fetchColumn();
        $settings = new DeviceModelSettingsRepository($database);
        $settings->set($chargerId, 'Interval', '1');
        $settings->set($chargerId, 'Measurands', 'Energy.Active.Import.Register');
        expect($settings->getInteger($chargerId, 'Interval', 0, 1))->toBe(1)
            ->and($settings->get($chargerId, 'Measurands'))->toBe('Energy.Active.Import.Register');
        unset($database, $settings);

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
            'station_identity' => 'ClockAlignedMeterValuesCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Clock Aligned Meter Values Test Model',
            'serial_number' => 'CLOCK-MV-001',
            'outlet_count' => 2,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');

        [$bootBody, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The test charger should complete BootNotification: ' . (string) $bootBody);
        $meterValueCall = waitForClockAlignedMeterValues($appPort, $chargerId, 1, 4_000);
        $meterValuePayload = is_array($meterValueCall) && is_array($meterValueCall[3] ?? null) ? $meterValueCall[3] : [];
        $meterValue = $meterValuePayload['meterValue'][0] ?? [];
        $sampledValue = $meterValue['sampledValue'][0] ?? [];
        $sampleTimestamp = is_string($meterValue['timestamp'] ?? null) ? strtotime($meterValue['timestamp']) : false;

        expect($meterValueCall[2] ?? null)->toBe('MeterValues')
            ->and($meterValuePayload['evseId'] ?? null)->toBe(1)
            ->and($sampleTimestamp)->toBeInt()
            ->and($sampledValue['context'] ?? null)->toBe('Sample.Clock')
            ->and($sampledValue['measurand'] ?? null)->toBe('Energy.Active.Import.Register')
            ->and($sampledValue['unitOfMeasure']['unit'] ?? null)->toBe('Wh')
            ->and($sampledValue['value'] ?? null)->toBeInt();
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
})->group('integration');

it('sends clock-aligned transaction samples as MeterValueClock events', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-clock-transaction-meter-values-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
    ]);
    $worker = null;
    $app = null;

    try {
        waitUntilAvailable($mockCsmsPort);
        $database = Database::connect($databasePath);
        (new ChargerRepository($database))->all();
        $chargerId = (int) $database->query('SELECT id FROM charger ORDER BY id LIMIT 1')->fetchColumn();
        $settings = new DeviceModelSettingsRepository($database);
        $settings->set($chargerId, 'Interval', '1');
        $settings->set($chargerId, 'Measurands', 'Energy.Active.Import.Register');
        $settings->set($chargerId, 'AlignedTxEndedInterval', '1');
        $settings->set($chargerId, 'AlignedTxEndedMeasurands', 'Energy.Active.Import.Register');
        $settings->set($chargerId, 'TxEndedInterval', '0');
        $settings->set($chargerId, 'TxEndedMeasurands', '');
        expect($settings->getInteger($chargerId, 'Interval', 0, 1))->toBe(1)
            ->and($settings->get($chargerId, 'Measurands'))->toBe('Energy.Active.Import.Register');
        unset($database, $settings);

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
            'station_identity' => 'ClockAlignedTransactionCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Clock Aligned Transaction Test Model',
            'serial_number' => 'CLOCK-TX-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');

        [, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The test charger should boot before starting a transaction.');
        [, $plugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($plugHeaders[0] ?? '', '200'))->toBeFalse('The vehicle should plug in before authorization.');
        [, $authorizeHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            json_encode(['charger_id' => $chargerId, 'rfid_token' => 'CLOCK-TOKEN', 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($authorizeHeaders[0] ?? '', '200'))->toBeFalse('The vehicle token should be authorized.');

        $transactionEvent = waitForTransactionEventTriggerReason($appPort, $chargerId, 'MeterValueClock', 5_000);
        $payload = is_array($transactionEvent) && is_array($transactionEvent[3] ?? null) ? $transactionEvent[3] : [];
        $meterValue = $payload['meterValue'][0] ?? [];
        $sampledValue = $meterValue['sampledValue'][0] ?? [];

        expect($transactionEvent[2] ?? null)->toBe('TransactionEvent')
            ->and($payload['eventType'] ?? null)->toBe('Updated')
            ->and($payload['triggerReason'] ?? null)->toBe('MeterValueClock')
            ->and($payload['evse'] ?? null)->toBe(['id' => 1, 'connectorId' => 1])
            ->and($payload['transactionInfo']['transactionId'] ?? null)->toBeString()
            ->and($sampledValue['context'] ?? null)->toBe('Sample.Clock')
            ->and($sampledValue['measurand'] ?? null)->toBe('Energy.Active.Import.Register');

        $sampleDeadline = microtime(true) + 5;
        $storedSamples = [];
        do {
            $sampleDatabase = new PDO('sqlite:' . $databasePath);
            $sampleQuery = $sampleDatabase->prepare(
                'SELECT meter_end_samples FROM outlet_session WHERE charger_id = :charger_id AND evse_id = 1 AND connector_id = 1',
            );
            $sampleQuery->execute(['charger_id' => $chargerId]);
            $storedSamples = json_decode((string) $sampleQuery->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
            unset($sampleDatabase);
            if (count($storedSamples) >= 2) {
                break;
            }
            usleep(50_000);
        } while (microtime(true) < $sampleDeadline);

        [$unplugBody, $unplugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/unplug",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        [$endedStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $endedState = is_string($endedStateBody) ? json_decode($endedStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $endedCalls = array_values(array_filter(
            $endedState['chargers'][0]['entries'] ?? [],
            static function (array $entry): bool {
                if (($entry['action'] ?? null) !== 'TransactionEvent' || ($entry['direction'] ?? null) !== 'outgoing') {
                    return false;
                }

                $call = json_decode($entry['message'], true);

                return ($call[3]['eventType'] ?? null) === 'Ended'
                    && ($call[3]['evse']['id'] ?? null) === 1;
            },
        ));
        $endedCall = $endedCalls[0] ?? [];
        $endedPayload = json_decode($endedCall['message'] ?? 'null', true);
        $endedSamples = $endedPayload[3]['meterValue'] ?? [];
        $endedSampleTimes = array_map(
            static fn (array $meterValue): int|false => strtotime($meterValue['timestamp'] ?? ''),
            $endedSamples,
        );
        expect(count($storedSamples))->toBeGreaterThanOrEqual(2)
            ->and(!str_contains($unplugHeaders[0] ?? '', '200'))->toBeFalse('The test vehicle should be able to unplug after meter sampling.')
            ->and(($endedPayload[3]['eventType'] ?? null))->toBe('Ended')
            ->and(count($endedSamples))->toBeGreaterThanOrEqual(2)
            ->and($endedSamples[0]['sampledValue'][0]['context'] ?? null)->toBe('Sample.Clock')
            ->and($endedSamples[1]['sampledValue'][0]['context'] ?? null)->toBe('Sample.Clock')
            ->and($endedSampleTimes[1] - $endedSampleTimes[0])->toBe(1);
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
})->group('integration');

it('sends a current sequenced TransactionEvent after accepting its trigger', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-trigger-transaction-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
        'PATH' => (string) getenv('PATH'),
        'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        'MOCK_CSMS_SEND_TRIGGER_TRANSACTION_EVENT' => '1',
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
            'station_identity' => 'TriggerTransactionCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Trigger Transaction Test Model',
            'serial_number' => 'TRIGGER-TX-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');

        [$bootBody, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The test charger should complete BootNotification: ' . (string) $bootBody);
        drainProcessOutput($mockCsms);

        [$plugBody, $plugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($plugHeaders[0] ?? '', '200'))->toBeFalse('The simulated vehicle should start a transaction: ' . (string) $plugBody);
        $csmsOutput = (string) ($GLOBALS['capturedMockCsmsOutput'] ?? '');
        if (!str_contains($csmsOutput, 'TriggerMessage transaction event: ')) {
            $csmsOutput .= waitForProcessOutput($mockCsms, 'TriggerMessage transaction event: ', 3_000);
        }

        expect($csmsOutput)->toContain('"requestedMessage":"TransactionEvent"')
            ->toContain('TriggerMessage station response: [3,"mock-csms-trigger-transaction-event-')
            ->toContain('"status":"Accepted"')
            ->toContain('TriggerMessage transaction event: [2,');

        $triggerResponsePosition = strpos($csmsOutput, 'TriggerMessage station response:');
        $triggeredEventPosition = strpos($csmsOutput, 'TriggerMessage transaction event:');
        expect($triggerResponsePosition)->toBeInt()
            ->and($triggeredEventPosition)->toBeInt()
            ->and($triggerResponsePosition)->toBeLessThan($triggeredEventPosition, 'The TriggerMessage response must precede the TransactionEvent.');

        $triggerEventLineStart = strpos($csmsOutput, 'TriggerMessage transaction event: [');
        $triggerEventFrameText = substr($csmsOutput, $triggerEventLineStart + strlen('TriggerMessage transaction event: '));
        $triggerEventFrame = json_decode(strtok($triggerEventFrameText, "\n"), true, flags: JSON_THROW_ON_ERROR);
        $triggerEvent = $triggerEventFrame[3] ?? [];
        $startedState = is_string($plugBody) ? json_decode($plugBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $transactionId = $startedState['result']['transactionId'] ?? null;
        expect($triggerEventFrame[2] ?? null)->toBe('TransactionEvent')
            ->and($triggerEvent['eventType'] ?? null)->toBe('Updated')
            ->and($triggerEvent['triggerReason'] ?? null)->toBe('Trigger')
            ->and($triggerEvent['seqNo'] ?? null)->toBe(1)
            ->and($triggerEvent['transactionInfo']['transactionId'] ?? null)->toBe($transactionId)
            ->and($triggerEvent['transactionInfo']['chargingState'] ?? null)->toBe('EVConnected')
            ->and($triggerEvent['evse'] ?? null)->toBe(['id' => 1, 'connectorId' => 1])
            ->and($triggerEvent['meterValue'][0]['sampledValue'][0]['context'] ?? null)->toBe('Trigger');

        $database = new PDO('sqlite:' . $databasePath);
        $sessionSequence = (int) $database->query(
            "SELECT seq_no FROM outlet_session WHERE charger_id = {$chargerId} AND evse_id = 1 AND connector_id = 1",
        )->fetchColumn();
        $deliveredStatus = $database->query(
            "SELECT status FROM transaction_event_outbox WHERE charger_id = {$chargerId} AND transaction_id = "
                . $database->quote((string) $transactionId) . ' AND seq_no = 1',
        )->fetchColumn();
        expect($sessionSequence)->toBe(1)
            ->and($deliveredStatus)->toBe('delivered');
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
})->group('integration');

