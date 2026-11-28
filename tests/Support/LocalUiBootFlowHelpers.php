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

function findOpenPort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
    expect(!is_resource($server))->toBeFalse('Could not reserve an integration-test port.');
    $address = stream_socket_get_name($server, false);
    fclose($server);
    expect(!is_string($address) || !str_contains($address, ':'))->toBeFalse('Could not determine the integration-test port.');

    return (int) substr(strrchr($address, ':'), 1);
}

function signFirmwareRsaPss(string $message, OpenSSLAsymmetricKey $privateKey): string
{
    $directory = sys_get_temp_dir() . '/firmware-pss-sign-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700, true);
    $messagePath = $directory . '/message.bin';
    $keyPath = $directory . '/private-key.pem';
    $signaturePath = $directory . '/signature.bin';
    openssl_pkey_export($privateKey, $privateKeyPem);
    file_put_contents($messagePath, $message);
    file_put_contents($keyPath, $privateKeyPem);
    chmod($keyPath, 0600);

    try {
        $pipes = [];
        $process = proc_open([
            'openssl', 'dgst', '-sha256', '-sign', $keyPath,
            '-sigopt', 'rsa_padding_mode:pss',
            '-sigopt', 'rsa_pss_saltlen:digest',
            '-out', $signaturePath, $messagePath,
        ], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start OpenSSL to create a firmware test signature.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new RuntimeException('Could not create a firmware test signature: ' . $stdout . $stderr);
        }
        $signature = file_get_contents($signaturePath);
        if (!is_string($signature)) {
            throw new RuntimeException('Could not read the firmware test signature.');
        }

        return $signature;
    } finally {
        foreach ([$messagePath, $keyPath, $signaturePath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
}

function startProcess(array $command, array $environment)
{
    $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $environment);
    expect(!is_resource($process))->toBeFalse('Could not start an integration-test process.');
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $GLOBALS['testProcesses'][] = [$process, $pipes];

    return $process;
}

function waitUntilAvailable(int $port): void
{
    $deadline = microtime(true) + 4;
    while (microtime(true) < $deadline) {
        set_error_handler(static fn (): bool => true);
        try {
            $stream = stream_socket_client("tcp://127.0.0.1:{$port}", $errorNumber, $errorMessage, 0.1);
        } finally {
            restore_error_handler();
        }

        if (is_resource($stream)) {
            fclose($stream);
            return;
        }
        usleep(20_000);
    }

    throw new RuntimeException("Service on port {$port} did not start.");
}

function waitUntilDatabaseReady(string $databasePath): void
{
    $deadline = microtime(true) + 4;
    while (microtime(true) < $deadline) {
        if (is_file($databasePath)) {
            try {
                $database = new PDO('sqlite:' . $databasePath);
                $ready = $database->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'ocpp_command'")->fetchColumn();
                if ($ready !== false) {
                    return;
                }
            } catch (Throwable) {
            }
        }

        usleep(20_000);
    }

    throw new RuntimeException('The station session worker did not initialize its command queue.');
}

function waitForProcessOutput($process, string $expected, int $timeoutMilliseconds): string
{
    $deadline = microtime(true) + ($timeoutMilliseconds / 1000);
    $output = '';
    while (microtime(true) < $deadline) {
        foreach ($GLOBALS['testProcesses'] as [$candidate, $pipes]) {
            if ($candidate === $process) {
                $output .= stream_get_contents($pipes[1]);
                break;
            }
        }
        if (str_contains($output, $expected)) {
            $GLOBALS['capturedMockCsmsOutput'] = ($GLOBALS['capturedMockCsmsOutput'] ?? '') . $output;

            return $output;
        }

        usleep(20_000);
    }

    $GLOBALS['capturedMockCsmsOutput'] = ($GLOBALS['capturedMockCsmsOutput'] ?? '') . $output;

    return $output;
}

function drainProcessOutput($process): string
{
    foreach ($GLOBALS['testProcesses'] as [$candidate, $pipes]) {
        if ($candidate !== $process) {
            continue;
        }

        $output = stream_get_contents($pipes[1]);
        if (is_string($output) && $output !== '') {
            $GLOBALS['capturedMockCsmsOutput'] = ($GLOBALS['capturedMockCsmsOutput'] ?? '') . $output;

            return $output;
        }

        return '';
    }

    return '';
}

function waitForBootStatus(int $appPort, int $chargerId, string $status, int $timeoutMilliseconds): void
{
    $deadline = microtime(true) + ($timeoutMilliseconds / 1000);
    while (microtime(true) < $deadline) {
        [$body] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($body) ? json_decode($body, true, flags: JSON_THROW_ON_ERROR) : [];
        foreach ($state['chargers'] ?? [] as $charger) {
            if ((int) ($charger['id'] ?? 0) === $chargerId && ($charger['boot_status'] ?? null) === $status) {
                return;
            }
        }

        usleep(100_000);
    }

    throw new RuntimeException("The station did not reach BootNotification status {$status}.");
}

function waitForMeterValuePeriodic(int $appPort, int $chargerId, int $evseId, int $timeoutMilliseconds): ?array
{
    $deadline = microtime(true) + ($timeoutMilliseconds / 1000);
    while (microtime(true) < $deadline) {
        [$body] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($body) ? json_decode($body, true, flags: JSON_THROW_ON_ERROR) : [];
        foreach ($state['chargers'] ?? [] as $charger) {
            if ((int) ($charger['id'] ?? 0) !== $chargerId) {
                continue;
            }

            foreach ($charger['entries'] ?? [] as $entry) {
                if (($entry['action'] ?? null) !== 'TransactionEvent' || ($entry['direction'] ?? null) !== 'outgoing') {
                    continue;
                }

                $call = json_decode($entry['message'], true);
                if (($call[3]['triggerReason'] ?? null) === 'MeterValuePeriodic'
                    && ($call[3]['evse']['id'] ?? null) === $evseId) {
                    return $call[3];
                }
            }
        }

        usleep(20_000);
    }

    return null;
}

function waitForTransactionEventTriggerReason(
    int $appPort,
    int $chargerId,
    string $triggerReason,
    int $timeoutMilliseconds,
): ?array {
    $deadline = microtime(true) + ($timeoutMilliseconds / 1000);
    while (microtime(true) < $deadline) {
        [$body] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($body) ? json_decode($body, true, flags: JSON_THROW_ON_ERROR) : [];
        foreach ($state['chargers'] ?? [] as $charger) {
            if ((int) ($charger['id'] ?? 0) !== $chargerId) {
                continue;
            }

            foreach ($charger['entries'] ?? [] as $entry) {
                if (($entry['action'] ?? null) !== 'TransactionEvent' || ($entry['direction'] ?? null) !== 'outgoing') {
                    continue;
                }

                $call = json_decode($entry['message'], true);
                if (($call[3]['triggerReason'] ?? null) === $triggerReason) {
                    return $call;
                }
            }
        }

        usleep(20_000);
    }

    return null;
}

function waitForClockAlignedMeterValues(int $appPort, int $chargerId, int $evseId, int $timeoutMilliseconds): ?array
{
    $deadline = microtime(true) + ($timeoutMilliseconds / 1000);
    while (microtime(true) < $deadline) {
        [$body] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($body) ? json_decode($body, true, flags: JSON_THROW_ON_ERROR) : [];
        foreach ($state['chargers'] ?? [] as $charger) {
            if ((int) ($charger['id'] ?? 0) !== $chargerId) {
                continue;
            }

            foreach ($charger['entries'] ?? [] as $entry) {
                if (($entry['action'] ?? null) !== 'MeterValues' || ($entry['direction'] ?? null) !== 'outgoing') {
                    continue;
                }

                $call = json_decode($entry['message'], true);
                $payload = $call[3] ?? [];
                $sampledValues = $payload['meterValue'][0]['sampledValue'] ?? [];
                if (($payload['evseId'] ?? null) === $evseId
                    && array_any($sampledValues, static fn (array $sample): bool => ($sample['context'] ?? null) === 'Sample.Clock')) {
                    return $call;
                }
            }
        }

        usleep(20_000);
    }

    return null;
}

function waitForHeartbeat(int $appPort, int $chargerId, int $timeoutMilliseconds): array
{
    $deadline = microtime(true) + ($timeoutMilliseconds / 1000);
    do {
        [$body] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($body) ? json_decode($body, true, flags: JSON_THROW_ON_ERROR) : [];
        foreach ($state['chargers'] ?? [] as $charger) {
            if ((int) ($charger['id'] ?? 0) === $chargerId) {
                $heartbeats = array_values(array_filter(
                    $charger['entries'] ?? [],
                    static fn (array $entry): bool => ($entry['action'] ?? null) === 'Heartbeat',
                ));
                if (count($heartbeats) >= 2) {
                    return $heartbeats;
                }
            }
        }

        usleep(100_000);
    } while (microtime(true) < $deadline);

    return [];
}

function request(string $url, string $method = 'GET', string $content = '', string $contentType = 'application/x-www-form-urlencoded'): array
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => 'Content-Type: ' . $contentType,
        'content' => $content,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 5,
    ]]);
    $body = file_get_contents($url, false, $context);

    return [$body, $http_response_header ?? []];
}

