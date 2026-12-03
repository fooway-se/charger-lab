<?php

declare(strict_types=1);

/**
 * Serves local OCPP 2.0.1 and OCPP 1.6J WebSocket sessions for emulator development.
 */
$port = (int) (getenv('MOCK_CSMS_PORT') ?: 9000);
$certificatePath = getenv('MOCK_CSMS_TLS_CERTIFICATE') ?: '';
$serverContext = stream_context_create();
if ($certificatePath !== '') {
    stream_context_set_option($serverContext, 'ssl', 'local_cert', $certificatePath);
}
$transport = $certificatePath === '' ? 'tcp' : 'tls';
$server = stream_socket_server("{$transport}://0.0.0.0:{$port}", $errorNumber, $errorMessage, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $serverContext);
if (!is_resource($server)) {
    fwrite(STDERR, "Could not start mock CSMS: {$errorMessage}\n");
    exit(1);
}

$mockSubprotocol = getenv('MOCK_CSMS_PROTOCOL_VERSION') ?: 'ocpp2.0.1 + ocpp1.6';
fwrite(STDOUT, "Mock CSMS listening on 0.0.0.0:{$port} ({$mockSubprotocol})\n");

while ($client = @stream_socket_accept($server, -1)) {
    $forkClient = function_exists('pcntl_fork') && $certificatePath === '';
    if ($forkClient) {
        $processId = pcntl_fork();
        if ($processId > 0) {
            fclose($client);
            while (pcntl_waitpid(-1, $status, WNOHANG) > 0) {
            }

            continue;
        }

        if ($processId === 0) {
            fclose($server);
        }
    }

    stream_set_timeout($client, 86_400);
    try {
        serveClient($client);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Mock CSMS client error: ' . $exception->getMessage() . "\n");
    } finally {
        fclose($client);
    }

    if ($forkClient && $processId === 0) {
        exit(0);
    }
}

function serveClient($client): void
{
    $requestLine = fgets($client);
    if (!is_string($requestLine)) {
        return;
    }

    $webSocketSession = acceptWebSocketUpgrade($client, $requestLine);
    if ($webSocketSession === null) {
        return;
    }
    $stationKey = $webSocketSession['stationKey'];
    $protocolVersion = $webSocketSession['protocolVersion'];

    $connectionNumber = nextStationConnectionNumber();
    $pathSegments = explode('/', trim($stationKey, '/'));
    $stationIdentity = rawurldecode((string) end($pathSegments));
    if ($protocolVersion === 'ocpp2.0.1'
        && getenv('MOCK_CSMS_STATUS_ON_RECONNECT') === '1'
        && $connectionNumber > 1
        && $stationIdentity === (getenv('MOCK_CSMS_STATUS_STATION_IDENTITY') ?: '')) {
        sendTransactionStatusOnReconnect($client, (string) getenv('MOCK_CSMS_STATUS_TRANSACTION_ID'));
    }

    serveOcppSession($client, $requestLine, $stationKey, $protocolVersion);
}

