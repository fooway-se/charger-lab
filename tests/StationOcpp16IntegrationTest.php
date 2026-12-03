<?php

declare(strict_types=1);

use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;
use ChargerEmulator\Storage\Ocpp16AuthorizationCacheRepository;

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
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
            'MOCK_CSMS_SEND_OCPP16_CHANGE_AVAILABILITY' => '1',
            'MOCK_CSMS_SEND_OCPP16_UNLOCK_CONNECTOR' => '1',
            'MOCK_CSMS_SEND_OCPP16_TRIGGER_STATUS' => '1',
            'MOCK_CSMS_SEND_OCPP16_TRIGGER_METER_VALUES' => '1',
            'MOCK_CSMS_SEND_OCPP16_CLEAR_CACHE_AFTER_START' => '1',
            'MOCK_CSMS_SEND_OCPP16_REMOTE_START_AFTER_LOCAL_STOP' => '1',
            'MOCK_CSMS_SEND_OCPP16_REMOTE_STOP_AFTER_REMOTE_START' => '1',
            'MOCK_CSMS_SEND_OCPP16_RESET_AFTER_START_TAG' => 'RESET-16',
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
        $statusCalls = array_values(array_filter($messages, static fn (array $message): bool => ($message[2] ?? null) === 'StatusNotification'));
        $stationStatusCall = array_values(array_filter($statusCalls, static fn (array $message): bool =>
            ($message[3]['connectorId'] ?? null) === 0 && ($message[3]['status'] ?? null) === 'Available'
        ))[0] ?? [];
        $statusCall = array_values(array_filter($statusCalls, static fn (array $message): bool =>
            ($message[3]['connectorId'] ?? null) === 1 && ($message[3]['status'] ?? null) === 'Available'
        ))[0] ?? [];

        expect($bootResponse['result']['status'] ?? null)->toBe('Accepted')
            ->and($charger['protocol_version'] ?? null)->toBe('ocpp1.6')
            ->and($charger['boot_status'] ?? null)->toBe('Accepted')
            ->and($charger['connection_status'] ?? null)->toBe('Connected')
            ->and($bootCall[3]['chargePointVendor'] ?? null)->toBe('Test Vendor')
            ->and($bootCall[3]['chargePointModel'] ?? null)->toBe('OCPP 1.6 Test Model')
            ->and(array_key_exists('chargingStation', $bootCall[3] ?? []))->toBeFalse()
            ->and($stationStatusCall[3]['status'] ?? null)->toBe('Available')
            ->and($statusCall[3]['connectorId'] ?? null)->toBe(1)
            ->and($statusCall[3]['errorCode'] ?? null)->toBe('NoError')
            ->and($statusCall[3]['status'] ?? null)->toBe('Available');

        $availabilityDeadline = microtime(true) + 2;
        do {
            [$availabilityStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
            $availabilityState = is_string($availabilityStateBody) ? json_decode($availabilityStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
            $availabilityEntries = $availabilityState['chargers'][0]['entries'] ?? [];
            $availabilityResponses = array_values(array_filter(array_map(
                static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
                array_values(array_filter($availabilityEntries, static fn (array $entry): bool => $entry['direction'] === 'outgoing' && $entry['action'] === 'ChangeAvailability')),
            ), static fn (array $message): bool => ($message[0] ?? null) === 3));
            $unlockResponses = array_values(array_filter(array_map(
                static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
                array_values(array_filter($availabilityEntries, static fn (array $entry): bool => $entry['direction'] === 'outgoing' && $entry['action'] === 'UnlockConnector')),
            ), static fn (array $message): bool => ($message[0] ?? null) === 3));
            $triggerResponses = array_values(array_filter(array_map(
                static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
                array_values(array_filter($availabilityEntries, static fn (array $entry): bool => $entry['direction'] === 'outgoing' && $entry['action'] === 'TriggerMessage')),
            ), static fn (array $message): bool => ($message[0] ?? null) === 3));
            $statusCallsForTrigger = array_values(array_filter(array_map(
                static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
                array_values(array_filter($availabilityEntries, static fn (array $entry): bool => $entry['direction'] === 'outgoing' && $entry['action'] === 'StatusNotification')),
            ), static fn (array $message): bool => ($message[0] ?? null) === 2));
            $meterCallsForTrigger = array_values(array_filter(array_map(
                static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
                array_values(array_filter($availabilityEntries, static fn (array $entry): bool => $entry['direction'] === 'outgoing' && $entry['action'] === 'MeterValues')),
            ), static fn (array $message): bool => ($message[0] ?? null) === 2));
            if (count($availabilityResponses) >= 2 && count($unlockResponses) >= 1
                && count($triggerResponses) >= 1 && count($statusCallsForTrigger) >= 4
                && count($meterCallsForTrigger) >= 1) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $availabilityDeadline);

        expect(array_column(array_column($availabilityResponses, 2), 'status'))->toBe(['Accepted', 'Accepted']);
        expect($unlockResponses[0][2]['status'] ?? null)->toBe('Unlocked');
        $triggerStatusCall = $statusCallsForTrigger[array_key_last($statusCallsForTrigger)] ?? [];
        expect($triggerResponses[0][2]['status'] ?? null)->toBe('Accepted')
            ->and($triggerStatusCall[3]['connectorId'] ?? null)->toBe(1)
            ->and($triggerStatusCall[3]['status'] ?? null)->toBe('Available')
            ->and(array_key_exists('evseId', $triggerStatusCall[3] ?? []))->toBeFalse()
            ->and(array_key_exists('connectorStatus', $triggerStatusCall[3] ?? []))->toBeFalse();
        expect($meterCallsForTrigger[0][3]['connectorId'] ?? null)->toBe(1)
            ->and(array_key_exists('evseId', $meterCallsForTrigger[0][3] ?? []))->toBeFalse()
            ->and($meterCallsForTrigger[0][3]['meterValue'][0]['sampledValue'][0]['context'] ?? null)->toBe('Trigger');
        $availabilityStatusCalls = array_values(array_filter(array_map(
            static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter($availabilityEntries, static fn (array $entry): bool => $entry['direction'] === 'outgoing' && $entry['action'] === 'StatusNotification')),
        ), static fn (array $message): bool => ($message[0] ?? null) === 2));
        expect(array_column(array_column($availabilityStatusCalls, 3), 'status'))->toContain('Unavailable')->toContain('Available');

        [, $plugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($plugHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 vehicle should plug in.');

        [$authorizeBody, $authorizeHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1, 'rfid_token' => 'OCPP16-TAG'], JSON_THROW_ON_ERROR),
            'application/json',
        );
        $authorizeResponse = is_string($authorizeBody) ? json_decode($authorizeBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect(!str_contains($authorizeHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 CSMS should authorize the RFID tag.')
            ->and($authorizeResponse['result']['idTagInfo']['status'] ?? null)->toBe('Accepted');

        $clearCacheOutput = waitForProcessOutput($mockCsms, 'OCPP 1.6 ClearCache station response:', 4_000);
        $cacheDatabase = Database::connect($databasePath);
        $authorizationCache = new Ocpp16AuthorizationCacheRepository($cacheDatabase);
        expect($clearCacheOutput)->toContain('OCPP 1.6 ClearCache station response:')
            ->and($authorizationCache->find($chargerId, 'OCPP16-TAG'))->toBeNull();
        unset($authorizationCache, $cacheDatabase);

        $settingsDatabase = Database::connect($databasePath);
        $meterSettings = new DeviceModelSettingsRepository($settingsDatabase);
        $meterSettings->set($chargerId, 'TxUpdatedInterval', '1');
        $meterSettings->set($chargerId, 'TxUpdatedMeasurands', 'Energy.Active.Import.Register');
        unset($meterSettings, $settingsDatabase);
        $periodicMeterDeadline = microtime(true) + 2.5;
        do {
            [$meterStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
            $meterState = is_string($meterStateBody) ? json_decode($meterStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
            $meterMessages = array_map(
                static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
                array_values(array_filter($meterState['chargers'][0]['entries'] ?? [], static fn (array $entry): bool => $entry['direction'] === 'outgoing')),
            );
            $periodicMeterCalls = array_values(array_filter($meterMessages, static fn (array $message): bool => ($message[2] ?? null) === 'MeterValues'));
            if (count($periodicMeterCalls) >= 2) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $periodicMeterDeadline);
        expect(count($periodicMeterCalls))->toBeGreaterThanOrEqual(2, 'The OCPP 1.6 transaction should send periodic MeterValues.');

        $settingsDatabase = Database::connect($databasePath);
        $clockSettings = new DeviceModelSettingsRepository($settingsDatabase);
        $clockSettings->set($chargerId, 'Interval', '1');
        $clockSettings->set($chargerId, 'Measurands', 'Energy.Active.Import.Register');
        unset($clockSettings, $settingsDatabase);
        $clockMeterDeadline = microtime(true) + 2.5;
        do {
            [$clockStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
            $clockState = is_string($clockStateBody) ? json_decode($clockStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
            $clockMessages = array_map(
                static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
                array_values(array_filter($clockState['chargers'][0]['entries'] ?? [], static fn (array $entry): bool => $entry['direction'] === 'outgoing')),
            );
            $clockMeterCalls = array_values(array_filter($clockMessages, static fn (array $message): bool =>
                ($message[2] ?? null) === 'MeterValues'
                && ($message[3]['meterValue'][0]['sampledValue'][0]['context'] ?? null) === 'Sample.Clock'
            ));
            if ($clockMeterCalls !== []) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $clockMeterDeadline);
        expect($clockMeterCalls)->not->toBe([], 'OCPP 1.6 should report clock-aligned samples at the configured interval.');

        [, $unplugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/unplug",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($unplugHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 transaction should stop when the vehicle unplugs.');

        $idleClockDeadline = microtime(true) + 2.5;
        do {
            [$idleClockStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
            $idleClockState = is_string($idleClockStateBody) ? json_decode($idleClockStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
            $idleClockMessages = array_map(
                static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
                array_values(array_filter($idleClockState['chargers'][0]['entries'] ?? [], static fn (array $entry): bool => $entry['direction'] === 'outgoing')),
            );
            $idleClockCalls = array_values(array_filter($idleClockMessages, static fn (array $message): bool =>
                ($message[2] ?? null) === 'MeterValues'
                && ($message[3]['connectorId'] ?? null) === 0
                && ($message[3]['meterValue'][0]['sampledValue'][0]['context'] ?? null) === 'Sample.Clock'
            ));
            if ($idleClockCalls !== []) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $idleClockDeadline);
        expect($idleClockCalls)->not->toBe([], 'OCPP 1.6 should report station-level clock-aligned samples while idle.');

        [$completedStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $completedState = is_string($completedStateBody) ? json_decode($completedStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $completedCharger = $completedState['chargers'][0] ?? [];
        $completedMessages = array_map(
            static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter($completedCharger['entries'] ?? [], static fn (array $entry): bool => $entry['direction'] === 'outgoing')),
        );
        $authorizeCall = array_values(array_filter($completedMessages, static fn (array $message): bool => ($message[2] ?? null) === 'Authorize'))[0] ?? [];
        $startTransactionCall = array_values(array_filter($completedMessages, static fn (array $message): bool => ($message[2] ?? null) === 'StartTransaction'))[0] ?? [];
        $meterValuesCall = array_values(array_filter($completedMessages, static fn (array $message): bool =>
            ($message[2] ?? null) === 'MeterValues' && ($message[3]['transactionId'] ?? null) === 1
        ))[0] ?? [];
        $stopTransactionCall = array_values(array_filter($completedMessages, static fn (array $message): bool => ($message[2] ?? null) === 'StopTransaction'))[0] ?? [];

        expect($authorizeCall[3]['idTag'] ?? null)->toBe('OCPP16-TAG')
            ->and(array_key_exists('idToken', $authorizeCall[3] ?? []))->toBeFalse()
            ->and($startTransactionCall[3]['connectorId'] ?? null)->toBe(1)
            ->and($startTransactionCall[3]['idTag'] ?? null)->toBe('OCPP16-TAG')
            ->and($startTransactionCall[3]['meterStart'] ?? null)->toBeInt()
            ->and($meterValuesCall[3]['connectorId'] ?? null)->toBe(1)
            ->and($meterValuesCall[3]['transactionId'] ?? null)->toBe(1)
            ->and($meterValuesCall[3]['meterValue'][0]['sampledValue'][0]['value'] ?? null)->toBeString()
            ->and($stopTransactionCall[3]['transactionId'] ?? null)->toBe(1)
            ->and($stopTransactionCall[3]['meterStop'] ?? null)->toBeInt()
            ->and($completedCharger['outlets'][0]['connector_status'] ?? null)->toBe('Available')
            ->and($completedCharger['outlets'][0]['transaction_id'] ?? null)->toBeNull();

        [$preauthorizeBody, $preauthorizeHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1, 'rfid_token' => 'OCPP16-AUTH-FIRST'], JSON_THROW_ON_ERROR),
            'application/json',
        );
        $preauthorizeResponse = is_string($preauthorizeBody) ? json_decode($preauthorizeBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect(!str_contains($preauthorizeHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 CSMS should authorize before vehicle connection.')
            ->and($preauthorizeResponse['result']['idTagInfo']['status'] ?? null)->toBe('Accepted');

        [, $authorizedPlugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($authorizedPlugHeaders[0] ?? '', '200'))->toBeFalse('The authorized OCPP 1.6 vehicle should start its transaction when it plugs in.');

        $settingsDatabase = Database::connect($databasePath);
        (new DeviceModelSettingsRepository($settingsDatabase))->set($chargerId, 'AuthorizeRemoteTxRequests', 'true');
        unset($settingsDatabase);

        [$localStopBody, $localStopHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1, 'rfid_token' => 'OCPP16-AUTH-FIRST'], JSON_THROW_ON_ERROR),
            'application/json',
        );
        $localStopResponse = is_string($localStopBody) ? json_decode($localStopBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect(!str_contains($localStopHeaders[0] ?? '', '200'))->toBeFalse('The matching RFID should stop the active OCPP 1.6 transaction.')
            ->and($localStopResponse['result']['status'] ?? null)->toBe('Unplugged');

        [$finalStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $finalState = is_string($finalStateBody) ? json_decode($finalStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $finalCharger = $finalState['chargers'][0] ?? [];
        $finalMessages = array_map(
            static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter($finalCharger['entries'] ?? [], static fn (array $entry): bool => $entry['direction'] === 'outgoing')),
        );
        $startCalls = array_values(array_filter($finalMessages, static fn (array $message): bool => ($message[2] ?? null) === 'StartTransaction'));
        $stopCalls = array_values(array_filter($finalMessages, static fn (array $message): bool => ($message[2] ?? null) === 'StopTransaction'));

        expect($startCalls[1][3]['idTag'] ?? null)->toBe('OCPP16-AUTH-FIRST')
            ->and($stopCalls[1][3]['reason'] ?? null)->toBe('Local');

        $remoteStartDeadline = microtime(true) + 2;
        do {
            [$remoteStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
            $remoteState = is_string($remoteStateBody) ? json_decode($remoteStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
            $remoteOutlet = $remoteState['chargers'][0]['outlets'][0] ?? [];
            if (($remoteOutlet['remote_start_pending'] ?? false) === true) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $remoteStartDeadline);

        expect($remoteOutlet['remote_start_pending'] ?? false)->toBeTrue('OCPP 1.6 RemoteStartTransaction should wait for the vehicle to connect.');

        [, $remotePlugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($remotePlugHeaders[0] ?? '', '200'))->toBeFalse('The remotely started OCPP 1.6 vehicle should start a transaction when it plugs in.');

        $remoteStopDeadline = microtime(true) + 2;
        do {
            [$remoteStopStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
            $remoteStopState = is_string($remoteStopStateBody) ? json_decode($remoteStopStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
            $remoteStopCharger = $remoteStopState['chargers'][0] ?? [];
            $remoteStopOutlet = $remoteStopCharger['outlets'][0] ?? [];
            if (($remoteStopOutlet['connector_status'] ?? null) === 'Available'
                && ($remoteStopOutlet['transaction_id'] ?? null) === null) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $remoteStopDeadline);

        $remoteStopMessages = array_map(
            static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter($remoteStopCharger['entries'] ?? [], static fn (array $entry): bool => $entry['direction'] === 'outgoing')),
        );
        $remoteStartCalls = array_values(array_filter($remoteStopMessages, static fn (array $message): bool => ($message[2] ?? null) === 'StartTransaction'));
        $remoteStopCalls = array_values(array_filter($remoteStopMessages, static fn (array $message): bool => ($message[2] ?? null) === 'StopTransaction'));
        $remoteAuthorizeCalls = array_values(array_filter($remoteStopMessages, static fn (array $message): bool =>
            ($message[2] ?? null) === 'Authorize' && ($message[3]['idTag'] ?? null) === 'REMOTE-16'
        ));

        expect($remoteStopOutlet['connector_status'] ?? null)->toBe('Available')
            ->and($remoteStartCalls[2][3]['idTag'] ?? null)->toBe('REMOTE-16')
            ->and(count($remoteAuthorizeCalls))->toBe(1, 'Remote start should authorize first when AuthorizeRemoteTxRequests is true.')
            ->and($remoteStopCalls[2][3]['reason'] ?? null)->toBe('Remote');

        [, $resetPlugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($resetPlugHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 vehicle should plug in before the reset test.');
        [, $resetAuthorizeHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1, 'rfid_token' => 'RESET-16'], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($resetAuthorizeHeaders[0] ?? '', '200'))->toBeFalse('The OCPP 1.6 CSMS should authorize the vehicle before reset.');

        $resetDeadline = microtime(true) + 3;
        do {
            [$resetStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
            $resetState = is_string($resetStateBody) ? json_decode($resetStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
            $resetCharger = $resetState['chargers'][0] ?? [];
            $resetMessages = array_map(
                static fn (array $entry): array => json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR),
                array_values(array_filter($resetCharger['entries'] ?? [], static fn (array $entry): bool => $entry['direction'] === 'outgoing')),
            );
            $resetStopCalls = array_values(array_filter($resetMessages, static fn (array $message): bool => ($message[2] ?? null) === 'StopTransaction'));
            if (count($resetStopCalls) >= 4) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $resetDeadline);

        expect($resetStopCalls[3][3]['reason'] ?? null)->toBe('HardReset')
            ->and(array_filter($resetMessages, static fn (array $message): bool => ($message[2] ?? null) === 'TransactionEvent'))->toBe([]);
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