function stopProcess($process): void
{
    foreach ($GLOBALS['testProcesses'] ?? [] as [$candidate, $pipes]) {
        if ($candidate === $process) {
            proc_terminate($candidate);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($candidate);
        }
    }
}

function runInvalidTransactionEventIdTokenScenario(bool $stopTxOnInvalidId): array
{
    $GLOBALS['capturedMockCsmsOutput'] = '';
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-invalid-idtoken-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = null;
    $app = null;
    $worker = null;

    try {
        $mockCsms = startProcess([PHP_BINARY, dirname(__DIR__, 2) . '/bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_HEARTBEAT_INTERVAL' => '30',
            'MOCK_CSMS_TRANSACTION_EVENT_ID_TOKEN_STATUS' => 'Invalid',
        ]);
        waitUntilAvailable($mockCsmsPort);
        $app = startProcess([PHP_BINARY, '-S', "127.0.0.1:{$appPort}", '-t', dirname(__DIR__, 2) . '/public', dirname(__DIR__, 2) . '/public/router.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        waitUntilAvailable($appPort);
        $worker = startProcess([PHP_BINARY, dirname(__DIR__, 2) . '/bin/station-worker.php'], [
            'PATH' => (string) getenv('PATH'),
            'DATA_PATH' => $databasePath,
        ]);
        waitUntilDatabaseReady($databasePath);

        [$stateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $state = is_string($stateBody) ? json_decode($stateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $chargerId = (int) ($state['chargers'][0]['id'] ?? 0);
        $configuration = [
            'charger_id' => $chargerId,
            'uses_default_csms' => false,
            'station_identity' => 'InvalidIdToken' . bin2hex(random_bytes(3)),
            'csms_url' => "ws://127.0.0.1:{$mockCsmsPort}/ocpp",
            'vendor_name' => 'Test Vendor',
            'model' => 'Invalid IdToken Test Model',
            'serial_number' => 'INVALID-IDTOKEN-001',
            'outlet_count' => 1,
            'outlet_topology' => 'independent',
        ];
        [, $saveHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/charger",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect($saveHeaders[0] ?? '')->toContain('200');

        if ($stopTxOnInvalidId) {
            $database = Database::connect($databasePath);
            (new DeviceModelSettingsRepository($database))->set($chargerId, 'StopTxOnInvalidId', 'true');
            unset($database);
        }

        [, $bootHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/boot",
            'POST',
            json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'application/json',
        );
        expect($bootHeaders[0] ?? '')->toContain('200');
        waitForBootStatus($appPort, $chargerId, 'Accepted', 5_000);

        [, $plugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect($plugHeaders[0] ?? '')->toContain('200');

        [, $authorizeHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/authorize",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1, 'rfid_token' => 'INVALID-TEST-TAG'], JSON_THROW_ON_ERROR),
            'application/json',
        );
        $expectedTriggerReason = $stopTxOnInvalidId ? 'Deauthorized' : 'ChargingStateChanged';
        $rejectionEvent = waitForTransactionEventTriggerReason($appPort, $chargerId, $expectedTriggerReason, 4_000);
        [$finalStateBody] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
        $finalState = is_string($finalStateBody) ? json_decode($finalStateBody, true, flags: JSON_THROW_ON_ERROR) : [];
        $charger = $finalState['chargers'][0] ?? [];
        $database = Database::connect($databasePath);
        $outletSession = (new ChargerEmulator\Storage\OutletSessionRepository($database))->find($chargerId, 1, 1);
        unset($database);

        return [
            'authorize_status' => $authorizeHeaders[0] ?? '',
            'connection_status' => $charger['connection_status'] ?? null,
            'outlet' => $charger['outlets'][0] ?? [],
            'outlet_session' => $outletSession,
            'deauthorization_event' => $rejectionEvent,
        ];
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
}

function runOfflineStatusScenario(string $threshold, string $retryWait, int $expectedStatuses): array
{
    $GLOBALS['testProcesses'] = [];
    $directory = sys_get_temp_dir() . '/charger-offline-status-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';
    $closeSignalPath = $directory . '/close-csms-connection';
    $mockCsmsPort = findOpenPort();
    $appPort = findOpenPort();
    $mockCsms = null;
    $app = null;
    $worker = null;

    try {
        $mockCsms = startProcess([PHP_BINARY, dirname(__DIR__, 2) . '/bin/mock-csms.php'], [
            'PATH' => (string) getenv('PATH'),
            'MOCK_CSMS_PORT' => (string) $mockCsmsPort,
            'MOCK_CSMS_CLOSE_AFTER_STATUS_COUNT' => '2',
            'MOCK_CSMS_CLOSE_SIGNAL_PATH' => $closeSignalPath,
        ]);
        waitUntilAvailable($mockCsmsPort);

        $app = startProcess([PHP_BINARY, '-S', "127.0.0.1:{$appPort}", '-t', dirname(__DIR__, 2) . '/public', dirname(__DIR__, 2) . '/public/router.php'], [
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
            'station_identity' => 'OfflineStatusTest' . bin2hex(random_bytes(3)),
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

        $worker = startProcess([PHP_BINARY, dirname(__DIR__, 2) . '/bin/station-worker.php'], [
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
        $settings = new ChargerEmulator\Storage\DeviceModelSettingsRepository($database);
        $settings->set($chargerId, 'OfflineThreshold', $threshold);
        $settings->set($chargerId, 'RetryBackOffWaitMinimum', $retryWait);
        $settings->set($chargerId, 'RetryBackOffRandomRange', '0');
        $settings->set($chargerId, 'RetryBackOffRepeatTimes', '0');
        unset($database);

        touch($closeSignalPath);
        $deadline = microtime(true) + 3;
        do {
            [$body] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
            $offlineState = is_string($body) ? json_decode($body, true, flags: JSON_THROW_ON_ERROR) : [];
            if (($offlineState['chargers'][0]['connection_status'] ?? null) === 'Connection failed') {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        expect($offlineState['chargers'][0]['connection_status'] ?? null)->toBe('Connection failed');
        unlink($closeSignalPath);

        [$plugBody, $plugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/plug-in",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        [$unplugBody, $unplugHeaders] = request(
            "http://127.0.0.1:{$appPort}/api/outlet/unplug",
            'POST',
            json_encode(['charger_id' => $chargerId, 'outlet_number' => 1], JSON_THROW_ON_ERROR),
            'application/json',
        );
        expect($plugHeaders[0] ?? '')->toContain('200')
            ->and($unplugHeaders[0] ?? '')->toContain('200')
            ->and(json_decode((string) $plugBody, true)['result']['status'] ?? null)->toBe('PluggedIn')
            ->and(json_decode((string) $unplugBody, true)['result']['status'] ?? null)->toBe('Unplugged');

        $deadline = microtime(true) + 8;
        do {
            [$body] = request("http://127.0.0.1:{$appPort}/api/state", 'GET', '', 'application/json');
            $finalState = is_string($body) ? json_decode($body, true, flags: JSON_THROW_ON_ERROR) : [];
            $chargerState = $finalState['chargers'][0] ?? [];
            $entries = $chargerState['entries'] ?? [];
            $statuses = array_values(array_filter($entries, static fn (array $entry): bool =>
                ($entry['action'] ?? null) === 'StatusNotification' && ($entry['direction'] ?? null) === 'outgoing'));
            $events = array_values(array_filter($entries, static fn (array $entry): bool =>
                ($entry['action'] ?? null) === 'TransactionEvent' && ($entry['direction'] ?? null) === 'outgoing'));
            if (count($statuses) >= 2 + $expectedStatuses && count($events) >= 2
                && ($chargerState['connection_status'] ?? null) === 'Connected') {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        $reconnectedStatuses = array_slice($statuses, 2);
        $reconnectStatusPayloads = array_map(static function (array $entry): array {
            $call = json_decode($entry['message'], true);

            return $call[3] ?? [];
        }, $reconnectedStatuses);
        $firstReconnectedStatusIndex = array_search($reconnectedStatuses[0]['id'] ?? null, array_column($entries, 'id'), true);
        $firstQueuedTransactionIndex = null;
        $queuedEventsMarkedOffline = count($events) >= 2;
        foreach ($entries as $index => $entry) {
            if (($entry['action'] ?? null) === 'TransactionEvent'
                && ($entry['direction'] ?? null) === 'outgoing') {
                $call = json_decode($entry['message'], true);
                if (!($call[3]['offline'] ?? false)) {
                    $queuedEventsMarkedOffline = false;
                }
                if (($call[3]['eventType'] ?? null) === 'Started' && $firstQueuedTransactionIndex === null) {
                    $firstQueuedTransactionIndex = $index;
                }
            }
        }

        return [
            'status_count' => count($reconnectedStatuses),
            'statuses' => $reconnectStatusPayloads,
            'queued_events_follow_status' => is_int($firstReconnectedStatusIndex)
                && is_int($firstQueuedTransactionIndex) && $firstReconnectedStatusIndex < $firstQueuedTransactionIndex,
            'queued_events_marked_offline' => $queuedEventsMarkedOffline,
            'connection_status' => $chargerState['connection_status'] ?? null,
        ];
    } finally {
        if (is_resource($app)) {
            stopProcess($app);
        }
        if (is_resource($worker)) {
            stopProcess($worker);
        }
        stopProcess($mockCsms);
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm', $closeSignalPath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
}