function nextStationConnectionNumber(): int
{
    $countPath = getenv('MOCK_CSMS_CONNECTION_COUNT_PATH') ?: '';
    if ($countPath === '') {
        return 1;
    }

    $handle = fopen($countPath, 'c+');
    if (!is_resource($handle)) {
        return 1;
    }

    try {
        flock($handle, LOCK_EX);
        rewind($handle);
        $connectionNumber = ((int) stream_get_contents($handle)) + 1;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string) $connectionNumber);
        fflush($handle);

        return $connectionNumber;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function sendTransactionStatusOnReconnect($client, string $transactionId): void
{
    $messageId = 'mock-csms-reconnect-transaction-status';
    $call = json_encode([2, $messageId, 'GetTransactionStatus', [
        'transactionId' => $transactionId,
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    fwrite(STDOUT, 'Reconnect GetTransactionStatus CSMS call: ' . $call . "\n");
    writeFrame($client, 0x1, $call);

    $statusResponseReceived = false;
    $transactionEventReceived = false;
    while (!$statusResponseReceived || !$transactionEventReceived) {
        $response = readOcppMessage($client);
        if ($response === null) {
            return;
        }

        [$payload, $message] = $response;
        if (($message[0] ?? null) === 3 && ($message[1] ?? null) === $messageId) {
            fwrite(STDOUT, 'Reconnect GetTransactionStatus station response: ' . $payload . "\n");
            $statusResponseReceived = true;
            continue;
        }

        if (($message[0] ?? null) !== 2) {
            continue;
        }

        if (($message[2] ?? null) === 'TransactionEvent') {
            fwrite(STDOUT, 'Reconnect TransactionEvent: ' . $payload . "\n");
            $transactionEventReceived = true;
        }
        respondToStationCall($client, $message);
    }
}

function acceptWebSocketUpgrade($client, string $requestLine): ?array
{
    $headers = [];
    $requestParts = explode(' ', trim($requestLine));
    $stationKey = $requestParts[1] ?? '/';
    while (($line = fgets($client)) !== false && $line !== "\r\n" && $line !== "\n") {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
    }

    $pathSegments = explode('/', trim($stationKey, '/'));
    $stationIdentity = rawurldecode((string) end($pathSegments));
    $expectedAuthStation = getenv('MOCK_CSMS_BASIC_AUTH_STATION') ?: '';
    if ($stationIdentity === $expectedAuthStation && $expectedAuthStation !== '') {
        $connectionNumber = nextBasicAuthConnectionNumber();
        $expectedPassword = $connectionNumber > 1 && getenv('MOCK_CSMS_BASIC_AUTH_PASSWORD_NEXT') !== false
            ? (string) getenv('MOCK_CSMS_BASIC_AUTH_PASSWORD_NEXT')
            : (getenv('MOCK_CSMS_BASIC_AUTH_PASSWORD') ?: '');
        $expectedAuthorization = 'Basic ' . base64_encode($expectedAuthStation . ':' . $expectedPassword);
        if (($headers['authorization'] ?? null) !== $expectedAuthorization) {
            fwrite($client, "HTTP/1.1 401 Unauthorized\r\nWWW-Authenticate: Basic realm=\"OCPP\"\r\nConnection: close\r\n\r\n");
            return null;
        }
        if (getenv('MOCK_CSMS_BASIC_AUTH_PASSWORD_NEXT') !== false) {
            fwrite(STDOUT, 'BasicAuth accepted connection #' . $connectionNumber . "\n");
        }
    }

    $key = $headers['sec-websocket-key'] ?? '';
    $protocols = array_map('trim', explode(',', $headers['sec-websocket-protocol'] ?? ''));
    $configuredSubprotocol = getenv('MOCK_CSMS_PROTOCOL_VERSION') ?: '';
    $supportedSubprotocols = ['ocpp2.0.1', 'ocpp1.6'];
    $subprotocol = $configuredSubprotocol !== ''
        ? $configuredSubprotocol
        : (array_values(array_intersect($protocols, $supportedSubprotocols))[0] ?? '');
    if ($key === '' || !in_array($subprotocol, $supportedSubprotocols, true) || !in_array($subprotocol, $protocols, true)) {
        fwrite($client, "HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n");
        return null;
    }

    $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
    $response = "HTTP/1.1 101 Switching Protocols\r\n"
        . "Upgrade: websocket\r\nConnection: Upgrade\r\n"
        . "Sec-WebSocket-Accept: {$accept}\r\n"
        . 'Sec-WebSocket-Protocol: ' . $subprotocol . "\r\n\r\n";
    writeAll($client, $response);
    fwrite(STDOUT, 'Connected ' . trim($requestLine) . "\n");

    return ['stationKey' => $stationKey, 'protocolVersion' => $subprotocol];
}

function serveOcppSession($client, string $requestLine, string $stationKey, string $protocolVersion): void
{
    $session = new MockCsmsSession(
        $stationKey,
        $protocolVersion,
        getenv('MOCK_CSMS_BOOT_COUNT_PATH') ?: '',
        (int) (getenv('MOCK_CSMS_PENDING_BOOT_COUNT') ?: 0),
    );
    while (true) {
        $statusCountToClose = (int) (getenv('MOCK_CSMS_CLOSE_AFTER_STATUS_COUNT') ?: 0);
        $closeSignalPath = getenv('MOCK_CSMS_CLOSE_SIGNAL_PATH') ?: '';
        if ($statusCountToClose > 0 && $closeSignalPath !== ''
            && $session->statusNotificationCount >= $statusCountToClose && is_file($closeSignalPath)) {
            writeFrame($client, 0x8, '');

            return;
        }

        $read = [$client];
        $write = [];
        $except = [];
        $ready = @stream_select($read, $write, $except, 0, 100_000);
        if ($ready === false) {
            throw new RuntimeException('Failed while waiting for firmware status notification.');
        }
        if ($ready === 0) {
            continue;
        }

        $stationCall = readStationCall($client, $requestLine);
        if ($stationCall === null) {
            return;
        }
        [$payload, $call] = $stationCall;
        handleStationCall($client, $payload, $call, $session);
        if (($call[2] ?? null) === 'StatusNotification') {
            $session->statusNotificationCount++;
        }
    }
}

function handleStationCall($client, string $payload, array $call, MockCsmsSession $session): void
{
    $action = $call[2] ?? '';
    $ocpp16 = $session->protocolVersion === 'ocpp1.6';
    if ($action === 'TransactionEvent' && (($call[3]['triggerReason'] ?? null) === 'MeterValueClock')) {
        fwrite(STDOUT, 'MeterValueClock TransactionEvent: ' . $payload . "\n");
    }
    $bootStatus = $action === 'BootNotification'
        ? nextBootStatus($session->bootNotifications, $session->pendingBootCount, $session->bootCountPath, $session->stationKey)
        : null;
    $result = [];
    $supportedActions = $ocpp16
        ? ['BootNotification', 'Authorize', 'Heartbeat', 'MeterValues', 'StatusNotification', 'StartTransaction', 'StopTransaction', 'DiagnosticsStatusNotification', 'LogStatusNotification', 'SecurityEventNotification', 'SignedFirmwareStatusNotification']
        : ['BootNotification', 'Authorize', 'Heartbeat', 'MeterValues', 'StatusNotification', 'TransactionEvent', 'SecurityEventNotification', 'FirmwareStatusNotification'];
    if (!in_array($action, $supportedActions, true)) {
        $replyFrame = [4, $call[1], 'NotImplemented', 'Unsupported action: ' . (string) $action, new stdClass()];
    } else {
        if ($action === 'SecurityEventNotification') {
            fwrite(STDOUT, 'SecurityEventNotification CALL: ' . $payload . "\n");
        }
        $result = match ($action) {
            'BootNotification' => [
                'status' => $bootStatus,
                'currentTime' => gmdate('Y-m-d\TH:i:s\Z'),
                'interval' => (int) ($bootStatus === 'Pending'
                    ? (getenv('MOCK_CSMS_PENDING_BOOT_INTERVAL') ?: getenv('MOCK_CSMS_BOOT_INTERVAL') ?: 300)
                    : (getenv('MOCK_CSMS_HEARTBEAT_INTERVAL') ?: 300)),
            ],
            'Authorize' => $ocpp16
                ? ['idTagInfo' => ['status' => 'Accepted']]
                : ['idTokenInfo' => ['status' => 'Accepted']],
            'Heartbeat' => stationCallResult('Heartbeat'),
            'MeterValues' => new stdClass(),
            'StatusNotification' => new stdClass(),
            'StartTransaction' => ['transactionId' => $session->nextOcpp16TransactionId++, 'idTagInfo' => ['status' => 'Accepted']],
            'StopTransaction' => new stdClass(),
            'DiagnosticsStatusNotification' => new stdClass(),
            'LogStatusNotification' => new stdClass(),
            'SignedFirmwareStatusNotification' => new stdClass(),
            'TransactionEvent' => stationCallResult('TransactionEvent', $call[3] ?? []),
            'SecurityEventNotification' => new stdClass(),
            'FirmwareStatusNotification' => new stdClass(),
        };
        if ($action === 'TransactionEvent') {
            $session->transactionEventCalls++;
            $callErrorAttempts = (int) (getenv('MOCK_CSMS_TRANSACTION_EVENT_CALLERROR_COUNT') ?: 0);
            if ($session->transactionEventCalls <= $callErrorAttempts) {
                fwrite(STDOUT, 'TransactionEvent CALLERROR: ' . $payload . "\n");
                $replyFrame = [4, $call[1], 'InternalError', 'Temporary transaction event rejection.', new stdClass()];
            } else {
                $replyFrame = [3, $call[1], $result];
            }
        } else {
            $replyFrame = [3, $call[1], $result];
        }
    }

    $reply = json_encode($replyFrame, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    fwrite(STDOUT, "OCPP out: {$reply}\n");
    if ($action === 'MeterValues') {
        fwrite(STDOUT, 'MeterValues response: ' . $reply . "\n");
    }
    if ($ocpp16 && $action === 'DiagnosticsStatusNotification') {
        fwrite(STDOUT, 'DiagnosticsStatusNotification CALL: ' . $payload . "\n");
    }
    if ($ocpp16 && $action === 'LogStatusNotification') {
        fwrite(STDOUT, 'LogStatusNotification CALL: ' . $payload . "\n");
    }
    if ($ocpp16 && $action === 'SignedFirmwareStatusNotification') {
        fwrite(STDOUT, 'SignedFirmwareStatusNotification CALL: ' . $payload . "\n");
    }
    if (getenv('MOCK_CSMS_FRAGMENT_RESPONSE') === '1') {
        $splitAt = max(1, intdiv(strlen($reply), 2));
        writeFrame($client, 0x1, substr($reply, 0, $splitAt), false);
        writeFrame($client, 0x0, substr($reply, $splitAt));
    } else {
        writeFrame($client, 0x1, $reply);
    }

    if ($action === 'BootNotification' && !$ocpp16) {
        sendBaseReportAfterBoot($client, $call, $result, $session);
        sendBasicAuthPasswordAfterBoot($client, $call, $result);
        sendBootTriggerMessage($client, $call, $result);
        sendSecurityProfileDowngradeAfterBoot($client, $call, $result, $session);
        sendDataTransferAfterBoot($client, $call, $result);
        sendResetAfterBoot($client, $call, $result);
        changeAvailabilityAfterBoot($client, $call, $result, $session);
        runConfiguredServerCalls($client, $call, $result, $session);
        sendConfiguredDiagnosticsFlow($client, $call[1], $session);
        sendCallAfterRejectedBoot($client, $call, $result);
    }

    if ($action === 'BootNotification' && $ocpp16 && getenv('MOCK_CSMS_SEND_OCPP16_CHANGE_AVAILABILITY') === '1') {
        sendOcpp16ChangeAvailabilityScenario($client, $call[1]);
    }

    if ($action === 'BootNotification' && $ocpp16 && getenv('MOCK_CSMS_SEND_OCPP16_CONFIGURATION') === '1') {
        sendOcpp16ConfigurationScenario($client, $call[1]);
    }

    if ($action === 'BootNotification' && $ocpp16 && getenv('MOCK_CSMS_SEND_OCPP16_SECURITY_PROFILE_UPGRADE') === '1') {
        sendOcpp16SecurityProfileUpgradeScenario($client, $call[1]);
    }

    if ($action === 'BootNotification' && $ocpp16 && getenv('MOCK_CSMS_SEND_OCPP16_DIAGNOSTICS') === '1') {
        sendOcpp16DiagnosticsScenario($client, $call[1]);
    }

    if ($action === 'BootNotification' && $ocpp16 && getenv('MOCK_CSMS_SEND_OCPP16_SECURITY_LOG') === '1') {
        sendOcpp16SecurityLogScenario($client, $call[1]);
    }

    if ($action === 'BootNotification' && $ocpp16 && getenv('MOCK_CSMS_SEND_OCPP16_AUTHORIZATION_KEY_UPDATE') === '1') {
        sendOcpp16AuthorizationKeyUpdateScenario($client, $call[1]);
    }

    if ($action === 'BootNotification' && $ocpp16 && getenv('MOCK_CSMS_SEND_OCPP16_SIGNED_FIRMWARE_UPDATE') === '1') {
        sendOcpp16SignedFirmwareUpdateScenario($client, $call[1]);
    }

    if ($action === 'BootNotification' && $ocpp16 && getenv('MOCK_CSMS_SEND_OCPP16_CERTIFICATE_FLOW') === '1') {
        sendOcpp16CertificateManagementScenario($client, $call[1]);
    }

    if ($ocpp16 && $action === 'StartTransaction'
        && ($call[3]['idTag'] ?? null) === 'OCPP16-TAG'
        && getenv('MOCK_CSMS_SEND_OCPP16_CLEAR_CACHE_AFTER_START') === '1') {
        $messageId = 'mock-csms-ocpp16-clear-cache-' . $call[1];
        $clearCache = json_encode([2, $messageId, 'ClearCache', new stdClass()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $clearCache);
        waitForStationResponse($client, $messageId, 'OCPP 1.6 ClearCache station response');
    }

    if ($action === 'TransactionEvent') {
        triggerTransactionEventAfterStart($client, $payload, $call, $session);
        $sentPath = getenv('MOCK_CSMS_UPDATE_FIRMWARE_SENT_PATH') ?: '';
        if (($call[3]['eventType'] ?? null) === 'Started'
            && getenv('MOCK_CSMS_UPDATE_FIRMWARE_AFTER_TRANSACTION') === '1'
            && ($sentPath === '' || !is_file($sentPath))) {
            sendConfiguredFirmwareUpdate($client, 'after-transaction-' . $call[1]);
        }
    }

    if ($ocpp16 && $action === 'StartTransaction'
        && ($call[3]['idTag'] ?? null) === (getenv('MOCK_CSMS_SEND_OCPP16_RESET_AFTER_START_TAG') ?: '')) {
        $session->ocpp16ResetTransactionId = $result['transactionId'];
    }

    if ($ocpp16 && $action === 'StopTransaction'
        && ($call[3]['reason'] ?? null) === 'Local'
        && getenv('MOCK_CSMS_SEND_OCPP16_REMOTE_START_AFTER_LOCAL_STOP') === '1'
        && !$session->ocpp16RemoteStartSent) {
        $session->ocpp16RemoteStartSent = true;
        $messageId = 'mock-csms-ocpp16-remote-start-' . $call[1];
        $remoteStartCall = json_encode([2, $messageId, 'RemoteStartTransaction', [
            'connectorId' => 1,
            'idTag' => 'REMOTE-16',
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $remoteStartCall);
        waitForStationResponse($client, $messageId, 'OCPP 1.6 RemoteStartTransaction station response', [3, 4]);
    }

    if ($ocpp16 && $action === 'StartTransaction'
        && ($call[3]['idTag'] ?? null) === 'REMOTE-16'
        && getenv('MOCK_CSMS_SEND_OCPP16_REMOTE_STOP_AFTER_REMOTE_START') === '1'
        && !$session->ocpp16RemoteStopSent) {
        $session->ocpp16RemoteStopSent = true;
        $messageId = 'mock-csms-ocpp16-remote-stop-' . $call[1];
        $remoteStopCall = json_encode([2, $messageId, 'RemoteStopTransaction', [
            'transactionId' => $result['transactionId'],
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $remoteStopCall);
        waitForStationResponse($client, $messageId, 'OCPP 1.6 RemoteStopTransaction station response', [3, 4]);
    }

    if ($ocpp16 && $action === 'MeterValues'
        && ($call[3]['transactionId'] ?? null) === $session->ocpp16ResetTransactionId
        && $session->ocpp16ResetTransactionId !== null
        && !$session->ocpp16ResetSent) {
        $session->ocpp16ResetSent = true;
        sendResetCall($client, 'mock-csms-ocpp16-reset-' . $call[1], 'Hard');
    }
}

function sendOcpp16ChangeAvailabilityScenario($client, string $bootCallId): void
{
    foreach (['Inoperative', 'Operative'] as $index => $type) {
        $messageId = 'mock-csms-ocpp16-change-availability-' . $bootCallId . '-' . $index;
        $call = json_encode([2, $messageId, 'ChangeAvailability', [
            'connectorId' => 1,
            'type' => $type,
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $call);
        waitForStationResponse($client, $messageId, 'OCPP 1.6 ChangeAvailability station response');
    }

    if (getenv('MOCK_CSMS_SEND_OCPP16_UNLOCK_CONNECTOR') === '1') {
        $messageId = 'mock-csms-ocpp16-unlock-connector-' . $bootCallId;
        $call = json_encode([2, $messageId, 'UnlockConnector', [
            'connectorId' => 1,
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $call);
        waitForStationResponse($client, $messageId, 'OCPP 1.6 UnlockConnector station response');
    }

    if (getenv('MOCK_CSMS_SEND_OCPP16_TRIGGER_STATUS') === '1') {
        $messageId = 'mock-csms-ocpp16-trigger-status-' . $bootCallId;
        $call = json_encode([2, $messageId, 'TriggerMessage', [
            'requestedMessage' => 'StatusNotification',
            'connectorId' => 1,
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $call);
        waitForStationResponse($client, $messageId, 'OCPP 1.6 TriggerMessage station response');
    }

    if (getenv('MOCK_CSMS_SEND_OCPP16_TRIGGER_METER_VALUES') === '1') {
        $messageId = 'mock-csms-ocpp16-trigger-meter-values-' . $bootCallId;
        $call = json_encode([2, $messageId, 'TriggerMessage', [
            'requestedMessage' => 'MeterValues',
            'connectorId' => 1,
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $call);
        waitForStationResponse($client, $messageId, 'OCPP 1.6 TriggerMessage MeterValues station response');
    }
}

function sendOcpp16ConfigurationScenario($client, string $bootCallId): void
{
    $requests = [
        [
            'GetConfiguration',
            [],
            'OCPP 1.6 GetConfiguration all Core keys response',
        ],
        [
            'GetConfiguration',
            ['key' => ['HeartbeatInterval', 'ConnectionTimeOut', 'NumberOfConnectors', 'SupportedFeatureProfiles', 'UnknownCoreKey']],
            'OCPP 1.6 GetConfiguration station response',
        ],
        [
            'ChangeConfiguration',
            ['key' => 'HeartbeatInterval', 'value' => '60'],
            'OCPP 1.6 ChangeConfiguration station response',
        ],
        [
            'GetConfiguration',
            ['key' => ['HeartbeatInterval']],
            'OCPP 1.6 GetConfiguration after change station response',
        ],
        [
            'ChangeConfiguration',
            ['key' => 'MeterValueSampleInterval', 'value' => '60'],
            'OCPP 1.6 ChangeConfiguration meter interval response',
        ],
        [
            'GetConfiguration',
            ['key' => ['MeterValueSampleInterval']],
            'OCPP 1.6 GetConfiguration meter interval response',
        ],
        [
            'ChangeConfiguration',
            ['key' => 'NumberOfConnectors', 'value' => '2'],
            'OCPP 1.6 ChangeConfiguration read-only response',
        ],
        [
            'ChangeConfiguration',
            ['key' => 'SecurityProfile', 'value' => '2'],
            'OCPP 1.6 ChangeConfiguration security profile upgrade response',
        ],
        [
            'GetConfiguration',
            ['key' => ['SecurityProfile']],
            'OCPP 1.6 GetConfiguration security profile after upgrade response',
        ],
        [
            'ChangeConfiguration',
            ['key' => 'SecurityProfile', 'value' => '1'],
            'OCPP 1.6 ChangeConfiguration security profile downgrade response',
        ],
        [
            'ChangeConfiguration',
            ['key' => 'UnknownCoreKey', 'value' => '1'],
            'OCPP 1.6 ChangeConfiguration unsupported response',
        ],
    ];

    foreach ($requests as $index => [$action, $payload, $label]) {
        $messageId = 'mock-csms-ocpp16-configuration-' . $bootCallId . '-' . $index;
        $call = json_encode([2, $messageId, $action, $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $call);
        waitForStationResponse($client, $messageId, $label);
    }
}

function sendOcpp16SecurityProfileUpgradeScenario($client, string $bootCallId): void
{
    $messageId = 'mock-csms-ocpp16-security-profile-upgrade-' . $bootCallId;
    $call = json_encode([2, $messageId, 'ChangeConfiguration', [
        'key' => 'SecurityProfile',
        'value' => '2',
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $call);
    waitForStationResponse($client, $messageId, 'OCPP 1.6 SecurityProfile upgrade response');

    sendResetCall($client, 'mock-csms-ocpp16-security-profile-reset-' . $bootCallId, 'Hard');
}

function sendOcpp16DiagnosticsScenario($client, string $bootCallId): void
{
    $messageId = 'mock-csms-ocpp16-diagnostics-' . $bootCallId;
    $location = getenv('MOCK_CSMS_OCPP16_DIAGNOSTICS_LOCATION') ?: 'http://127.0.0.1:8080/logs/';
    $call = json_encode([2, $messageId, 'GetDiagnostics', [
        'location' => $location,
        'retries' => 0,
        'retryInterval' => 0,
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $call);
    waitForStationResponse($client, $messageId, 'OCPP 1.6 GetDiagnostics station response');
}

function sendOcpp16SecurityLogScenario($client, string $bootCallId): void
{
    $location = getenv('MOCK_CSMS_OCPP16_SECURITY_LOG_LOCATION') ?: 'http://127.0.0.1:8080/security/';
    sendGetLogRequest($client, $bootCallId, [
        'requestId' => 9301,
        'logType' => 'SecurityLog',
        'log' => ['remoteLocation' => $location],
        'retries' => 0,
        'retryInterval' => 0,
        'waitForStatuses' => [
            ['requestId' => 9301, 'status' => 'Uploading'],
            ['requestId' => 9301, 'status' => 'Uploaded'],
        ],
    ]);
}

function sendOcpp16AuthorizationKeyUpdateScenario($client, string $bootCallId): void
{
    $sentPath = getenv('MOCK_CSMS_OCPP16_AUTHORIZATION_KEY_UPDATE_SENT_PATH') ?: '';
    if ($sentPath !== '' && is_file($sentPath)) {
        return;
    }

    $encodedPassword = getenv('MOCK_CSMS_OCPP16_AUTHORIZATION_KEY') ?: '4f43415f4f4354545f61646d696e5f74657374';
    $messageId = 'mock-csms-ocpp16-authorization-key-' . $bootCallId;
    $call = json_encode([2, $messageId, 'ChangeConfiguration', [
        'key' => 'AuthorizationKey',
        'value' => $encodedPassword,
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $call);
    $response = waitForStationResponse($client, $messageId, 'OCPP 1.6 AuthorizationKey station response');
    if (($response[2]['status'] ?? null) !== 'Accepted') {
        throw new RuntimeException('OCPP 1.6 AuthorizationKey update was not accepted.');
    }
    if ($sentPath !== '') {
        file_put_contents($sentPath, 'sent', LOCK_EX);
    }
}

function sendOcpp16SignedFirmwareUpdateScenario($client, string $bootCallId): void
{
    $sentPath = getenv('MOCK_CSMS_OCPP16_SIGNED_FIRMWARE_SENT_PATH') ?: '';
    if ($sentPath !== '' && is_file($sentPath)) {
        return;
    }

    $firmwareJson = getenv('MOCK_CSMS_OCPP16_SIGNED_FIRMWARE_JSON') ?: '';
    $request = json_decode($firmwareJson, true);
    if (!is_array($request) || !is_int($request['requestId'] ?? null) || !is_array($request['firmware'] ?? null)) {
        throw new RuntimeException('OCPP 1.6 signed firmware request configuration is invalid.');
    }

    $messageId = 'mock-csms-ocpp16-signed-firmware-' . $bootCallId;
    $payload = [
        'requestId' => $request['requestId'],
        'firmware' => $request['firmware'],
        'retries' => $request['retries'] ?? 0,
        'retryInterval' => $request['retryInterval'] ?? 0,
    ];
    $call = json_encode([2, $messageId, 'SignedUpdateFirmware', $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    fwrite(STDOUT, 'SignedUpdateFirmware CSMS call: ' . $call . "\n");
    writeFrame($client, 0x1, $call);
    $response = waitForStationResponse($client, $messageId, 'SignedUpdateFirmware station response');
    if (($response[2]['status'] ?? null) !== 'Accepted') {
        return;
    }

    if ($sentPath !== '') {
        $sentDirectory = dirname($sentPath);
        if (!is_dir($sentDirectory)) {
            mkdir($sentDirectory, 0700, true);
        }
        file_put_contents($sentPath, 'sent', LOCK_EX);
    }
}

function sendOcpp16CertificateManagementScenario($client, string $bootCallId): void
{
    $rootPath = getenv('MOCK_CSMS_OCPP16_ROOT_CERTIFICATE_PATH') ?: '';
    $rootCertificate = $rootPath === '' ? false : file_get_contents($rootPath);
    $invalidCertificate = getenv('MOCK_CSMS_OCPP16_INVALID_CERTIFICATE') ?: '';
    if (!is_string($rootCertificate) || $rootCertificate === '' || $invalidCertificate === '') {
        throw new RuntimeException('OCPP 1.6 certificate flow configuration is incomplete.');
    }

    $send = static function (string $suffix, string $action, array $payload, string $label) use ($client, $bootCallId): ?array {
        $messageId = 'mock-csms-ocpp16-cert-' . $bootCallId . '-' . $suffix;
        $call = json_encode([2, $messageId, $action, $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        fwrite(STDOUT, $action . ' CSMS call: ' . $call . "\n");
        writeFrame($client, 0x1, $call);

        return waitForStationResponse($client, $messageId, 'OCPP 1.6 ' . $label . ' station response');
    };

    $send('install-manufacturer', 'InstallCertificate', [
        'certificateType' => 'ManufacturerRootCertificate',
        'certificate' => $rootCertificate,
    ], 'Install ManufacturerRootCertificate');
    $manufacturerCertificates = $send('get-manufacturer', 'GetInstalledCertificateIds', [
        'certificateType' => 'ManufacturerRootCertificate',
    ], 'GetInstalled ManufacturerRootCertificate');
    $manufacturerHashData = $manufacturerCertificates[2]['certificateHashData'][0] ?? [];
    $send('delete-manufacturer', 'DeleteCertificate', [
        'certificateHashData' => $manufacturerHashData,
    ], 'Delete ManufacturerRootCertificate');
    $send('get-after-manufacturer-delete', 'GetInstalledCertificateIds', [
        'certificateType' => 'ManufacturerRootCertificate',
    ], 'GetInstalled after Manufacturer Delete');
    $send('install-central-system', 'InstallCertificate', [
        'certificateType' => 'CentralSystemRootCertificate',
        'certificate' => $rootCertificate,
    ], 'Install CentralSystemRootCertificate');
    $centralSystemCertificates = $send('get-central-system', 'GetInstalledCertificateIds', [
        'certificateType' => 'CentralSystemRootCertificate',
    ], 'GetInstalled CentralSystemRootCertificate');
    $certificateHashData = $centralSystemCertificates[2]['certificateHashData'][0] ?? [];
    $send('delete-central-system', 'DeleteCertificate', [
        'certificateHashData' => $certificateHashData,
    ], 'Delete CentralSystemRootCertificate');
    $send('get-after-delete', 'GetInstalledCertificateIds', [
        'certificateType' => 'CentralSystemRootCertificate',
    ], 'GetInstalled after CentralSystem Delete');
    $send('install-invalid-central-system', 'InstallCertificate', [
        'certificateType' => 'CentralSystemRootCertificate',
        'certificate' => $invalidCertificate,
    ], 'Install invalid CentralSystemRootCertificate');
}

function nextBasicAuthConnectionNumber(): int
{
    $countPath = getenv('MOCK_CSMS_BASIC_AUTH_CONNECTION_COUNT_PATH') ?: '';
    if ($countPath === '' || getenv('MOCK_CSMS_BASIC_AUTH_PASSWORD_NEXT') === false) {
        return 1;
    }

    $handle = fopen($countPath, 'c+');
    if (!is_resource($handle)) {
        return 1;
    }

    try {
        flock($handle, LOCK_EX);
        rewind($handle);
        $connectionNumber = ((int) stream_get_contents($handle)) + 1;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string) $connectionNumber);
        fflush($handle);

        return $connectionNumber;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function sendBasicAuthPasswordAfterBoot($client, array $call, array $result): void
{
    if (($result['status'] ?? null) !== 'Accepted') {
        return;
    }

    $attempts = [
        ['MOCK_CSMS_SET_INVALID_BASIC_AUTH_PASSWORD', 'mock-csms-invalid-basic-auth-password-', 'Invalid BasicAuthPassword station response: '],
        ['MOCK_CSMS_SET_BASIC_AUTH_PASSWORD', 'mock-csms-basic-auth-password-', 'BasicAuthPassword station response: '],
    ];
    foreach ($attempts as [$environmentVariable, $messageIdPrefix, $label]) {
        $password = getenv($environmentVariable);
        if (!is_string($password) || $password === '') {
            continue;
        }

        $messageId = $messageIdPrefix . $call[1];
        $setVariableCall = json_encode([2, $messageId, 'SetVariables', [
            'setVariableData' => [[
                'component' => ['name' => 'SecurityCtrlr'],
                'variable' => ['name' => 'BasicAuthPassword'],
                'attributeType' => 'Actual',
                'attributeValue' => $password,
            ]],
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $setVariableCall);
        waitForStationResponse($client, $messageId, $label);
    }
}

function sendSecurityProfileDowngradeAfterBoot($client, array $call, array $result, MockCsmsSession $session): void
{
    if (($result['status'] ?? null) !== 'Accepted'
        || getenv('MOCK_CSMS_SEND_SECURITY_PROFILE_DOWNGRADE') !== '1'
        || $session->securityProfileDowngradeSent) {
        return;
    }
    $session->securityProfileDowngradeSent = true;

    $messageId = 'mock-csms-security-profile-downgrade-' . $call[1];
    $payload = [
        'configurationSlot' => 1,
        'connectionData' => [
            'ocppVersion' => 'OCPP20',
            'ocppTransport' => 'JSON',
            'ocppCsmsUrl' => 'ws://127.0.0.1/downgrade',
            'messageTimeout' => 8,
            'securityProfile' => 1,
            'ocppInterface' => 'Wired0',
        ],
    ];
    $downgradeCall = json_encode([2, $messageId, 'SetNetworkProfile', $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    fwrite(STDOUT, 'Security profile downgrade CSMS call: ' . $downgradeCall . "\n");
    writeFrame($client, 0x1, $downgradeCall);
    waitForStationResponse($client, $messageId, 'Security profile downgrade station response');
}

function sendDataTransferAfterBoot($client, array $call, array $result): void
{
    if (($result['status'] ?? null) !== 'Accepted' || getenv('MOCK_CSMS_SEND_DATA_TRANSFER') !== '1') {
        return;
    }

    $messageId = 'mock-csms-data-transfer-' . $call[1];
    $request = json_encode([2, $messageId, 'DataTransfer', [
        'vendorId' => 'com.example.unknown',
        'messageId' => 'UnsupportedCommand',
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $request);
    waitForStationResponse($client, $messageId, 'DataTransfer station response');
}

function sendBaseReportAfterBoot($client, array $call, array $result, MockCsmsSession $session): void
{
    if (($result['status'] ?? null) !== 'Accepted'
        || $session->baseReportSent
        || getenv('MOCK_CSMS_SEND_BASE_REPORT') !== '1') {
        return;
    }

    $session->baseReportSent = true;
    $messageId = 'mock-csms-base-report-' . $call[1];
    $request = json_encode([2, $messageId, 'GetBaseReport', [
        'requestId' => 71,
        'reportBase' => 'FullInventory',
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    fwrite(STDOUT, 'GetBaseReport CSMS call: ' . $request . "\n");
    writeFrame($client, 0x1, $request);
    $requestAccepted = false;
    $reportReceived = false;

    while (!$requestAccepted || !$reportReceived) {
        $response = readOcppMessage($client);
        if ($response === null) {
            throw new RuntimeException("Connection closed while waiting for firmware request {$requestId} to reach {$status}.");
        }

        [$payload, $message] = $response;
        if (($message[0] ?? null) === 3 && ($message[1] ?? null) === $messageId) {
            fwrite(STDOUT, 'GetBaseReport station response: ' . $payload . "\n");
            $requestAccepted = ($message[2]['status'] ?? null) === 'Accepted';
            if (!$requestAccepted) {
                return;
            }
        } elseif (($message[0] ?? null) === 2 && ($message[2] ?? null) === 'NotifyReport') {
            fwrite(STDOUT, 'NotifyReport station call: ' . $payload . "\n");
            $reportReceived = ($message[3]['requestId'] ?? null) === 71
                && ($message[3]['tbc'] ?? null) === false
                && is_array($message[3]['reportData'] ?? null);
            sendStationCallResult($client, $message[1], new stdClass());
        } elseif (($message[0] ?? null) === 2) {
            sendStationCallResult($client, $message[1], stationCallResult($message[2] ?? '', $message[3] ?? []));
        }
    }
}


function sendBootTriggerMessage($client, array $call, array $result): void
{
    if (($result['status'] ?? null) === 'Accepted'
        && getenv('MOCK_CSMS_SEND_TRIGGER_MESSAGE') === '1') {
        $requestedMessage = getenv('MOCK_CSMS_TRIGGER_MESSAGE') ?: 'StatusNotification';
        $expectedStatusNotifications = (int) (getenv('MOCK_CSMS_TRIGGER_EXPECTED_STATUSES') ?: 1);
        $expectedInitialStatuses = (int) (getenv('MOCK_CSMS_INITIAL_STATUS_COUNT') ?: $expectedStatusNotifications);
        $initialStatusNotifications = 0;
        while ($initialStatusNotifications < $expectedInitialStatuses
            && ($stationMessageFrame = readOcppMessage($client)) !== null) {
            [, $stationMessage] = $stationMessageFrame;

            if (($stationMessage[0] ?? null) === 2 && ($stationMessage[2] ?? null) === 'StatusNotification') {
                $initialStatusNotifications++;
                sendStationCallResult($client, $stationMessage[1], new stdClass());
            } elseif (($stationMessage[0] ?? null) === 2) {
                respondToStationCall($client, $stationMessage);
            }
        }

        $triggerCallId = 'mock-csms-trigger-message-' . $call[1];
        $triggerPayload = ['requestedMessage' => $requestedMessage];
        if ($requestedMessage === 'Heartbeat' && getenv('MOCK_CSMS_TRIGGER_INCLUDE_EVSE') === '1') {
            $triggerPayload['evse'] = ['id' => 99];
        }

        $triggerCall = json_encode([2, $triggerCallId, 'TriggerMessage', $triggerPayload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        fwrite(STDOUT, 'TriggerMessage CSMS call: ' . $triggerCall . "\n");
        writeFrame($client, 0x1, $triggerCall);
        $triggerResponseReceived = false;
        $triggeredMessagesReceived = 0;
        $expectedTriggeredMessages = match ($requestedMessage) {
            'StatusNotification' => $expectedStatusNotifications,
            'MeterValues' => (int) (getenv('MOCK_CSMS_TRIGGER_EXPECTED_METER_VALUES') ?: 1),
            default => 1,
        };
        while (!$triggerResponseReceived || $triggeredMessagesReceived < $expectedTriggeredMessages) {
            $stationResponse = readOcppMessage($client);
            if ($stationResponse === null) {
                break;
            }
            [$stationResponsePayload, $stationMessage] = $stationResponse;

            if (in_array($stationMessage[0] ?? null, [3, 4], true)
                && ($stationMessage[1] ?? null) === $triggerCallId) {
                fwrite(STDOUT, 'TriggerMessage station response: ' . $stationResponsePayload . "\n");
                $triggerResponseReceived = true;
                if (($stationMessage[0] ?? null) === 4) {
                    break;
                }

                continue;
            }

            if (($stationMessage[0] ?? null) === 2 && ($stationMessage[2] ?? null) === $requestedMessage) {
                $triggeredMessageLabel = match ($requestedMessage) {
                    'StatusNotification' => 'TriggerMessage status notification: ',
                    'MeterValues' => 'TriggerMessage MeterValues: ',
                'FirmwareStatusNotification' => 'TriggerMessage FirmwareStatusNotification: ',
                    default => 'TriggerMessage Heartbeat: ',
                };
                fwrite(STDOUT, $triggeredMessageLabel . $stationResponsePayload . "\n");
                $triggeredMessagesReceived++;
                respondToStationCall($client, $stationMessage);
            } elseif (($stationMessage[0] ?? null) === 2) {
                respondToStationCall($client, $stationMessage);
            }
        }
    }
}

function sendResetAfterBoot($client, array $call, array $result): void
{
    if (($result['status'] ?? null) === 'Accepted'
        && getenv('MOCK_CSMS_SEND_RESET') === '1'
        && (($resetSentPath = getenv('MOCK_CSMS_RESET_SENT_PATH') ?: '') === '' || !is_file($resetSentPath))) {
        if (getenv('MOCK_CSMS_SEND_NETWORK_PROFILE') === '1') {
            configureNetworkProfile($client, $call[1]);
        }

        markResetSent($resetSentPath);
        sendResetCall($client, 'mock-csms-reset-' . $call[1], getenv('MOCK_CSMS_RESET_TYPE') ?: 'Immediate');
    }
}

function configureNetworkProfile($client, string $bootMessageId): void
{
    $profileUrl = getenv('MOCK_CSMS_NETWORK_PROFILE_URL') ?: '';
    $profileCallId = 'mock-csms-network-profile-' . $bootMessageId;
    $profileCall = json_encode([2, $profileCallId, 'SetNetworkProfile', [
        'configurationSlot' => 1,
        'connectionData' => [
            'ocppVersion' => 'OCPP20',
            'ocppTransport' => 'JSON',
            'ocppCsmsUrl' => $profileUrl,
            'messageTimeout' => 8,
            'securityProfile' => (int) (getenv('MOCK_CSMS_NETWORK_PROFILE_SECURITY') ?: 1),
            'ocppInterface' => 'Wired0',
        ],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $profileCall);
    waitForStationResponse($client, $profileCallId, 'SetNetworkProfile station response');

    $priorityCallId = 'mock-csms-network-priority-' . $bootMessageId;
    $priorityCall = json_encode([2, $priorityCallId, 'SetVariables', [
        'setVariableData' => [[
            'component' => ['name' => 'OCPPCommCtrlr'],
            'variable' => ['name' => 'NetworkConfigurationPriority'],
            'attributeType' => 'Actual',
            'attributeValue' => getenv('MOCK_CSMS_NETWORK_PRIORITY') ?: '1,0',
        ]],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $priorityCall);
    waitForStationResponse($client, $priorityCallId, 'Network priority station response');

    $retrySettingsCallId = 'mock-csms-network-retry-settings-' . $bootMessageId;
    $retrySettingsCall = json_encode([2, $retrySettingsCallId, 'SetVariables', [
        'setVariableData' => [[
            'component' => ['name' => 'OCPPCommCtrlr'],
            'variable' => ['name' => 'NetworkProfileConnectionAttempts'],
            'attributeType' => 'Actual',
            'attributeValue' => getenv('MOCK_CSMS_NETWORK_PROFILE_ATTEMPTS') ?: '3',
        ], [
            'component' => ['name' => 'OCPPCommCtrlr'],
            'variable' => ['name' => 'RetryBackOffWaitMinimum'],
            'attributeType' => 'Actual',
            'attributeValue' => '1',
        ], [
            'component' => ['name' => 'OCPPCommCtrlr'],
            'variable' => ['name' => 'RetryBackOffRandomRange'],
            'attributeType' => 'Actual',
            'attributeValue' => '0',
        ]],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $retrySettingsCall);
    waitForStationResponse($client, $retrySettingsCallId, 'Network retry settings station response');
}

function triggerTransactionEventAfterStart($client, string $payload, array $call, MockCsmsSession $session): void
{
    if (($call[3]['eventType'] ?? null) === 'Started'
        && !$session->triggerTransactionEventSent
        && getenv('MOCK_CSMS_SEND_TRIGGER_TRANSACTION_EVENT') === '1') {
        $session->triggerTransactionEventSent = true;
        $triggerCallId = 'mock-csms-trigger-transaction-event-' . $call[1];
        $triggerCall = json_encode([2, $triggerCallId, 'TriggerMessage', [
            'requestedMessage' => 'TransactionEvent',
            'evse' => ['id' => 1, 'connectorId' => 1],
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        fwrite(STDOUT, 'TriggerMessage CSMS call: ' . $triggerCall . "\n");
        writeFrame($client, 0x1, $triggerCall);
        $triggerResponseReceived = false;
        $triggeredEventReceived = false;
        while (!$triggerResponseReceived || !$triggeredEventReceived) {
            $stationMessageFrame = readOcppMessage($client);
            if ($stationMessageFrame === null) {
                break;
            }
            [$stationMessagePayload, $stationMessage] = $stationMessageFrame;

            if (in_array($stationMessage[0] ?? null, [3, 4], true)
                && ($stationMessage[1] ?? null) === $triggerCallId) {
                fwrite(STDOUT, 'TriggerMessage station response: ' . $stationMessagePayload . "\n");
                $triggerResponseReceived = true;
                if (($stationMessage[0] ?? null) === 4) {
                    break;
                }

                continue;
            }

            if (($stationMessage[0] ?? null) === 2 && ($stationMessage[2] ?? null) === 'TransactionEvent') {
                fwrite(STDOUT, 'TriggerMessage transaction event: ' . $stationMessagePayload . "\n");
                $payload = $stationMessage[3] ?? [];
                if (($payload['eventType'] ?? null) === 'Updated' && ($payload['triggerReason'] ?? null) === 'Trigger') {
                    $triggeredEventReceived = true;
                }

                sendStationCallResult($client, $stationMessage[1], new stdClass());
            } elseif (($stationMessage[0] ?? null) === 2 && ($stationMessage[2] ?? null) === 'StatusNotification') {
                sendStationCallResult($client, $stationMessage[1], new stdClass());
            }
        }
    }
}

function changeAvailabilityAfterBoot($client, array $call, array $result, MockCsmsSession $session): void
{
    $availabilitySentPath = getenv('MOCK_CSMS_CHANGE_AVAILABILITY_SENT_PATH') ?: '';
    if (($result['status'] ?? null) === 'Accepted'
        && !$session->changeAvailabilitySent
        && ($availabilitySentPath === '' || !is_file($availabilitySentPath))
        && getenv('MOCK_CSMS_SEND_CHANGE_AVAILABILITY') === '1') {
        $session->changeAvailabilitySent = true;
        if ($availabilitySentPath !== '') {
            file_put_contents($availabilitySentPath, 'sent', LOCK_EX);
        }
        $changeAvailabilityCallId = 'mock-csms-change-availability-' . $call[1];
        $changeAvailabilityCall = json_encode([2, $changeAvailabilityCallId, 'ChangeAvailability', [
            'evse' => ['id' => 1],
            'operationalStatus' => 'Inoperative',
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $changeAvailabilityCall);
        $requestAnswered = false;
        $statusNotificationReceived = false;
        while ((!$requestAnswered || !$statusNotificationReceived)
            && ($stationResponse = readOcppMessage($client)) !== null) {
            [$stationResponsePayload, $stationMessage] = $stationResponse;

            if (in_array($stationMessage[0] ?? null, [3, 4], true)
                && ($stationMessage[1] ?? null) === $changeAvailabilityCallId) {
                fwrite(STDOUT, 'ChangeAvailability station response: ' . $stationResponsePayload . "\n");
                $requestAnswered = ($stationMessage[2]['status'] ?? null) === 'Accepted';
            } elseif (($stationMessage[0] ?? null) === 2 && ($stationMessage[2] ?? null) === 'StatusNotification') {
                $statusPayload = $stationMessage[3] ?? [];
                if (($statusPayload['connectorStatus'] ?? null) === 'Unavailable') {
                    fwrite(STDOUT, 'ChangeAvailability status notification: ' . $stationResponsePayload . "\n");
                    $statusNotificationReceived = true;
                }

                sendStationCallResult($client, $stationMessage[1], new stdClass());
            } elseif (($stationMessage[0] ?? null) === 2) {
                respondToStationCall($client, $stationMessage);
            }
        }

        $resetSentPath = getenv('MOCK_CSMS_RESET_AFTER_CHANGE_SENT_PATH') ?: '';
        if (getenv('MOCK_CSMS_RESET_AFTER_CHANGE_AVAILABILITY') === '1'
            && ($resetSentPath === '' || !is_file($resetSentPath))) {
            markResetSent($resetSentPath);
            sendResetCall($client, 'mock-csms-reset-after-availability-' . $call[1], getenv('MOCK_CSMS_RESET_TYPE') ?: 'Immediate');
        }
    }
}

function runConfiguredServerCalls($client, array $call, array $result, MockCsmsSession $session): void
{
    if (($result['status'] ?? null) !== 'Accepted'
        || $session->serverCallSent
        || getenv('MOCK_CSMS_SEND_CALL') !== '1') {
        return;
    }

    $session->serverCallSent = true;
    $bootCallId = $call[1];
    requestLocalListVersion($client, $bootCallId);
    sendLocalAuthorizationList($client, $bootCallId);
    configureRemoteStartAuthorization($client, $bootCallId);
    configureMeterTestSettings($client, $bootCallId);
    sendConfiguredFirmwareUpdate($client, $bootCallId);
    sendConfiguredCertificateFlow($client, $bootCallId);
    runRemoteStartScenario($client, $call, $session);
}

function sendConfiguredFirmwareUpdate($client, string $bootCallId): void
{
    $firmwareJson = getenv('MOCK_CSMS_UPDATE_FIRMWARE_JSON');
    if (!is_string($firmwareJson) || $firmwareJson === '') {
        return;
    }

    $sentPath = getenv('MOCK_CSMS_UPDATE_FIRMWARE_SENT_PATH') ?: '';
    if ($sentPath !== '' && is_file($sentPath)) {
        return;
    }
    if ($sentPath !== '') {
        $sentDirectory = dirname($sentPath);
        if (!is_dir($sentDirectory)) {
            mkdir($sentDirectory, 0700, true);
        }
        file_put_contents($sentPath, 'sent', LOCK_EX);
    }

    $configuredFirmware = json_decode($firmwareJson, true);
    if (!is_array($configuredFirmware)) {
        return;
    }

    if (array_is_list($configuredFirmware)) {
        $requests = $configuredFirmware;
    } elseif (isset($configuredFirmware['requestId'], $configuredFirmware['firmware'])) {
        $requests = [$configuredFirmware];
    } else {
        $requests = [[
            'requestId' => 91,
            'firmware' => $configuredFirmware,
        ]];
    }
    foreach ($requests as $index => $request) {
        if (!is_array($request) || !is_int($request['requestId'] ?? null) || !is_array($request['firmware'] ?? null)) {
            continue;
        }
        $messageId = 'mock-csms-update-firmware-' . $bootCallId . '-' . $index;
        $call = json_encode([2, $messageId, 'UpdateFirmware', [
            'requestId' => $request['requestId'],
            'firmware' => $request['firmware'],
            'retries' => 0,
            'retryInterval' => 0,
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        fwrite(STDOUT, 'UpdateFirmware CSMS call: ' . $call . "\n");
        writeFrame($client, 0x1, $call);
        waitForStationResponse($client, $messageId, 'UpdateFirmware station response');
        $waitForStatus = $request['waitForStatus'] ?? null;
        if (is_string($waitForStatus) && $waitForStatus !== '') {
            waitForFirmwareStatus($client, $request['requestId'], $waitForStatus);
        }
    }
}

function waitForFirmwareStatus($client, int $requestId, string $status): void
{
    $deadline = microtime(true) + 20;
    while (microtime(true) < $deadline) {
        $read = [$client];
        $write = [];
        $except = [];
        $ready = @stream_select($read, $write, $except, 0, 100_000);
        if ($ready === false) {
            return;
        }
        if ($ready === 0) {
            continue;
        }

        $response = readOcppMessage($client);
        if ($response === null) {
            return;
        }

        [$payload, $message] = $response;
        if (($message[0] ?? null) === 2) {
            fwrite(STDOUT, "OCPP in: {$payload}\n");
            respondToStationCall($client, $message);
            $firmwareStatus = $message[3] ?? [];
            if (($message[2] ?? null) === 'FirmwareStatusNotification'
                && ($firmwareStatus['requestId'] ?? null) === $requestId
                && ($firmwareStatus['status'] ?? null) === $status) {
                return;
            }
        }
    }

    throw new RuntimeException("Timed out waiting for firmware request {$requestId} to reach {$status}.");
}

function sendConfiguredCertificateFlow($client, string $bootCallId): void
{
    $certificatePath = getenv('MOCK_CSMS_CERTIFICATE_PATH') ?: '';
    if ($certificatePath === '' || !is_file($certificatePath)) {
        return;
    }

    $sentPath = getenv('MOCK_CSMS_CERTIFICATE_SENT_PATH') ?: '';
    if ($sentPath !== '' && is_file($sentPath)) {
        return;
    }
    if ($sentPath !== '') {
        $sentDirectory = dirname($sentPath);
        if (!is_dir($sentDirectory)) {
            mkdir($sentDirectory, 0700, true);
        }
        file_put_contents($sentPath, 'sent', LOCK_EX);
    }

    $certificate = file_get_contents($certificatePath);
    if (!is_string($certificate)) {
        return;
    }

    $prefix = 'mock-csms-certificate-' . $bootCallId;
    sendServerCallAndWait($client, $prefix . '-invalid-install', 'InstallCertificate', [
        'certificateType' => 'CSMSRootCertificate',
        'certificate' => 'not-a-certificate',
    ], 'Invalid InstallCertificate station response');
    sendServerCallAndWait($client, $prefix . '-get-after-invalid', 'GetInstalledCertificateIds', [
        'certificateType' => ['CSMSRootCertificate'],
    ], 'Get after invalid certificate station response');
    sendServerCallAndWait($client, $prefix . '-install-csms', 'InstallCertificate', [
        'certificateType' => 'CSMSRootCertificate',
        'certificate' => $certificate,
    ], 'Install CSMSRootCertificate station response');
    sendServerCallAndWait($client, $prefix . '-install-manufacturer', 'InstallCertificate', [
        'certificateType' => 'ManufacturerRootCertificate',
        'certificate' => $certificate,
    ], 'Install ManufacturerRootCertificate station response');

    $csmsCertificates = sendServerCallAndWait($client, $prefix . '-get-csms', 'GetInstalledCertificateIds', [
        'certificateType' => ['CSMSRootCertificate'],
    ], 'Get CSMSRootCertificate station response');
    sendServerCallAndWait($client, $prefix . '-get-manufacturer', 'GetInstalledCertificateIds', [
        'certificateType' => ['ManufacturerRootCertificate'],
    ], 'Get ManufacturerRootCertificate station response');
    sendServerCallAndWait($client, $prefix . '-get-both', 'GetInstalledCertificateIds', [
        'certificateType' => ['CSMSRootCertificate', 'ManufacturerRootCertificate'],
    ], 'Get both root certificates station response');
    sendServerCallAndWait($client, $prefix . '-get-all', 'GetInstalledCertificateIds', new stdClass(), 'Get all certificates station response');
    sendServerCallAndWait($client, $prefix . '-get-missing', 'GetInstalledCertificateIds', [
        'certificateType' => ['MORootCertificate'],
    ], 'Get missing certificate station response');

    $hashData = $csmsCertificates[2]['certificateHashDataChain'][0]['certificateHashData'] ?? null;
    if (!is_array($hashData)) {
        return;
    }
    sendServerCallAndWait($client, $prefix . '-delete', 'DeleteCertificate', [
        'certificateHashData' => $hashData,
    ], 'Delete CSMSRootCertificate station response');
    sendServerCallAndWait($client, $prefix . '-get-after-delete', 'GetInstalledCertificateIds', [
        'certificateType' => ['CSMSRootCertificate'],
    ], 'Get deleted certificate station response');
    $unknownHashData = $hashData;
    $unknownHashData['serialNumber'] = 'FF';
    sendServerCallAndWait($client, $prefix . '-delete-missing', 'DeleteCertificate', [
        'certificateHashData' => $unknownHashData,
    ], 'Delete missing certificate station response');
}

function sendServerCallAndWait($client, string $messageId, string $action, mixed $payload, string $label): ?array
{
    $call = json_encode([2, $messageId, $action, $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    fwrite(STDOUT, $label . ' CSMS call: ' . $call . "\n");
    writeFrame($client, 0x1, $call);

    return waitForStationResponse($client, $messageId, $label);
}

function requestLocalListVersion($client, string $bootCallId): void
{
    if (getenv('MOCK_CSMS_SEND_LOCAL_LIST_VERSION') !== '1') {
        return;
    }

    $messageId = 'mock-csms-local-list-version-' . $bootCallId;
    $call = json_encode([2, $messageId, 'GetLocalListVersion', new stdClass()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $call);
    waitForStationResponse($client, $messageId, 'GetLocalListVersion station response');
}

function sendLocalAuthorizationList($client, string $bootCallId): void
{
    if (getenv('MOCK_CSMS_SEND_LOCAL_LIST') !== '1') {
        return;
    }

    $messageId = 'mock-csms-send-local-list-' . $bootCallId;
    $call = json_encode([2, $messageId, 'SendLocalList', [
        'versionNumber' => 1,
        'updateType' => 'Full',
        'localAuthorizationList' => [[
            'idToken' => ['idToken' => 'MOCK-LOCAL-1', 'type' => 'ISO14443'],
            'idTokenInfo' => ['status' => 'Accepted'],
        ]],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $call);
    waitForStationResponse($client, $messageId, 'SendLocalList station response');

    $versionCallId = 'mock-csms-local-list-version-after-update-' . $bootCallId;
    $versionCall = json_encode([2, $versionCallId, 'GetLocalListVersion', new stdClass()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $versionCall);
    waitForStationResponse($client, $versionCallId, 'GetLocalListVersion after SendLocalList station response');
}

function configureRemoteStartAuthorization($client, string $bootCallId): void
{
    $serverCallId = 'mock-csms-call-' . $bootCallId;
    $serverCall = json_encode([2, $serverCallId, 'GetVariables', [
        'getVariableData' => [[
            'component' => ['name' => 'AuthCtrlr'],
            'variable' => ['name' => 'AuthorizeRemoteStart'],
        ]],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $serverCall);
    waitForStationResponse($client, $serverCallId, 'Station response');

    $setVariableCallId = 'mock-csms-set-call-' . $bootCallId;
    $setVariableCall = json_encode([2, $setVariableCallId, 'SetVariables', [
        'setVariableData' => [[
            'component' => ['name' => 'AuthCtrlr'],
            'variable' => ['name' => 'AuthorizeRemoteStart'],
            'attributeType' => 'Actual',
            'attributeValue' => 'true',
        ]],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $setVariableCall);
    waitForStationResponse($client, $setVariableCallId, 'SetVariables station response');
}

function configureMeterTestSettings($client, string $bootCallId): void
{
    if (getenv('MOCK_CSMS_SET_METER_SETTINGS') === '1') {
        $meterSettingsCallId = 'mock-csms-meter-settings-' . $bootCallId;
        $customData = ['vendorId' => 'com.example.ocpp-test', 'testCase' => 'TC_P_03'];
        $meterSettingsCall = json_encode([2, $meterSettingsCallId, 'SetVariables', [
            'customData' => $customData,
            'setVariableData' => [[
                'customData' => $customData,
                'component' => ['name' => 'SampledDataCtrlr', 'customData' => $customData],
                'variable' => ['name' => 'TxUpdatedInterval', 'customData' => $customData],
                'attributeValue' => '1',
            ], [
                'component' => ['name' => 'SampledDataCtrlr'],
                'variable' => ['name' => 'TxUpdatedMeasurands'],
                'attributeValue' => 'Energy.Active.Import.Register',
            ], [
                'component' => ['name' => 'SampledDataCtrlr'],
                'variable' => ['name' => 'TxStartedMeasurands'],
                'attributeValue' => '',
            ], [
                'component' => ['name' => 'SampledDataCtrlr'],
                'variable' => ['name' => 'TxEndedMeasurands'],
                'attributeValue' => 'Energy.Active.Import.Register',
            ], [
                'component' => ['name' => 'SampledDataCtrlr'],
                'variable' => ['name' => 'TxEndedInterval'],
                'attributeValue' => '1',
            ], [
                'component' => ['name' => 'OCPPCommCtrlr'],
                'variable' => ['name' => 'RetryBackOffWaitMinimum'],
                'attributeValue' => '1',
            ], [
                'component' => ['name' => 'OCPPCommCtrlr'],
                'variable' => ['name' => 'RetryBackOffRandomRange'],
                'attributeValue' => '0',
            ], [
                'component' => ['name' => 'OCPPCommCtrlr'],
                'variable' => ['name' => 'RetryBackOffRepeatTimes'],
                'attributeValue' => '0',
            ]],
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $meterSettingsCall);
        waitForStationResponse($client, $meterSettingsCallId, 'Meter settings station response');
    }
}

function sendConfiguredDiagnosticsFlow($client, string $bootCallId, MockCsmsSession $session): void
{
    if (getenv('MOCK_CSMS_SEND_DIAGNOSTICS_FLOW') !== '1' || $session->diagnosticsSent) {
        return;
    }
    $session->diagnosticsSent = true;

    $listCallId = 'mock-csms-diagnostics-list-' . $bootCallId;
    $listCall = json_encode([2, $listCallId, 'SendLocalList', [
        'versionNumber' => 1,
        'updateType' => 'Full',
        'localAuthorizationList' => [[
            'idToken' => ['idToken' => 'diagnostics-rfid', 'type' => 'ISO14443'],
            'idTokenInfo' => ['status' => 'Accepted'],
        ]],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $listCall);
    waitForStationResponse($client, $listCallId, 'Diagnostics SendLocalList station response');

    $customData = ['vendorId' => 'com.example.octt', 'traceId' => 'core-custom-data'];
    $setCustomCallId = 'mock-csms-custom-data-set-' . $bootCallId;
    $setCustomCall = json_encode([2, $setCustomCallId, 'SetVariables', [
        'customData' => $customData,
        'setVariableData' => [[
            'customData' => $customData,
            'component' => ['name' => 'OCPPCommCtrlr', 'customData' => $customData],
            'variable' => ['name' => 'OfflineThreshold', 'customData' => $customData],
            'attributeValue' => '200',
        ]],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $setCustomCall);
    waitForStationResponse($client, $setCustomCallId, 'CustomData SetVariables station response');

    $getCustomCallId = 'mock-csms-custom-data-get-' . $bootCallId;
    $getCustomCall = json_encode([2, $getCustomCallId, 'GetVariables', [
        'customData' => $customData,
        'getVariableData' => [[
            'customData' => $customData,
            'component' => ['name' => 'OCPPCommCtrlr', 'customData' => $customData],
            'variable' => ['name' => 'OfflineThreshold', 'customData' => $customData],
        ]],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $getCustomCall);
    waitForStationResponse($client, $getCustomCallId, 'CustomData GetVariables station response');

    foreach ([
        ['requestId' => 270, 'report' => true, 'clear' => false, 'idToken' => ['idToken' => 'diagnostics-rfid', 'type' => 'ISO14443']],
        ['requestId' => 271, 'report' => true, 'clear' => false, 'idToken' => ['idToken' => 'missing-rfid', 'type' => 'ISO14443']],
        ['requestId' => 272, 'report' => true, 'clear' => true, 'idToken' => ['idToken' => 'diagnostics-rfid', 'type' => 'ISO14443']],
    ] as $request) {
        $messageId = 'mock-csms-customer-information-' . $request['requestId'];
        $call = json_encode([2, $messageId, 'CustomerInformation', $request], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        fwrite(STDOUT, 'CustomerInformation CSMS call: ' . $call . "\n");
        writeFrame($client, 0x1, $call);
        $response = waitForStationResponse($client, $messageId, 'CustomerInformation station response');
        if (($response[2]['status'] ?? null) === 'Accepted') {
            waitForCustomerInformationNotification($client, $request['requestId']);
        }
    }

    $clearWithoutReportCallId = 'mock-csms-customer-information-list-clear-' . $bootCallId;
    $clearWithoutReportCall = json_encode([2, $clearWithoutReportCallId, 'SendLocalList', [
        'versionNumber' => 2,
        'updateType' => 'Full',
        'localAuthorizationList' => [[
            'idToken' => ['idToken' => 'clear-no-report-rfid', 'type' => 'ISO14443'],
            'idTokenInfo' => ['status' => 'Accepted'],
        ]],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $clearWithoutReportCall);
    waitForStationResponse($client, $clearWithoutReportCallId, 'CustomerInformation clear without report list station response');

    foreach ([
        ['requestId' => 273, 'report' => false, 'clear' => true, 'idToken' => ['idToken' => 'clear-no-report-rfid', 'type' => 'ISO14443']],
        ['requestId' => 274, 'report' => true, 'clear' => true, 'idToken' => ['idToken' => 'missing-rfid', 'type' => 'ISO14443']],
        ['requestId' => 275, 'report' => true, 'clear' => false, 'idToken' => ['idToken' => 'diagnostics-rfid', 'type' => 'ISO14443']],
    ] as $request) {
        $messageId = 'mock-csms-customer-information-' . $request['requestId'];
        $call = json_encode([2, $messageId, 'CustomerInformation', $request], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        fwrite(STDOUT, 'CustomerInformation CSMS call: ' . $call . "\n");
        writeFrame($client, 0x1, $call);
        $response = waitForStationResponse($client, $messageId, 'CustomerInformation station response');
        if (($response[2]['status'] ?? null) === 'Accepted' && $request['report']) {
            waitForCustomerInformationNotification($client, $request['requestId']);
        }
    }

    $baseUrl = rtrim((string) (getenv('MOCK_CSMS_LOG_UPLOAD_URL') ?: ''), '/');
    if ($baseUrl === '') {
        throw new RuntimeException('MOCK_CSMS_LOG_UPLOAD_URL is required for the diagnostics integration flow.');
    }
    $successfulUpload = [
        'requestId' => 250,
        'logType' => 'DiagnosticsLog',
        'log' => ['remoteLocation' => $baseUrl . '/success/'],
        'waitForStatuses' => [['requestId' => 250, 'status' => 'Uploading'], ['requestId' => 250, 'status' => 'Uploaded']],
    ];
    $failedUpload = [
        'requestId' => 251,
        'logType' => 'DiagnosticsLog',
        'log' => ['remoteLocation' => $baseUrl . '/fail/'],
        'retries' => 3,
        'retryInterval' => 0,
        'waitForStatuses' => [['requestId' => 251, 'status' => 'Uploading'], ['requestId' => 251, 'status' => 'UploadFailure']],
    ];
    $securityUpload = [
        'requestId' => 252,
        'logType' => 'SecurityLog',
        'log' => ['remoteLocation' => $baseUrl . '/security/'],
        'waitForStatuses' => [['requestId' => 252, 'status' => 'Uploading'], ['requestId' => 252, 'status' => 'Uploaded']],
    ];
    foreach ([$successfulUpload, $failedUpload, $securityUpload] as $request) {
        sendGetLogRequest($client, $bootCallId, $request);
    }

    $firstCanceledRequest = [
        'requestId' => 253,
        'logType' => 'DiagnosticsLog',
        'log' => ['remoteLocation' => $baseUrl . '/fail/'],
        'retries' => 3,
        'retryInterval' => 10,
        'waitForStatuses' => [['requestId' => 253, 'status' => 'Uploading']],
    ];
    sendGetLogRequest($client, $bootCallId, $firstCanceledRequest);
    sendGetLogRequest($client, $bootCallId, [
        'requestId' => 254,
        'logType' => 'DiagnosticsLog',
        'log' => ['remoteLocation' => $baseUrl . '/success/'],
        'expectedResponseStatus' => 'AcceptedCanceled',
        'waitForStatuses' => [
            ['requestId' => 253, 'status' => 'AcceptedCanceled'],
            ['requestId' => 254, 'status' => 'Uploading'],
            ['requestId' => 254, 'status' => 'Uploaded'],
        ],
    ]);

    fwrite(STDOUT, "Diagnostics flow complete.\n");
}

function sendGetLogRequest($client, string $bootCallId, array $request): void
{
    $messageId = 'mock-csms-get-log-' . $bootCallId . '-' . $request['requestId'];
    $payload = array_intersect_key($request, array_flip(['requestId', 'logType', 'log', 'retries', 'retryInterval']));
    $call = json_encode([2, $messageId, 'GetLog', $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    fwrite(STDOUT, 'GetLog CSMS call: ' . $call . "\n");
    writeFrame($client, 0x1, $call);
    $response = waitForStationResponse($client, $messageId, 'GetLog station response');
    $expected = $request['expectedResponseStatus'] ?? 'Accepted';
    if (($response[2]['status'] ?? null) !== $expected) {
        throw new RuntimeException("GetLog request {$request['requestId']} returned an unexpected status.");
    }

    waitForLogStatusNotifications($client, $request['waitForStatuses'] ?? []);
}

function waitForCustomerInformationNotification($client, int $requestId): void
{
    $deadline = microtime(true) + 10;
    while (microtime(true) < $deadline) {
        $response = readOcppMessage($client);
        if ($response === null) {
            throw new RuntimeException("Connection closed waiting for customer information request {$requestId}.");
        }
        [$payload, $message] = $response;
        if (($message[0] ?? null) === 2 && ($message[2] ?? null) === 'NotifyCustomerInformation') {
            fwrite(STDOUT, 'NotifyCustomerInformation CALL: ' . $payload . "\n");
            respondToStationCall($client, $message);
            if (($message[3]['requestId'] ?? null) === $requestId && ($message[3]['tbc'] ?? true) === false) {
                return;
            }
            continue;
        }
        if (($message[0] ?? null) === 2) {
            respondToStationCall($client, $message);
        }
    }

    throw new RuntimeException("Timed out waiting for customer information request {$requestId}.");
}

function waitForLogStatusNotifications($client, array $expectedStatuses): void
{
    $deadline = microtime(true) + 20;
    $next = 0;
    while ($next < count($expectedStatuses) && microtime(true) < $deadline) {
        $response = readOcppMessage($client);
        if ($response === null) {
            throw new RuntimeException('Connection closed while waiting for LogStatusNotification.');
        }
        [$payload, $message] = $response;
        if (($message[0] ?? null) === 2 && ($message[2] ?? null) === 'LogStatusNotification') {
            fwrite(STDOUT, 'LogStatusNotification CALL: ' . $payload . "\n");
            $expected = $expectedStatuses[$next];
            if (($message[3]['requestId'] ?? null) === $expected['requestId']
                && ($message[3]['status'] ?? null) === $expected['status']) {
                $next++;
            }
            respondToStationCall($client, $message);
            continue;
        }
        if (($message[0] ?? null) === 2) {
            respondToStationCall($client, $message);
        }
    }

    if ($next !== count($expectedStatuses)) {
        throw new RuntimeException('Timed out waiting for configured LogStatusNotification sequence.');
    }
}

function runRemoteStartScenario($client, array $call, MockCsmsSession $session): void
{
    $remoteStartSentPath = getenv('MOCK_CSMS_REMOTE_START_SENT_PATH') ?: '';
    if (getenv('MOCK_CSMS_SEND_REMOTE_START') === '1'
        && !$session->remoteStartSent
        && ($remoteStartSentPath === '' || !is_file($remoteStartSentPath))) {
        $session->remoteStartSent = true;
        if ($remoteStartSentPath !== '') {
            file_put_contents($remoteStartSentPath, 'sent', LOCK_EX);
        }

        $remoteTransactionId = sendRemoteStart($client, $call[1]);
        if (!is_string($remoteTransactionId)) {
            return;
        }

        sendAvailabilityChangeAfterRemoteStart($client, $call[1]);
        requestTransactionStatus($client, $call[1], $remoteTransactionId);
        resetAfterRemoteStart($client, $call[1]);
        if (getenv('MOCK_CSMS_EXPECT_REMOTE_START_TIMEOUT') === '1') {
            if (getenv('MOCK_CSMS_SEND_REJECTED_REMOTE_STOP') === '1') {
                requestRejectedRemoteStop($client, $call[1]);
            }
            waitForRemoteStartTimeout($client, $remoteTransactionId);

            return;
        }
        waitForRemoteStartVehicle($client);
        sendRemoteStop($client, $call[1], $remoteTransactionId);
    }
}

function sendRemoteStart($client, string $bootCallId): ?string
{
    $messageId = 'mock-csms-remote-start-' . $bootCallId;
    $call = json_encode([2, $messageId, 'RequestStartTransaction', [
        'remoteStartId' => 42,
        'idToken' => ['idToken' => 'REMOTE-42', 'type' => 'ISO14443'],
        'evseId' => 1,
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $call);
    $requestAccepted = false;
    $transactionStarted = false;
    $transactionId = null;

    while (!$requestAccepted || !$transactionStarted) {
        $response = readOcppMessage($client);
        if ($response === null) {
            return null;
        }

        [$payload, $message] = $response;
        if (($message[0] ?? null) === 3 && ($message[1] ?? null) === $messageId) {
            fwrite(STDOUT, 'RemoteStart station response: ' . $payload . "\n");
            $requestAccepted = ($message[2]['status'] ?? null) === 'Accepted';
        } elseif (($message[0] ?? null) === 2) {
            $action = $message[2] ?? '';
            $request = $message[3] ?? [];
            if ($action === 'TransactionEvent'
                && ($request['eventType'] ?? null) === 'Started'
                && ($request['triggerReason'] ?? null) === 'RemoteStart') {
                $transactionStarted = true;
                $transactionId = $request['transactionInfo']['transactionId'] ?? null;
                fwrite(STDOUT, 'RemoteStart TransactionEvent: ' . $payload . "\n");
            }

            respondToStationCall($client, $message);
        }
    }

    if (getenv('MOCK_CSMS_SEND_UNLOCK_CONNECTOR') === '1') {
        $unlockCallId = 'mock-csms-unlock-connector-' . $bootCallId;
        $unlockCall = json_encode([2, $unlockCallId, 'UnlockConnector', [
            'evseId' => 1,
            'connectorId' => 1,
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $unlockCall);
        waitForStationResponse($client, $unlockCallId, 'UnlockConnector station response');
    }

    return is_string($transactionId) && $requestAccepted ? $transactionId : null;
}

function sendAvailabilityChangeAfterRemoteStart($client, string $bootCallId): void
{
    if (getenv('MOCK_CSMS_SEND_CHANGE_AFTER_REMOTE_START') !== '1') {
        return;
    }

    $messageId = 'mock-csms-pending-availability-' . $bootCallId;
    $request = ['operationalStatus' => 'Inoperative'];
    if (getenv('MOCK_CSMS_CHANGE_AVAILABILITY_STATION') !== '1') {
        $request['evse'] = ['id' => 1];
    }
    $call = json_encode([2, $messageId, 'ChangeAvailability', $request], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $call);
    waitForStationResponse($client, $messageId, 'ChangeAvailability station response');
}

function requestTransactionStatus($client, string $bootCallId, string $transactionId): void
{
    $messageId = 'mock-csms-transaction-status-' . $bootCallId;
    $call = json_encode([2, $messageId, 'GetTransactionStatus', [
        'transactionId' => $transactionId,
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $call);
    waitForStationResponse($client, $messageId, 'GetTransactionStatus station response', [3]);
}

function requestRejectedRemoteStop($client, string $bootCallId): void
{
    $messageId = 'mock-csms-rejected-remote-stop-' . $bootCallId;
    $call = json_encode([2, $messageId, 'RequestStopTransaction', [
        'transactionId' => 'unknown-remote-stop-transaction',
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $call);
    waitForStationResponse($client, $messageId, 'Rejected RemoteStop station response', [3]);
}

function resetAfterRemoteStart($client, string $bootCallId): void
{
    $path = getenv('MOCK_CSMS_RESET_SENT_PATH') ?: '';
    if (getenv('MOCK_CSMS_SEND_RESET_AFTER_REMOTE_START') !== '1'
        || ($path !== '' && is_file($path))) {
        return;
    }

    markResetSent($path);
    sendResetCall($client, 'mock-csms-reset-after-start-' . $bootCallId, getenv('MOCK_CSMS_RESET_TYPE') ?: 'OnIdle');
}

function waitForRemoteStartVehicle($client): void
{
    $continuePath = getenv('MOCK_CSMS_REMOTE_START_CONTINUE_PATH') ?: '';
    $stopBeforePlug = getenv('MOCK_CSMS_REMOTE_STOP_BEFORE_PLUG') === '1';
    if ($continuePath !== '' && !$stopBeforePlug) {
        waitForRemoteStartContinuation($client, $continuePath);
    }
}

function waitForRemoteStartTimeout($client, string $transactionId): void
{
    while (($response = readOcppMessage($client)) !== null) {
        [$payload, $message] = $response;
        if (($message[0] ?? null) !== 2) {
            continue;
        }

        if (($message[2] ?? null) === 'TransactionEvent'
            && ($message[3]['transactionInfo']['transactionId'] ?? null) === $transactionId
            && ($message[3]['eventType'] ?? null) === 'Ended') {
            fwrite(STDOUT, 'RemoteStart timeout TransactionEvent: ' . $payload . "\n");
            respondToStationCall($client, $message);

            return;
        }

        respondToStationCall($client, $message);
    }
}

function sendRemoteStop($client, string $bootCallId, string $transactionId): void
{
    $messageId = 'mock-csms-remote-stop-' . $bootCallId;
    $call = json_encode([2, $messageId, 'RequestStopTransaction', [
        'transactionId' => $transactionId,
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $call);
    $requestAccepted = false;
    $transactionEnded = false;
    $availabilityReported = getenv('MOCK_CSMS_SEND_CHANGE_AFTER_REMOTE_START') !== '1';
    $stopBeforePlug = getenv('MOCK_CSMS_REMOTE_STOP_BEFORE_PLUG') === '1';

    while (!$requestAccepted || !$transactionEnded || !$availabilityReported) {
        $response = readOcppMessage($client);
        if ($response === null) {
            return;
        }

        [$payload, $message] = $response;
        if (($message[0] ?? null) === 3 && ($message[1] ?? null) === $messageId) {
            fwrite(STDOUT, 'RemoteStop station response: ' . $payload . "\n");
            $requestAccepted = ($message[2]['status'] ?? null) === 'Accepted';
        } elseif (($message[0] ?? null) === 2) {
            $action = $message[2] ?? '';
            $request = $message[3] ?? [];
            if ($action === 'StatusNotification' && ($request['connectorStatus'] ?? null) === 'Unavailable') {
                fwrite(STDOUT, 'RemoteStop availability status: ' . $payload . "\n");
                $availabilityReported = true;
            }

            $transactionEnded = $action === 'TransactionEvent'
                && ($stopBeforePlug
                    ? (($request['eventType'] ?? null) === 'Ended'
                        && ($request['transactionInfo']['stoppedReason'] ?? null) === 'Remote')
                    : (($request['eventType'] ?? null) === 'Updated'
                        && ($request['triggerReason'] ?? null) === 'RemoteStop'));
            if ($transactionEnded) {
                fwrite(STDOUT, 'RemoteStop TransactionEvent: ' . $payload . "\n");
            }

            respondToStationCall($client, $message);
        }
    }
}


function sendCallAfterRejectedBoot($client, array $call, array $result): void
{
    if (($result['status'] ?? null) === 'Rejected'
        && getenv('MOCK_CSMS_SEND_REJECTED_CALL') === '1') {
        $serverCallId = 'mock-csms-rejected-call-' . $call[1];
        $serverCall = json_encode([2, $serverCallId, 'GetVariables', [
            'getVariableData' => [[
                'component' => ['name' => 'AuthCtrlr'],
                'variable' => ['name' => 'AuthorizeRemoteStart'],
            ]],
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        writeFrame($client, 0x1, $serverCall);
        waitForStationResponse($client, $serverCallId, 'Rejected station response', [4]);
    }
}

/**
 * Keeps per-connection counters and scenario flags for the mock CSMS.
 */
final class MockCsmsSession
{
    public int $bootNotifications = 0;

    public int $nextOcpp16TransactionId = 1;

    public bool $serverCallSent = false;

    public bool $remoteStartSent = false;

    public bool $ocpp16RemoteStartSent = false;

    public bool $ocpp16RemoteStopSent = false;

    public bool $ocpp16ResetSent = false;

    public ?int $ocpp16ResetTransactionId = null;

    public bool $changeAvailabilitySent = false;

    public bool $triggerTransactionEventSent = false;

    public bool $baseReportSent = false;

    public bool $diagnosticsSent = false;

    public bool $securityProfileDowngradeSent = false;

    public int $statusNotificationCount = 0;

    public int $transactionEventCalls = 0;

    public function __construct(
        public readonly string $stationKey,
        public readonly string $protocolVersion,
        public readonly string $bootCountPath,
        public readonly int $pendingBootCount,
    ) {
    }
}

function readStationCall($client, string $requestLine): ?array
{
    while (true) {
        $frame = readFrame($client);
        if ($frame === null) {
            fwrite(STDOUT, 'Disconnected ' . trim($requestLine) . "\n");
            return null;
        }

        [$opcode, $payload] = $frame;
        if ($opcode === 0x8) {
            writeFrame($client, 0x8, '');
            return null;
        }

        if ($opcode === 0x9) {
            writeFrame($client, 0xA, $payload);
            continue;
        }

        if ($opcode !== 0x1) {
            continue;
        }

        fwrite(STDOUT, "OCPP in: {$payload}\n");
        $call = json_decode($payload, true);
        if (!is_array($call) || ($call[0] ?? null) !== 2 || !is_string($call[1] ?? null)) {
            continue;
        }

        return [$payload, $call];
    }
}

function waitForRemoteStartContinuation($client, string $continuePath): void
{
    while (!is_file($continuePath)) {
        $read = [$client];
        $write = [];
        $except = [];
        $ready = @stream_select($read, $write, $except, 0, 100_000);
        if ($ready === false) {
            throw new RuntimeException('Could not wait for the remote-start vehicle connection.');
        }
        if ($ready === 0) {
            continue;
        }

        $frame = readFrame($client);
        if ($frame === null) {
            return;
        }

        [$opcode, $payload] = $frame;
        if ($opcode === 0x9) {
            writeFrame($client, 0xA, $payload);
            continue;
        }

        $message = decodeStationMessage($frame);
        if ($message === null || ($message[0] ?? null) !== 2 || !is_string($message[1] ?? null)) {
            continue;
        }

        $action = $message[2] ?? '';
        $request = is_array($message[3] ?? null) ? $message[3] : [];
        if ($action === 'TransactionEvent' && ($request['triggerReason'] ?? null) === 'MeterValueClock') {
            fwrite(STDOUT, 'MeterValueClock TransactionEvent: ' . $payload . "\n");
        }
        respondToStationCall($client, $message);
    }
}

function readOcppMessage($client): ?array
{
    while (($frame = readFrame($client)) !== null) {
        $message = decodeStationMessage($frame);
        if ($message !== null) {
            return [$frame[1], $message];
        }
    }

    return null;
}

function decodeStationMessage(array $frame): ?array
{
    if ($frame[0] !== 0x1) {
        return null;
    }

    $message = json_decode($frame[1], true);

    return is_array($message) ? $message : null;
}

function stationCallResult(string $action, mixed $payload = null): array|stdClass
{
    return match ($action) {
        'Heartbeat' => ['currentTime' => gmdate('Y-m-d\\TH:i:s\\Z')],
        'TransactionEvent' => isset($payload['idToken'])
            ? ['idTokenInfo' => ['status' => getenv('MOCK_CSMS_TRANSACTION_EVENT_ID_TOKEN_STATUS') ?: 'Accepted']]
            : new stdClass(),
        default => new stdClass(),
    };
}

function waitForStationResponse($client, string $messageId, string $label, array $responseTypes = [3, 4]): ?array
{
    while (($response = readOcppMessage($client)) !== null) {
        [$payload, $message] = $response;
        if (in_array($message[0] ?? null, $responseTypes, true) && ($message[1] ?? null) === $messageId) {
            fwrite(STDOUT, $label . ': ' . $payload . "\n");

            return $message;
        }

        if (($message[0] ?? null) === 2) {
            fwrite(STDOUT, "OCPP in: {$payload}\n");
            respondToStationCall($client, $message);
        }
    }

    return null;
}

function sendStationCallResult($client, string $messageId, array|stdClass $payload): void
{
    $response = json_encode([3, $messageId, $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $response);
}

function respondToStationCall($client, array $message): void
{
    if (($message[2] ?? null) === 'SecurityEventNotification') {
        fwrite(STDOUT, 'SecurityEventNotification CALL: ' . json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
    }

    sendStationCallResult(
        $client,
        $message[1],
        stationCallResult($message[2] ?? '', $message[3] ?? []),
    );
}

/**
 * @param resource $client
 */
function sendResetCall($client, string $messageId, string $type): void
{
    $call = json_encode([2, $messageId, 'Reset', ['type' => $type]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    writeFrame($client, 0x1, $call);
    waitForStationResponse($client, $messageId, 'Reset station response');
}

function markResetSent(string $path): void
{
    if ($path !== '') {
        file_put_contents($path, 'sent', LOCK_EX);
    }
}

function nextBootStatus(int &$bootNotifications, int $pendingBootCount, string $bootCountPath, string $stationKey): string
{
    $rejectedStation = getenv('MOCK_CSMS_REJECT_STATION') ?: '';
    if ($bootCountPath === '') {
        $bootNotifications++;
        $attempt = $bootNotifications;
    } else {
        $counter = fopen($bootCountPath, 'c+');
        if (!is_resource($counter)) {
            throw new RuntimeException('Could not lock the mock CSMS BootNotification counter.');
        }

        if (!flock($counter, LOCK_EX)) {
            fclose($counter);
            throw new RuntimeException('Could not lock the mock CSMS BootNotification counter.');
        }

        $storedCount = stream_get_contents($counter);
        $counts = json_decode(is_string($storedCount) && $storedCount !== '' ? $storedCount : '{}', true, flags: JSON_THROW_ON_ERROR);
        $attempt = (int) ($counts[$stationKey] ?? 0) + 1;
        $counts[$stationKey] = $attempt;
        ftruncate($counter, 0);
        rewind($counter);
        fwrite($counter, json_encode($counts, JSON_THROW_ON_ERROR));
        fflush($counter);
        flock($counter, LOCK_UN);
        fclose($counter);
    }

    if ($rejectedStation !== ''
        && str_ends_with(rawurldecode($stationKey), $rejectedStation)
        && $attempt === 1) {
        return 'Rejected';
    }

    return $attempt <= $pendingBootCount ? 'Pending' : 'Accepted';
}

function readFrame($stream): ?array
{
    $header = readExact($stream, 2);
    if ($header === null) {
        return null;
    }

    $first = ord($header[0]);
    $second = ord($header[1]);
    $opcode = $first & 0x0f;
    $length = $second & 0x7f;
    if ($length === 126) {
        $extended = readExact($stream, 2);
        if ($extended === null) {
            return null;
        }

        $length = unpack('n', $extended)[1];
    } elseif ($length === 127) {
        $extended = readExact($stream, 8);
        if ($extended === null) {
            return null;
        }

        $size = unpack('Nhigh/Nlow', $extended);
        if ($size['high'] !== 0) {
            return null;
        }

        $length = $size['low'];
    }

    if ($length > 1_048_576) {
        return null;
    }

    $mask = ($second & 0x80) !== 0 ? readExact($stream, 4) : null;
    $payload = readExact($stream, $length);
    if ($payload === null || (($second & 0x80) !== 0 && $mask === null)) {
        return null;
    }

    if (is_string($mask)) {
        for ($index = 0; $index < $length; $index++) {
            $payload[$index] = $payload[$index] ^ $mask[$index % 4];
        }
    }

    return [$opcode, $payload];
}

function readExact($stream, int $length): ?string
{
    $data = '';
    while (strlen($data) < $length) {
        $chunk = fread($stream, $length - strlen($data));
        if (!is_string($chunk) || $chunk === '') {
            return null;
        }

        $data .= $chunk;
    }

    return $data;
}

function writeFrame($stream, int $opcode, string $payload, bool $final = true): void
{
    $length = strlen($payload);
    $frame = chr(($final ? 0x80 : 0) | $opcode);
    if ($length < 126) {
        $frame .= chr($length);
    } elseif ($length <= 0xffff) {
        $frame .= chr(126) . pack('n', $length);
    } else {
        $frame .= chr(127) . pack('N2', 0, $length);
    }

    writeAll($stream, $frame . $payload);
}

function writeAll($stream, string $data): void
{
    $offset = 0;
    while ($offset < strlen($data)) {
        $written = fwrite($stream, substr($data, $offset));
        if ($written === false || $written === 0) {
            return;
        }

        $offset += $written;
    }
}
