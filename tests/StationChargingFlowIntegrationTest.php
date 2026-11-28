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

it('exposes EV-side and EVSE-side suspension and cold-boot controls for CSMS testing', function (): void {
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-manual-test-controls-' . bin2hex(random_bytes(6));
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
        $chargerId = (int) ($state['chargers'][0]['id'] ?? 0);
        $chargerPayload = json_encode([
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'ManualTestControlsCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Manual Test Controls Model',
            'serial_number' => 'MANUAL-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');

        [, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The CSMS should accept the initial boot.');

        [, $plugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($plugHeaders[0] ?? '', '200'))->toBeFalse('The virtual EV should connect before charging is suspended.');

        [, $authorizeHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1, 'rfid_token' => 'SUSPEND-EV-TAG'], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($authorizeHeaders[0] ?? '', '200'))->toBeFalse('The test CSMS should authorize the virtual EV.');

        [$secondTagBody, $secondTagHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1, 'rfid_token' => 'SUSPEND-EV-TAG-2'], JSON_THROW_ON_ERROR),
            'application/json',
        );
        $secondTag = is_string($secondTagBody) ? json_decode($secondTagBody, true) : [];
        expect(!str_contains($secondTagHeaders[0] ?? '', '200'))->toBeFalse('The test bench should accept a second distinct IdToken.')
            ->and($secondTag['result']['idTokenInfo']['status'] ?? null)->toBe('Accepted');

        foreach (['SuspendedEV', 'Charging', 'SuspendedEVSE', 'Charging'] as $chargingState) {
            [$body, $headers] = request(
                "http://127.0.0.1:{$appPort}/api/outlet/charging-state",
                'POST',
                json_encode([
                    'charger_id' => $chargerId,
                    'outlet_number' => 1,
                    'charging_state' => $chargingState,
                ], JSON_THROW_ON_ERROR),
                'application/json',
            );
            $response = is_string($body) ? json_decode($body, true) : [];
            expect(!str_contains($headers[0] ?? '', '200'))->toBeFalse("The test bench should apply {$chargingState}.")
                ->and($response['result']['chargingState'] ?? null)->toBe($chargingState);
            if ($chargingState !== 'Charging') {
                [$suspendedBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
                $suspendedState = is_string($suspendedBody) ? json_decode($suspendedBody, true, flags: JSON_THROW_ON_ERROR) : [];
                $suspendedOutlet = $suspendedState['chargers'][0]['outlets'][0] ?? [];
                expect($suspendedOutlet['is_charging'] ?? true)->toBeFalse()
                    ->and($suspendedOutlet['suspended_by'] ?? null)->toBe($chargingState === 'SuspendedEV' ? 'EV' : 'EVSE');
            }
        }

        [$chargingBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $chargingState = is_string($chargingBody) ? json_decode($chargingBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $transactionEvents = array_values(array_filter(
            $chargingState['chargers'][0]['entries'] ?? [],
            static fn (array $entry): bool => ($entry['action'] ?? null) === 'TransactionEvent'
                && ($entry['direction'] ?? null) === 'outgoing'
                && (($call = json_decode($entry['message'], true)) !== null)
                && (($call[3]['triggerReason'] ?? null) === 'ChargingStateChanged'),
        ));
        $reportedChargingStates = array_map(
            static fn (array $entry): ?string => json_decode($entry['message'], true)[3]['transactionInfo']['chargingState'] ?? null,
            $transactionEvents,
        );
        expect($chargingState['chargers'][0]['outlets'][0]['is_charging'] ?? false)->toBeTrue()
            ->and($chargingState['chargers'][0]['outlets'][0]['suspended_by'] ?? null)->toBeNull()
            ->and(array_slice($reportedChargingStates, -4))->toBe(['SuspendedEV', 'Charging', 'SuspendedEVSE', 'Charging']);

        [, $coldBootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/cold-boot",
            'POST',
            json_encode(['charger_id' => $chargerId], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect(!str_contains($coldBootHeaders[0] ?? '', '200'))->toBeFalse('The test bench should allow a cold boot.');

        $deadline = microtime(true) + 6;
        $powerUpBoots = 0;
        do {
            [$rebootedBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
            $rebootedState = is_string($rebootedBody) ? json_decode($rebootedBody, true, flags: JSON_THROW_ON_ERROR) : [];
            $powerUpBoots = count(array_filter(
                $rebootedState['chargers'][0]['entries'] ?? [],
                static function (array $entry): bool {
                    if (($entry['action'] ?? null) !== 'BootNotification' || ($entry['direction'] ?? null) !== 'outgoing') {
                        return false;
                    }
                    $call = json_decode($entry['message'], true);

                    return ($call[3]['reason'] ?? null) === 'PowerUp';
                },
            ));
            if ($powerUpBoots >= 2 && ($rebootedState['chargers'][0]['boot_status'] ?? null) === 'Accepted') {
                break;
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        expect($powerUpBoots)->toBeGreaterThanOrEqual(2, 'A cold boot should reconnect and send another PowerUp BootNotification.')
            ->and($rebootedState['chargers'][0]['outlets'][0]['connector_status'] ?? null)->toBe('Occupied')
            ->and($rebootedState['chargers'][0]['outlets'][0]['transaction_id'] ?? null)->toBe($chargingState['chargers'][0]['outlets'][0]['transaction_id'] ?? null)
            ->and($rebootedState['chargers'][0]['outlets'][0]['is_charging'] ?? false)->toBeTrue();

        $ui = file_get_contents(__DIR__ . '/../public/index.html');
        $script = file_get_contents(__DIR__ . '/../public/app.js');
        expect(!is_string($ui) || !is_string($script)
            || !str_contains($ui, 'Cold boot')
            || !str_contains($script, 'suspend-ev')
            || !str_contains($script, 'suspend-evse')
            || !str_contains($script, 'resume-charging'))->toBeFalse('The UI should expose cold boot and both suspension controls.');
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

it('suspends energy on a rejected TransactionEvent idToken when StopTxOnInvalidId is false', function (): void {
    $result = runInvalidTransactionEventIdTokenScenario(false);
    $event = $result['deauthorization_event'] ?? [];

    expect($result['authorize_status'])->toContain('200')
        ->and($result['connection_status'])->toBe('Connected')
        ->and($result['outlet']['connector_status'] ?? null)->toBe('Occupied')
        ->and($result['outlet_session'])->toHaveKey('id_token')
        ->and($result['outlet_session']['id_token'])->toBeNull()
        ->and($result['outlet']['suspended_by'] ?? null)->toBe('EVSE')
        ->and($result['outlet']['is_charging'] ?? true)->toBeFalse()
        ->and($event[3]['eventType'] ?? null)->toBe('Updated')
        ->and($event[3]['triggerReason'] ?? null)->toBe('ChargingStateChanged')
        ->and($event[3]['transactionInfo']['chargingState'] ?? null)->toBe('SuspendedEVSE');
})->group('integration');

it('reports Deauthorized and keeps the transaction EVConnected when StopTxOnInvalidId is true', function (): void {
    $result = runInvalidTransactionEventIdTokenScenario(true);
    $event = $result['deauthorization_event'] ?? [];

    expect($result['authorize_status'])->toContain('200')
        ->and($result['connection_status'])->toBe('Connected')
        ->and($result['outlet']['connector_status'] ?? null)->toBe('Occupied')
        ->and($result['outlet_session'])->toHaveKey('id_token')
        ->and($result['outlet_session']['id_token'])->toBeNull()
        ->and($result['outlet']['suspended_by'] ?? null)->toBe('EVSE')
        ->and($result['outlet']['is_charging'] ?? true)->toBeFalse()
        ->and($event[3]['eventType'] ?? null)->toBe('Updated')
        ->and($event[3]['triggerReason'] ?? null)->toBe('Deauthorized')
        ->and($event[3]['transactionInfo']['chargingState'] ?? null)->toBe('EVConnected');
})->group('integration');

it('starts an authorization-first transaction and only charges after the vehicle plugs in', function (): void {
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-auth-first-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = null;
    $app = null;
    $worker = null;

    try {
        $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
        ]);
        waitUntilAvailable($mockCsmsPort);

        $app = startProcess([PHP_BINARY, '-S', "127.0.0.1:{$appPort}", '-t', __DIR__ . '/../public', __DIR__ . '/../public/router.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        waitUntilAvailable($appPort);
        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $charger = $state['chargers'][0] ?? [];
        $chargerId = (int) ($charger['id'] ?? 0);
        expect($chargerId)->toBeGreaterThan(0);

        $configuration = [
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'AuthorizationFirstTest',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => $charger['vendor_name'],
            'model' => $charger['model'],
            'serial_number' => $charger['serial_number'],
            'outlet_count' => 2,
            'outlet_topology' => 'independent',
        ];
        [, $configurationHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect($configurationHeaders[0] ?? '')->toContain('200');

        $worker = startProcess([PHP_BINARY, __DIR__ . '/../bin/station-worker.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect($bootHeaders[0] ?? '')->toContain('200');
        waitForBootStatus($appPort, $chargerId, 'Accepted', 8_000);

        $database = new PDO('sqlite:' . $databasePath);
        (new ChargerEmulator\Storage\DeviceModelSettingsRepository($database))->set($chargerId, 'EVConnectionTimeOut', '3');
        unset($database);

        $authorizePayload = json_encode([
            ...$configuration,
            'rfid_token' => 'PREPLUG-TAG',
            'outlet_number' => 1,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [$authorizeBody, $authorizeHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            $authorizePayload,
            'application/json',
        );
        $authorizeResponse = is_string($authorizeBody) ? json_decode($authorizeBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect($authorizeHeaders[0] ?? '')->toContain('200')
            ->and($authorizeResponse['result']['idTokenInfo']['status'] ?? null)->toBe('Accepted');

        [$pendingBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $pendingState = is_string($pendingBody) ? json_decode($pendingBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $pendingOutlet = $pendingState['chargers'][0]['outlets'][0] ?? [];
        expect($pendingOutlet['connector_status'] ?? null)->toBe('Available')
            ->and($pendingOutlet['authorization_pending'] ?? false)->toBeTrue()
            ->and($pendingOutlet['is_charging'] ?? true)->toBeFalse();
        $authorizationStartedEvents = array_values(array_filter(
            $pendingState['chargers'][0]['entries'] ?? [],
            static function (array $entry): bool {
                if (($entry['action'] ?? null) !== 'TransactionEvent' || ($entry['direction'] ?? null) !== 'outgoing') {
                    return false;
                }
                $call = json_decode($entry['message'], true);

                return ($call[3]['evse']['id'] ?? null) === 1
                    && ($call[3]['eventType'] ?? null) === 'Started';
            },
        ));
        $authorizationStarted = json_decode($authorizationStartedEvents[0]['message'] ?? 'null', true);
        $startedPower = null;
        foreach ($authorizationStarted[3]['meterValue'][0]['sampledValue'] ?? [] as $sample) {
            if (($sample['measurand'] ?? null) === 'Power.Active.Import') {
                $startedPower = $sample['value'] ?? null;
            }
        }
        expect(count($authorizationStartedEvents))->toBe(1)
            ->and($authorizationStarted[3]['triggerReason'] ?? null)->toBe('Authorized')
            ->and($authorizationStarted[3]['idToken']['idToken'] ?? null)->toBe('PREPLUG-TAG')
            ->and($startedPower)->toBe(0);

        [$plugBody, $plugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        $plugResponse = is_string($plugBody) ? json_decode($plugBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect($plugHeaders[0] ?? '')->toContain('200')
            ->and($plugResponse['result']['status'] ?? null)->toBe('PluggedIn');

        [$chargingBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $chargingState = is_string($chargingBody) ? json_decode($chargingBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargingOutlet = $chargingState['chargers'][0]['outlets'][0] ?? [];
        $authorizationFirstUpdates = array_values(array_filter(
            $chargingState['chargers'][0]['entries'] ?? [],
            static function (array $entry): bool {
                if (($entry['action'] ?? null) !== 'TransactionEvent' || ($entry['direction'] ?? null) !== 'outgoing') {
                    return false;
                }
                $call = json_decode($entry['message'], true);

                return ($call[3]['evse']['id'] ?? null) === 1
                    && ($call[3]['eventType'] ?? null) === 'Updated';
            },
        ));
        $authorizationFirstCharging = json_decode($authorizationFirstUpdates[0]['message'] ?? 'null', true);
        $statusCountBeforeTimeout = count(array_filter(
            $chargingState['chargers'][0]['entries'] ?? [],
            static fn (array $entry): bool => ($entry['action'] ?? null) === 'StatusNotification'
                && ($entry['direction'] ?? null) === 'outgoing',
        ));
        expect($chargingOutlet['connector_status'] ?? null)->toBe('Occupied')
            ->and($chargingOutlet['authorization_pending'] ?? true)->toBeFalse()
            ->and($chargingOutlet['is_charging'] ?? false)->toBeTrue()
            ->and(count($authorizationFirstUpdates))->toBe(1)
            ->and($authorizationFirstCharging[3]['triggerReason'] ?? null)->toBe('ChargingStateChanged')
            ->and($authorizationFirstCharging[3]['seqNo'] ?? null)->toBe(1)
            ->and($authorizationFirstCharging[3]['transactionInfo']['chargingState'] ?? null)->toBe('Charging');

        $secondAuthorizePayload = json_encode([
            ...$configuration,
            'rfid_token' => 'TIMEOUT-TAG',
            'outlet_number' => 2,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [$timeoutAuthorizeBody, $timeoutAuthorizeHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            $secondAuthorizePayload,
            'application/json',
        );
        $timeoutAuthorizeResponse = is_string($timeoutAuthorizeBody) ? json_decode($timeoutAuthorizeBody, true, flags: JSON_THROW_ON_ERROR) : [];
        expect($timeoutAuthorizeHeaders[0] ?? '')->toContain('200')
            ->and($timeoutAuthorizeResponse['result']['idTokenInfo']['status'] ?? null)->toBe('Accepted');

        $deadline = microtime(true) + 6;
        do {
            [$timeoutStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
            $timeoutState = is_string($timeoutStateBody) ? json_decode($timeoutStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
            $timeoutOutlet = $timeoutState['chargers'][0]['outlets'][1] ?? [];
            if (($timeoutOutlet['authorization_pending'] ?? false) === false
                && ($timeoutOutlet['transaction_id'] ?? null) === null) {
                break;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        $entries = $timeoutState['chargers'][0]['entries'] ?? [];
        $events = array_values(array_filter($entries, static function (array $entry): bool {
            if (($entry['action'] ?? null) !== 'TransactionEvent' || ($entry['direction'] ?? null) !== 'outgoing') {
                return false;
            }
            $call = json_decode($entry['message'], true);

            return ($call[3]['evse']['id'] ?? null) === 2;
        }));
        $started = json_decode($events[0]['message'] ?? 'null', true);
        $ended = json_decode($events[array_key_last($events)]['message'] ?? 'null', true);
        $statusCountAfterTimeout = count(array_filter(
            $entries,
            static fn (array $entry): bool => ($entry['action'] ?? null) === 'StatusNotification'
                && ($entry['direction'] ?? null) === 'outgoing',
        ));
        expect($timeoutOutlet['transaction_id'] ?? null)->toBeNull()
            ->and($started[3]['eventType'] ?? null)->toBe('Started')
            ->and($started[3]['triggerReason'] ?? null)->toBe('Authorized')
            ->and($started[3]['idToken']['idToken'] ?? null)->toBe('TIMEOUT-TAG')
            ->and($ended[3]['eventType'] ?? null)->toBe('Ended')
            ->and($ended[3]['triggerReason'] ?? null)->toBe('EVConnectTimeout')
            ->and($ended[3]['transactionInfo']['stoppedReason'] ?? null)->toBe('Timeout')
            ->and($statusCountAfterTimeout)->toBe($statusCountBeforeTimeout);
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

it('retrieves diagnostics and security logs, retries failed uploads, cancels superseded requests and handles customer information', function (): void {
    $GLOBALS['testProcesses'] = [];
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $directory = sys_get_temp_dir() . '/charger-diagnostics-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $uploadRequestsPath = $directory . '/uploads.ndjson';
    $uploadPort = findOpenPort();
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $uploadServer = startProcess([PHP_BINARY, '-S', "127.0.0.1:{$uploadPort}", __DIR__ . '/fixtures/log-upload-server.php'], [
        'PATH' => (string) getenv('PATH'),
        'LOG_UPLOAD_REQUESTS_PATH' => $uploadRequestsPath,
    ]);
    $mockCsms = null;
    $app = null;
    $worker = null;

    try {
        waitUntilAvailable($uploadPort);
        $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
            'MOCK_CSMS_SEND_DIAGNOSTICS_FLOW' => '1',
            'MOCK_CSMS_LOG_UPLOAD_URL' => "http://127.0.0.1:{$uploadPort}",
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
        $chargerId = (int) ($state['chargers'][0]['id'] ?? 0);
        expect($chargerId)->toBeGreaterThan(0);
        $chargerPayload = json_encode([
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'DiagnosticsIntegrationCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Diagnostics Test Model',
            'serial_number' => 'DIAGNOSTICS-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [, $saveHeaders] = request("http://127.0.0.1:{$appPort}/api/charger", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The diagnostics test charger should save before booting.');
        [$bootBody, $bootHeaders] = request("http://127.0.0.1:{$appPort}/api/boot", 'POST', $chargerPayload, 'application/json');
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The diagnostics test charger should complete BootNotification: ' . (string) $bootBody);

        $output = waitForProcessOutput($mockCsms, 'Diagnostics flow complete', 30_000);
        $output .= drainProcessOutput($mockCsms);
        $output = ($GLOBALS['capturedMockCsmsOutput'] ?? '') . $output;

        expect($output)->toContain('CustomData SetVariables station response: ')
            ->toContain('"attributeStatus":"Accepted"')
            ->toContain('CustomData GetVariables station response: ')
            ->toContain('"attributeValue":"200"')
            ->toContain('GetLog station response: ')
            ->toContain('"status":"AcceptedCanceled"')
            ->toContain('LogStatusNotification CALL: ')
            ->toContain('CustomerInformation station response: ')
            ->toContain('NotifyCustomerInformation CALL: ');

        preg_match_all('/LogStatusNotification CALL: (\[[^\r\n]+\])/', $output, $logStatusMatches);
        $logStatuses = array_map(static fn (string $call): array => json_decode($call, true, flags: JSON_THROW_ON_ERROR)[3] ?? [], $logStatusMatches[1] ?? []);
        expect(array_any($logStatuses, static fn (array $status): bool => ($status['requestId'] ?? null) === 251 && ($status['status'] ?? null) === 'UploadFailure'))
            ->toBeTrue()
            ->and(array_any($logStatuses, static fn (array $status): bool => ($status['requestId'] ?? null) === 252 && ($status['status'] ?? null) === 'Uploaded'))
            ->toBeTrue()
            ->and(array_any($logStatuses, static fn (array $status): bool => ($status['requestId'] ?? null) === 253 && ($status['status'] ?? null) === 'AcceptedCanceled'))
            ->toBeTrue()
            ->and(array_any($logStatuses, static fn (array $status): bool => ($status['requestId'] ?? null) === 254 && ($status['status'] ?? null) === 'Uploaded'))
            ->toBeTrue();

        preg_match_all('/NotifyCustomerInformation CALL: (\[[^\r\n]+\])/', $output, $customerMatches);
        $customerNotifications = array_map(static fn (string $call): array => json_decode($call, true, flags: JSON_THROW_ON_ERROR)[3] ?? [], $customerMatches[1] ?? []);
        $customerDataByRequest = [];
        foreach ($customerNotifications as $notification) {
            $customerDataByRequest[$notification['requestId'] ?? -1] = $notification['data'] ?? null;
        }
        expect($customerDataByRequest[270] ?? null)->toContain('diagnostics-rfid')
            ->and($customerDataByRequest[271] ?? null)->toBe('')
            ->and($customerDataByRequest[272] ?? null)->toContain('diagnostics-rfid')
            ->and(array_key_exists(273, $customerDataByRequest))->toBeFalse()
            ->and($customerDataByRequest[274] ?? null)->toBe('')
            ->and($customerDataByRequest[275] ?? null)->toBe('');

        $uploadLines = is_file($uploadRequestsPath) ? file($uploadRequestsPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        $uploads = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $uploadLines);
        $failedUploads = array_values(array_filter($uploads, static fn (array $upload): bool => str_contains($upload['path'] ?? '', 'diagnostics-251.log')));
        $successUpload = array_values(array_filter($uploads, static fn (array $upload): bool => str_contains($upload['path'] ?? '', 'diagnostics-250.log')));
        $securityUpload = array_values(array_filter($uploads, static fn (array $upload): bool => str_contains($upload['path'] ?? '', 'security-252.log')));
        $secondUpload = array_values(array_filter($uploads, static fn (array $upload): bool => str_contains($upload['path'] ?? '', 'diagnostics-254.log')));
        expect($failedUploads)->toHaveCount(4)
            ->and($successUpload)->toHaveCount(1)
            ->and($securityUpload)->toHaveCount(1)
            ->and($secondUpload)->toHaveCount(1)
            ->and($successUpload[0]['method'] ?? null)->toBe('POST')
            ->and($successUpload[0]['headers']['Content-Type'] ?? null)->toBe('application/octet-stream')
            ->and($successUpload[0]['body'] ?? '')->toContain('BootNotification')
            ->not->toContain('diagnostics-rfid')
            ->and($securityUpload[0]['body'] ?? '')->toContain('SecurityEventNotification')
            ->not->toContain('TransactionEvent');
    } finally {
        if (is_resource($worker)) {
            stopProcess($worker);
        }
        if (is_resource($mockCsms)) {
            stopProcess($mockCsms);
        }
        stopProcess($uploadServer);
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $uploadRequestsPath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
})->group('integration');

it('answers GetTransactionStatus before replaying queued transaction events after reconnect', function (): void {
    $GLOBALS['testProcesses'] = [];
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $directory = sys_get_temp_dir() . '/charger-reconnect-transaction-status-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $connectionCountPath = $directory . '/csms-connections';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $stationIdentity = 'ReconnectStatusCharger';
    $transactionId = 'reconnect-status-transaction';
    $mockCsms = null;
    $app = null;
    $worker = null;

    try {
        $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_CONNECTION_COUNT_PATH' => $connectionCountPath,
            'MOCK_CSMS_STATUS_ON_RECONNECT' => '1',
            'MOCK_CSMS_STATUS_STATION_IDENTITY' => $stationIdentity,
            'MOCK_CSMS_STATUS_TRANSACTION_ID' => $transactionId,
            'MOCK_CSMS_TRANSACTION_EVENT_CALLERROR_COUNT' => '1',
        ]);
        waitUntilAvailable($mockCsmsPort);

        $app = startProcess([PHP_BINARY, '-S', "127.0.0.1:{$appPort}", '-t', __DIR__ . '/../public', __DIR__ . '/../public/router.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        waitUntilAvailable($appPort);
        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $charger = $state['chargers'][0] ?? [];
        $chargerId = (int) ($charger['id'] ?? 0);
        expect($chargerId)->toBeGreaterThan(0);

        $worker = startProcess([PHP_BINARY, __DIR__ . '/../bin/station-worker.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        waitUntilDatabaseReady($databasePath);
        $configuration = [
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => $stationIdentity,
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Test Model',
            'serial_number' => 'RECONNECT-STATUS-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The test charger should save before booting.');
        [$bootBody, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($bootHeaders[0] ?? '', '200') || !is_string($bootBody))->toBeFalse('The test charger should boot.');
        waitForBootStatus($appPort, $chargerId, 'Accepted', 5_000);

        stopProcess($worker);
        $worker = null;
        $database = Database::connect($databasePath);
        (new DeviceModelSettingsRepository($database))->set($chargerId, 'RetryBackOffWaitMinimum', '1');
        $outbox = new TransactionEventOutboxRepository($database);
        $outbox->enqueue($chargerId, [
            'eventType' => 'Updated',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'MeterValuePeriodic',
            'seqNo' => 1,
            'meterValue' => [[
                'timestamp' => gmdate(DATE_ATOM),
                'sampledValue' => [['value' => 100, 'context' => 'Sample.Periodic', 'measurand' => 'Energy.Active.Import.Register']],
            ]],
            'transactionInfo' => ['transactionId' => $transactionId, 'chargingState' => 'Charging'],
            'evse' => ['id' => 1, 'connectorId' => 1],
        ]);
        $outbox->markPendingOffline($chargerId);
        unset($database, $outbox);

        $worker = startProcess([PHP_BINARY, __DIR__ . '/../bin/station-worker.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        $statusOutput = waitForProcessOutput($mockCsms, 'Reconnect GetTransactionStatus station response: ', 8_000);
        if (!str_contains($statusOutput, 'Reconnect TransactionEvent: ')) {
            $statusOutput .= waitForProcessOutput($mockCsms, 'Reconnect TransactionEvent: ', 3_000);
        }
        $statusResponsePosition = strpos($statusOutput, 'Reconnect GetTransactionStatus station response: ');
        $transactionEventPosition = strpos($statusOutput, 'Reconnect TransactionEvent: ');
        expect($statusOutput)->toContain('"ongoingIndicator":false,"messagesInQueue":true')
            ->and($statusOutput)->toContain('"offline":true')
            ->and($statusOutput)->toContain($transactionId)
            ->and($statusResponsePosition)->toBeInt()
            ->and($transactionEventPosition)->toBeInt()
            ->and($statusResponsePosition)->toBeLessThan($transactionEventPosition);

        $database = Database::connect($databasePath);
        $retrySettings = new DeviceModelSettingsRepository($database);
        $retrySettings->set($chargerId, 'MessageAttemptsTransactionEvent', '3');
        $retrySettings->set($chargerId, 'MessageAttemptIntervalTransactionEvent', '0');
        $retryTransactionId = 'callerror-retry-transaction';
        (new TransactionEventOutboxRepository($database))->enqueue($chargerId, [
            'eventType' => 'Started',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'CablePluggedIn',
            'seqNo' => 0,
            'transactionInfo' => ['transactionId' => $retryTransactionId, 'chargingState' => 'EVConnected'],
            'evse' => ['id' => 1, 'connectorId' => 1],
        ]);
        unset($database);

        $callErrorOutput = waitForProcessOutput($mockCsms, 'TransactionEvent CALLERROR: ', 5_000);
        $deadline = microtime(true) + 5;
        do {
            $database = new PDO('sqlite:' . $databasePath);
            $retryRow = $database->prepare('SELECT status, attempt_count FROM transaction_event_outbox WHERE transaction_id = :transaction_id');
            $retryRow->execute(['transaction_id' => $retryTransactionId]);
            $retryState = $retryRow->fetch(PDO::FETCH_ASSOC);
            if (($retryState['status'] ?? null) === 'delivered') {
                break;
            }
            unset($database);
            usleep(20_000);
        } while (microtime(true) < $deadline);
        $retryMessages = $database->prepare("SELECT message FROM exchange_log WHERE charger_id = :charger_id AND action = 'TransactionEvent' AND direction = 'outgoing'");
        $retryMessages->execute(['charger_id' => $chargerId]);
        $retryUniqueIds = [];
        foreach ($retryMessages->fetchAll(PDO::FETCH_COLUMN) as $messageJson) {
            $message = json_decode($messageJson, true, flags: JSON_THROW_ON_ERROR);
            if (($message[3]['transactionInfo']['transactionId'] ?? null) === $retryTransactionId) {
                $retryUniqueIds[] = $message[1] ?? null;
            }
        }
        unset($database);

        expect($callErrorOutput)->toContain($retryTransactionId)
            ->and($retryState['status'] ?? null)->toBe('delivered')
            ->and($retryState['attempt_count'] ?? null)->toBe(1)
            ->and($retryUniqueIds)->toHaveCount(2)
            ->and($retryUniqueIds[0])->toBe($retryUniqueIds[1])
            ->and((int) file_get_contents($connectionCountPath))->toBe(2);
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

it('ends an unconnected remote-start transaction with EVConnectTimeout', function (): void {
    $GLOBALS['testProcesses'] = [];
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $directory = sys_get_temp_dir() . '/charger-remote-start-timeout-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = null;
    $app = null;
    $worker = null;

    try {
        $mockCsms = startProcess([PHP_BINARY, __DIR__ . '/../bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_SEND_CALL' => '1',
            'MOCK_CSMS_SEND_REMOTE_START' => '1',
            'MOCK_CSMS_EXPECT_REMOTE_START_TIMEOUT' => '1',
            'MOCK_CSMS_SEND_REJECTED_REMOTE_STOP' => '1',
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
        ]);
        waitUntilAvailable($mockCsmsPort);

        $app = startProcess([PHP_BINARY, '-S', "127.0.0.1:{$appPort}", '-t', __DIR__ . '/../public', __DIR__ . '/../public/router.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        waitUntilAvailable($appPort);
        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargerId = (int) ($state['chargers'][0]['id'] ?? 0);
        expect($chargerId)->toBeGreaterThan(0);

        $worker = startProcess([PHP_BINARY, __DIR__ . '/../bin/station-worker.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        waitUntilDatabaseReady($databasePath);
        (new DeviceModelSettingsRepository(Database::connect($databasePath)))
            ->set($chargerId, 'EVConnectionTimeOut', '1');
        $configuration = [
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'RemoteStartTimeoutCharger',
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Test Model',
            'serial_number' => 'REMOTE-START-TIMEOUT-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($saveHeaders[0] ?? '', '200'))->toBeFalse('The charger configuration should save before booting.');
        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect(!str_contains($bootHeaders[0] ?? '', '200'))->toBeFalse('The charger should boot before remote start.');

        $timeoutOutput = waitForProcessOutput($mockCsms, 'RemoteStart timeout TransactionEvent: ', 8_000);
        preg_match('/RemoteStart timeout TransactionEvent: (\[[^\r\n]+\])/', $timeoutOutput, $matches);
        $event = json_decode($matches[1] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        expect($timeoutOutput)->toContain('Rejected RemoteStop station response: ')
            ->and($timeoutOutput)->toContain('"status":"Rejected"')
            ->and($event[2] ?? null)->toBe('TransactionEvent')
            ->and($event[3]['eventType'] ?? null)->toBe('Ended')
            ->and($event[3]['triggerReason'] ?? null)->toBe('EVConnectTimeout')
            ->and($event[3]['transactionInfo']['stoppedReason'] ?? null)->toBe('Timeout');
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

it('reports every connector after an offline period exceeds OfflineThreshold', function (): void {
    $result = runOfflineStatusScenario('1', '3', 2);

    expect($result['status_count'])->toBe(2)
        ->and(array_column($result['statuses'], 'connectorStatus'))->toBe(['Available', 'Available'])
        ->and($result['queued_events_follow_status'])->toBeTrue()
        ->and($result['queued_events_marked_offline'])->toBeTrue()
        ->and($result['connection_status'])->toBe('Connected');
})->group('integration');

it('reports only changed connectors after a shorter offline period', function (): void {
    $result = runOfflineStatusScenario('10', '1', 1);

    expect($result['status_count'])->toBe(1)
        ->and($result['statuses'][0]['connectorStatus'] ?? null)->toBe('Available')
        ->and($result['statuses'][0]['evseId'] ?? null)->toBe(1)
        ->and($result['statuses'][0]['connectorId'] ?? null)->toBe(1)
        ->and($result['queued_events_follow_status'])->toBeTrue()
        ->and($result['queued_events_marked_offline'])->toBeTrue()
        ->and($result['connection_status'])->toBe('Connected');
})->group('integration');

