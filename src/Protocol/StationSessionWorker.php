<?php

declare(strict_types=1);

namespace ChargerEmulator\Protocol;

use ChargerEmulator\Domain\BaseReportRequestHandler;
use ChargerEmulator\Domain\ChangeAvailabilityRequestHandler;
use ChargerEmulator\Domain\ClearCacheRequestHandler;
use ChargerEmulator\Domain\CertificateManagementManager;
use ChargerEmulator\Domain\CustomerInformationRequestHandler;
use ChargerEmulator\Domain\DataTransferRequestHandler;
use ChargerEmulator\Domain\DeviceModel;
use ChargerEmulator\Domain\FirmwareSignatureException;
use ChargerEmulator\Domain\FirmwareInstallationVerificationException;
use ChargerEmulator\Domain\FirmwareUpdateManager;
use ChargerEmulator\Domain\LogRetrievalManager;
use ChargerEmulator\Domain\GetLocalListVersionRequestHandler;
use ChargerEmulator\Domain\MeterMeasurands;
use ChargerEmulator\Domain\Ocpp16ConfigurationRequestHandler;
use ChargerEmulator\Domain\OutletMap;
use ChargerEmulator\Domain\RemoteStartRequestHandler;
use ChargerEmulator\Domain\RemoteStopRequestHandler;
use ChargerEmulator\Domain\ResetRequestHandler;
use ChargerEmulator\Domain\SendLocalListRequestHandler;
use ChargerEmulator\Domain\SimulatedMeter;
use ChargerEmulator\Domain\SetNetworkProfileRequestHandler;
use ChargerEmulator\Domain\TransactionStatusRequestHandler;
use ChargerEmulator\Domain\TriggerMessageRequestHandler;
use ChargerEmulator\Domain\UnlockConnectorRequestHandler;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;
use ChargerEmulator\Storage\ExchangeRepository;
use ChargerEmulator\Storage\OcppCommandRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\TransactionEventOutboxRepository;
use ChargerEmulator\Storage\ResetRepository;
use ChargerEmulator\Storage\NetworkProfileRepository;
use ChargerEmulator\Storage\LocalAuthorizationListRepository;
use ChargerEmulator\Storage\OfflineStatusRepository;
use ChargerEmulator\Storage\Ocpp16AuthorizationCacheRepository;
use ChargerEmulator\Storage\Ocpp16TransactionMessageRepository;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;
use RuntimeException;
use Throwable;

/**
 * Owns open OCPP connections and executes queued actions outside HTTP requests.
 */
final class StationSessionWorker
{
    /** @var array<int, array{connection:?WebSocketConnection,url:string,connection_timeout:int,username:string,password:string,protocol_version:string,tls_server_name:string,tls_ca_certificate:string,heartbeat_interval:int,next_heartbeat_at:?float,boot_payload:array<string,mixed>,next_boot_at:?float,reconnect_attempt:int,next_reconnect_at:?float,network_profiles:array,network_profile_index:int,network_profile_attempts:int}> */
    private array $sessions = [];

    private readonly TransactionEventDelivery $transactionEventDelivery;

    private readonly MeterValueReporter $meterValueReporter;

    private readonly OutletTransactionManager $outletTransactions;

    private readonly Ocpp16TransactionManager $ocpp16Transactions;

    private readonly LogRetrievalManager $logRetrievals;

    /** @var array<int, true> */
    private array $firmwareUnavailableReported = [];

    /** @var array<int, true> */
    private array $tlsVersionSecurityEventPending = [];

    /** @var array<int, true> */
    private array $tlsCertificateSecurityEventPending = [];

    /** @var array<int, 'Soft'|'Hard'> */
    private array $ocpp16ResetTypes = [];

    public function __construct(
        private readonly ChargerRepository $chargers,
        private readonly ExchangeRepository $logs,
        private readonly OcppCommandRepository $commands,
        private readonly OutletSessionRepository $outletSessions,
        private readonly AvailabilityRepository $availability,
        private readonly ResetRepository $resets,
        private readonly DeviceModelSettingsRepository $deviceModelSettings,
        private readonly TransactionEventOutboxRepository $transactionEvents,
        private readonly WorkspaceSettingsRepository $workspaceSettings,
        private readonly NetworkProfileRepository $networkProfiles,
        private readonly LocalAuthorizationListRepository $authorizationLists,
        private readonly OfflineStatusRepository $offlineStatuses,
        private readonly Ocpp16AuthorizationCacheRepository $authorizationCache,
        private readonly Ocpp16TransactionMessageRepository $transactionMessages,
        private readonly ?FirmwareUpdateManager $firmwareUpdates = null,
        private readonly ?CertificateManagementManager $certificateManagement = null,
    ) {
        $this->transactionEventDelivery = new TransactionEventDelivery(
            $this->transactionEvents,
            $this->outletSessions,
            $this->deviceModelSettings,
            fn (int $chargerId): OcppClient => $this->createOcppClient($chargerId),
            $this->offlineStatuses,
            function (int $chargerId, array $payload, array $response): void {
                $this->outletTransactions->handleTransactionEventResponse($chargerId, $payload, $response);
            },
        );
        $this->meterValueReporter = new MeterValueReporter(
            $this->outletSessions,
            $this->deviceModelSettings,
            $this->transactionEventDelivery,
            fn (int $chargerId): OcppClient => $this->createOcppClient($chargerId),
        );
        $this->outletTransactions = new OutletTransactionManager(
            $this->chargers,
            $this->outletSessions,
            $this->availability,
            $this->resets,
            $this->deviceModelSettings,
            $this->transactionEventDelivery,
            $this->meterValueReporter,
            fn (int $chargerId): bool => $this->firmwareBlocksNewSessions($chargerId),
            fn (int $chargerId): bool => ($this->sessions[$chargerId]['connection'] ?? null) instanceof WebSocketConnection,
            function (int $chargerId, int $evseId, int $connectorId, string $status): void {
                $this->sendStatusNotification($chargerId, $evseId, $connectorId, $status);
            },
        );
        $this->ocpp16Transactions = new Ocpp16TransactionManager(
            $this->chargers,
            $this->commands,
            $this->outletSessions,
            $this->availability,
            $this->resets,
            $this->deviceModelSettings,
            $this->meterValueReporter,
            $this->authorizationCache,
            $this->transactionMessages,
            fn (int $chargerId, string $action, array $payload, ?string $messageId = null): array => $this->createOcppClient($chargerId)->request($action, $payload, $messageId),
            fn (int $chargerId): bool => ($this->sessions[$chargerId]['connection'] ?? null) instanceof WebSocketConnection,
            function (int $chargerId, int $evseId, int $connectorId, string $status): void {
                $this->sendStatusNotification($chargerId, $evseId, $connectorId, $status);
            },
            fn (int $chargerId): bool => $this->firmwareBlocksNewSessions($chargerId),
        );
        $this->logRetrievals = new LogRetrievalManager($this->logs);
    }

    public function run(int $pollMicroseconds = 20_000): never
    {
        $this->commands->recoverInterrupted();
        $this->firmwareUpdates?->recoverInterrupted();
        $this->chargers->resetConnectionStatuses();
        $this->restoreAcceptedSessions();
        while (true) {
            if (!$this->runNextCommand() && !$this->pollOcppSessions()) {
                usleep($pollMicroseconds);
            }
        }
    }

    public function runNextCommand(): bool
    {
        $this->queueDueBootRetries();
        $queuedCommand = $this->commands->claimNext();
        if ($queuedCommand === null) {
            return false;
        }

        $chargerId = $queuedCommand['charger_id'];
        $hadSession = isset($this->sessions[$chargerId])
            && $this->sessions[$chargerId]['connection'] instanceof WebSocketConnection;
        try {
            $this->executeQueuedCommand($queuedCommand);
        } catch (Throwable $exception) {
            if ($exception instanceof TlsVersionException) {
                $this->tlsVersionSecurityEventPending[$chargerId] = true;
            } elseif ($exception instanceof TlsCertificateException) {
                $this->tlsCertificateSecurityEventPending[$chargerId] = true;
            }
            $csmsRejectedMessage = $this->isOcppCallError($exception);
            $retryWaiting = $exception instanceof TransactionEventRetryPendingException;
            if (!$csmsRejectedMessage && !$retryWaiting && $queuedCommand['action'] !== 'BootNotification' && $hadSession) {
                $this->scheduleReconnect($chargerId);
            } elseif (!$csmsRejectedMessage && !$retryWaiting && $queuedCommand['action'] === 'BootNotification' && isset($this->sessions[$chargerId])) {
                $this->scheduleReconnect($chargerId);
            } elseif (!$csmsRejectedMessage && !$retryWaiting) {
                unset($this->sessions[$chargerId]);
            }

            $this->logs->record($chargerId, 'system', $queuedCommand['action'], $exception->getMessage());
            if ($queuedCommand['action'] === 'BootNotification') {
                $retryStatus = $queuedCommand['payload']['_retry_status'] ?? null;
                if (is_string($retryStatus) && in_array($retryStatus, ['Pending', 'Rejected'], true)) {
                    $retryAt = gmdate(DATE_ATOM, time() + 300);
                    $this->chargers->setBootStatus($chargerId, $retryStatus, $retryAt);
                } else {
                    $this->chargers->setBootStatus($chargerId, 'Connection failed');
                }
            }
            if (!$csmsRejectedMessage && !$retryWaiting && ($queuedCommand['action'] === 'BootNotification' || $hadSession)) {
                $this->chargers->setConnectionStatus($chargerId, 'Connection failed');
            }

            $this->commands->fail($queuedCommand['id'], $exception->getMessage());
        }

        return true;
    }

    private function executeQueuedCommand(array $command): void
    {
        $chargerId = $command['charger_id'];
        $charger = $this->chargers->get($chargerId);
        if ($charger === null) {
            throw new RuntimeException('The requested charger no longer exists.');
        }

        if ($command['action'] === 'LocalStop') {
            $result = ($charger['protocol_version'] ?? 'ocpp2.0.1') === 'ocpp1.6'
                ? $this->ocpp16Transactions->localStop($chargerId, $command['payload'])
                : $this->outletTransactions->localStop($chargerId, $command['payload']);
            $this->commands->complete($command['id'], $result);

            return;
        }

        if ($command['action'] === 'ColdBoot') {
            $result = $this->coldBoot($chargerId, $charger);
            $this->commands->complete($command['id'], $result);

            return;
        }

        if ($command['action'] === 'Disconnect') {
            unset($this->sessions[$chargerId]);
            $this->chargers->setConnectionStatus($chargerId, 'Not connected');
            $this->commands->complete($command['id'], ['status' => 'Disconnected']);

            return;
        }

        $isOcpp16 = ($charger['protocol_version'] ?? 'ocpp2.0.1') === 'ocpp1.6';
        $isOfflinePhysicalAction = in_array($command['action'], ['PlugIn', 'Unplug'], true)
            && ($this->sessions[$chargerId]['connection'] ?? null) === null
            && ($charger['boot_status'] ?? null) === 'Accepted';
        $isOfflineAuthorization = $isOcpp16 && $command['action'] === 'Authorize'
            && ($this->sessions[$chargerId]['connection'] ?? null) === null
            && ($charger['boot_status'] ?? null) === 'Accepted'
            && $this->deviceModelSettings->get($chargerId, 'LocalAuthorizeOffline') === 'true';
        if (!$isOfflinePhysicalAction && !$isOfflineAuthorization) {
            $this->ensureOcppConnection($chargerId, $charger, $command['action']);
        }
        $outletResult = match ($command['action']) {
            'PlugIn' => $isOcpp16
                ? $this->ocpp16Transactions->plugIn($chargerId, $command['payload'])
                : $this->outletTransactions->plugIn($chargerId, $command['payload']),
            'Unplug' => $isOcpp16
                ? $this->ocpp16Transactions->unplug($chargerId, $command['payload'])
                : $this->outletTransactions->unplug($chargerId, $command['payload']),
            'SetChargingState' => $isOcpp16
                ? $this->ocpp16Transactions->setChargingState($chargerId, $command['payload'])
                : $this->outletTransactions->setChargingState($chargerId, $command['payload']),
            'RemoteStart' => $isOcpp16
                ? $this->ocpp16Transactions->remoteStart($chargerId, $command['payload'])
                : $this->outletTransactions->remoteStart($chargerId, $command['payload']),
            'RemoteStop' => $isOcpp16
                ? $this->ocpp16Transactions->remoteStop($chargerId, $command['payload'])
                : $this->outletTransactions->remoteStop($chargerId, $command['payload']),
            default => null,
        };
        if ($outletResult !== null) {
            $this->commands->complete($command['id'], $outletResult);

            return;
        }

        $payload = $command['payload'];
        unset($payload['_retry_status']);
        $requestedOutlet = $payload['_outlet'] ?? null;
        unset($payload['_outlet']);
        if ($command['action'] === 'BootNotification') {
            $payload = $this->bootPayloadForProtocol($chargerId, $charger, $payload);
            $this->sessions[$chargerId]['boot_payload'] = $payload;
        }

        $result = $isOcpp16 && $command['action'] === 'Authorize'
            ? $this->ocpp16Transactions->authorize($chargerId, $payload, is_array($requestedOutlet) ? $requestedOutlet : null)
            : $this->createOcppClient($chargerId)->request($command['action'], $payload);
        if (!$isOcpp16 && $command['action'] === 'Authorize'
            && ($result['idTokenInfo']['status'] ?? null) === 'Accepted'
            && is_array($requestedOutlet)) {
            $this->outletTransactions->attachAuthorizedToken($chargerId, $requestedOutlet, $payload['idToken']);
        }
        if ($command['action'] === 'BootNotification') {
            $this->applyBootNotificationResponse($chargerId, $charger, $result);
        } elseif (($this->sessions[$chargerId]['connection'] ?? null) instanceof WebSocketConnection) {
            $this->chargers->setConnectionStatus($chargerId, 'Connected');
        }

        $this->commands->complete($command['id'], $result);
    }

    private function ensureOcppConnection(int $chargerId, array $charger, string $action): void
    {
        $session = $this->sessions[$chargerId] ?? null;
        if ($session !== null && $session['connection'] === null) {
            $this->refreshSessionNetworkProfiles($chargerId, $charger);
            $session = $this->sessions[$chargerId];
        }
        if ($session === null) {
            $profiles = $this->prioritizedNetworkProfiles($chargerId, $charger);
            $this->sessions[$chargerId] = [
                'connection' => null,
                'url' => '',
                'connection_timeout' => 8,
                'username' => $charger['station_identity'],
                'password' => $charger['csms_password'],
                'protocol_version' => $charger['protocol_version'],
                'tls_server_name' => '',
                'tls_ca_certificate' => '',
                'heartbeat_interval' => 300,
                'next_heartbeat_at' => null,
                'boot_payload' => [],
                'next_boot_at' => null,
                'reconnect_attempt' => 0,
                'next_reconnect_at' => null,
                'network_profiles' => $profiles,
                'network_profile_index' => 0,
                'network_profile_attempts' => 0,
            ];
            $this->selectNetworkProfile($chargerId, 0, $charger);
            $session = $this->sessions[$chargerId];
        }

        $profileEntry = $session['network_profiles'][$session['network_profile_index']];
        $profile = $profileEntry['connectionData'];
        $username = $profileEntry['username'];
        $password = $profileEntry['password'];
        $connectionUrl = $session['url'];
        $tlsSettings = $this->workspaceSettings->getTlsSettings();
        $tlsCaCertificate = $this->tlsTrustBundle($chargerId, $tlsSettings['tls_ca_certificate']);
        if ($session !== null
            && $session['url'] === $connectionUrl
            && $session['username'] === $username
            && $session['password'] === $password
            && $session['protocol_version'] === $charger['protocol_version']
            && $session['tls_server_name'] === $tlsSettings['tls_server_name']
            && $session['tls_ca_certificate'] === ($tlsCaCertificate ?? '')
            && $session['connection'] !== null) {
            return;
        }

        unset($this->sessions[$chargerId]);
        if ($action !== 'BootNotification') {
            throw new RuntimeException('Connect the charger with BootNotification before sending other actions.');
        }

        $this->sessions[$chargerId] = [
            'connection' => null,
            'url' => $connectionUrl,
            'connection_timeout' => $profile['messageTimeout'],
            'username' => $username,
            'password' => $password,
            'protocol_version' => $charger['protocol_version'],
            'tls_server_name' => $tlsSettings['tls_server_name'],
            'tls_ca_certificate' => $tlsCaCertificate ?? '',
            'heartbeat_interval' => 300,
            'next_heartbeat_at' => null,
            'boot_payload' => [],
            'next_boot_at' => null,
            'reconnect_attempt' => 0,
            'next_reconnect_at' => null,
            'network_profiles' => $session['network_profiles'],
            'network_profile_index' => $session['network_profile_index'],
            'network_profile_attempts' => 0,
        ];
        $this->sessions[$chargerId]['connection'] = new WebSocketConnection(
            $connectionUrl,
            timeoutSeconds: $profile['messageTimeout'],
            username: $username,
            password: $password,
            tlsServerName: $tlsSettings['tls_server_name'] !== '' ? $tlsSettings['tls_server_name'] : null,
            tlsCaCertificatePem: $tlsCaCertificate,
            subprotocol: $charger['protocol_version'],
        );
        $activeProfile = $this->sessions[$chargerId]['network_profiles'][$this->sessions[$chargerId]['network_profile_index']];
        $this->networkProfiles->rememberSuccessful($chargerId, $profile, $username, $password);
        $this->deviceModelSettings->set($chargerId, 'ActiveNetworkProfile', (string) $this->activeNetworkProfileSlot($chargerId, $activeProfile));
        if ($charger['protocol_version'] === 'ocpp1.6') {
            $securityProfile = $profile['securityProfile'] ?? null;
            $this->deviceModelSettings->set(
                $chargerId,
                'SecurityProfile',
                (string) (is_int($securityProfile) ? $securityProfile : (str_starts_with($connectionUrl, 'wss://') ? 2 : 1)),
            );
        }
        $this->sendPendingTlsVersionSecurityEvent($chargerId);
        $this->sendPendingTlsCertificateSecurityEvent($chargerId);
    }

    private function queueDueBootRetries(): void
    {
        foreach ($this->chargers->dueBootRetries() as $charger) {
            $chargerId = (int) $charger['id'];
            if ($this->commands->hasPendingBootNotification($chargerId)) {
                continue;
            }

            $payload = [
                'chargingStation' => array_filter([
                    'model' => $charger['model'],
                    'vendorName' => $charger['vendor_name'],
                    'serialNumber' => $charger['serial_number'] !== '' ? $charger['serial_number'] : null,
                ], static fn (mixed $value): bool => $value !== null),
                'reason' => 'PowerUp',
                '_retry_status' => $charger['boot_status'],
            ];
            $this->commands->enqueue($chargerId, 'BootNotification', $payload);
        }
    }

    private function pollOcppSessions(): bool
    {
        foreach ($this->sessions as $chargerId => $session) {
            try {
                if ($session['connection'] === null) {
                    if ($session['next_reconnect_at'] === null || microtime(true) < $session['next_reconnect_at']) {
                        continue;
                    }

                    $charger = $this->chargers->get($chargerId);
                    if ($charger === null) {
                        unset($this->sessions[$chargerId]);

                        return true;
                    }
                    $this->refreshSessionNetworkProfiles($chargerId, $charger);
                    $session = $this->sessions[$chargerId];
                    $tlsSettings = $this->workspaceSettings->getTlsSettings();
                    $tlsCaCertificate = $this->tlsTrustBundle($chargerId, $tlsSettings['tls_ca_certificate']);
                    $this->sessions[$chargerId]['tls_server_name'] = $tlsSettings['tls_server_name'];
                    $this->sessions[$chargerId]['tls_ca_certificate'] = $tlsCaCertificate ?? '';
                    $this->meterValueReporter->resetSchedule($chargerId);
                    $this->sessions[$chargerId]['connection'] = new WebSocketConnection(
                        $session['url'],
                        timeoutSeconds: $session['connection_timeout'],
                        username: $session['username'],
                        password: $session['password'],
                        tlsServerName: $tlsSettings['tls_server_name'] !== '' ? $tlsSettings['tls_server_name'] : null,
                        tlsCaCertificatePem: $tlsCaCertificate,
                        subprotocol: $session['protocol_version'],
                    );
                    $this->sessions[$chargerId]['reconnect_attempt'] = 0;
                    $this->sessions[$chargerId]['next_reconnect_at'] = null;
                    $this->sessions[$chargerId]['network_profile_attempts'] = 0;
                    $profile = $session['network_profiles'][$session['network_profile_index']]['connectionData'];
                    $this->networkProfiles->rememberSuccessful($chargerId, $profile, $session['username'], $session['password']);
                    $this->deviceModelSettings->set(
                        $chargerId,
                        'ActiveNetworkProfile',
                        (string) $this->activeNetworkProfileSlot(
                            $chargerId,
                            $session['network_profiles'][$session['network_profile_index']],
                        ),
                    );
                    if ($session['protocol_version'] === 'ocpp1.6') {
                        $securityProfile = $profile['securityProfile'] ?? null;
                        $this->deviceModelSettings->set(
                            $chargerId,
                            'SecurityProfile',
                            (string) (is_int($securityProfile) ? $securityProfile : (str_starts_with($session['url'], 'wss://') ? 2 : 1)),
                        );
                    }
                    $this->sendPendingTlsVersionSecurityEvent($chargerId);
                    $this->sendPendingTlsCertificateSecurityEvent($chargerId);
                    $this->sessions[$chargerId]['next_heartbeat_at'] = microtime(true) + $session['heartbeat_interval'];
                    $this->chargers->setConnectionStatus($chargerId, 'Connected');
                    $session = $this->sessions[$chargerId];
                }

                if ($session['next_boot_at'] !== null && microtime(true) >= $session['next_boot_at']) {
                    $charger = $this->chargers->get($chargerId);
                    if ($charger === null) {
                        unset($this->sessions[$chargerId]);

                        return true;
                    }

                    $bootNotificationResponse = $this->createOcppClient($chargerId)->request(
                        'BootNotification',
                        $this->bootPayloadForProtocol($chargerId, $charger, $session['boot_payload']),
                    );
                    $this->applyBootNotificationResponse($chargerId, $charger, $bootNotificationResponse);

                    return true;
                }

                $incomingFrameJson = $session['connection']->receiveAvailable();
                if ($incomingFrameJson !== null) {
                    $bootStatus = $this->currentBootStatus($this->chargers->get($chargerId));
                    $this->createOcppClient($chargerId)->answerIncomingCallMessage($incomingFrameJson, $bootStatus);

                    return true;
                }

                if ($session['protocol_version'] === 'ocpp1.6'
                    && ($this->chargers->get($chargerId)['boot_status'] ?? null) === 'Accepted'
                    && $this->ocpp16Transactions->deliverPendingTransactionMessages($chargerId)) {
                    return true;
                }

                if ($this->reportOfflineStatusChanges($chargerId)) {
                    return true;
                }

                if ($this->processLogRetrieval($chargerId)) {
                    return true;
                }

                if ($session['next_heartbeat_at'] !== null && microtime(true) >= $session['next_heartbeat_at']) {
                    $this->sendHeartbeat($chargerId);
                    $interval = $this->sessions[$chargerId]['heartbeat_interval'];
                    $this->sessions[$chargerId]['next_heartbeat_at'] = microtime(true) + $interval;
                    $this->chargers->setConnectionStatus($chargerId, 'Connected');

                    return true;
                }

                if ($this->processFirmwareUpdate($chargerId)) {
                    return true;
                }

                if ($this->reportPendingResetUnavailable($chargerId)) {
                    return true;
                }

                if ($this->processPendingReset($chargerId)) {
                    return true;
                }

                if ($session['protocol_version'] === 'ocpp1.6') {
                    if ($this->ocpp16Transactions->expireRemoteStart($chargerId)
                        || $this->ocpp16Transactions->expireAuthorizationFirstStart($chargerId)) {
                        return true;
                    }
                    if ($this->ocpp16Transactions->sendPeriodicMeterValues($chargerId)) {
                        return true;
                    }
                    if ($this->ocpp16Transactions->sendClockAlignedMeterValues($chargerId)) {
                        return true;
                    }
                } else {
                    if ($this->outletTransactions->expireRemoteStart($chargerId) || $this->outletTransactions->expireAuthorizationFirstStart($chargerId)) {
                        return true;
                    }

                    if ($this->transactionEventDelivery->deliverPending($chargerId)) {
                        return true;
                    }

                    if ($this->meterValueReporter->sendPeriodic($chargerId)) {
                        return true;
                    }

                    if ($this->meterValueReporter->sendClockAligned($chargerId)) {
                        return true;
                    }

                    if ($this->meterValueReporter->sampleTransactionEnd($chargerId)) {
                        return true;
                    }

                    if ($this->transactionEventDelivery->deliverPending($chargerId)) {
                        return true;
                    }
                }

            } catch (Throwable $exception) {
                if ($exception instanceof TlsVersionException) {
                    $this->tlsVersionSecurityEventPending[$chargerId] = true;
                } elseif ($exception instanceof TlsCertificateException) {
                    $this->tlsCertificateSecurityEventPending[$chargerId] = true;
                }
                $this->logs->record($chargerId, 'system', 'Session', $exception->getMessage());
                if (!$this->isOcppCallError($exception) && !($exception instanceof TransactionEventRetryPendingException)) {
                    $this->scheduleReconnect($chargerId);
                    $this->chargers->setConnectionStatus($chargerId, 'Connection failed');
                }

                return true;
            }
        }

        return false;
    }

    private function restoreAcceptedSessions(): void
    {
        foreach ($this->chargers->all() as $charger) {
            $chargerId = (int) $charger['id'];
            $resetReconnecting = $this->resets->isReconnecting($chargerId);
            $firmwareUpdate = $this->firmwareUpdates?->current($chargerId);
            $firmwareRebootPending = ($firmwareUpdate['state'] ?? null) === 'InstallRebooting';
            if (($charger['boot_status'] ?? null) !== 'Accepted' && !$resetReconnecting && !$firmwareRebootPending) {
                continue;
            }
            if (($charger['boot_status'] ?? null) === 'Accepted') {
                $this->offlineStatuses->begin($chargerId);
            }

            $profiles = $this->prioritizedNetworkProfiles($chargerId, $charger);
            $tlsSettings = $this->workspaceSettings->getTlsSettings();
            $this->transactionEvents->markPendingOffline($chargerId);
            $this->sessions[$chargerId] = [
                'connection' => null,
                'url' => '',
                'connection_timeout' => 8,
                'username' => $charger['station_identity'],
                'password' => $charger['csms_password'],
                'protocol_version' => $charger['protocol_version'],
                'tls_server_name' => $tlsSettings['tls_server_name'],
                'tls_ca_certificate' => $tlsSettings['tls_ca_certificate'],
                'heartbeat_interval' => $this->deviceModelSettingInt($chargerId, 'HeartbeatInterval', 300, 1),
                'next_heartbeat_at' => null,
                'boot_payload' => ($resetReconnecting || $firmwareRebootPending)
                    ? $this->resetBootPayload($charger, $firmwareRebootPending ? 'FirmwareUpdate' : 'RemoteReset')
                    : [],
                'next_boot_at' => ($resetReconnecting || $firmwareRebootPending) ? microtime(true) : null,
                'reconnect_attempt' => 1,
                'next_reconnect_at' => microtime(true) + $this->nextReconnectDelay($chargerId, 1),
                'network_profiles' => $profiles,
                'network_profile_index' => 0,
                'network_profile_attempts' => 0,
            ];
            $this->selectNetworkProfile($chargerId, 0, $charger);
            if ($firmwareRebootPending) {
                $this->chargers->setBootStatus($chargerId, 'Not connected');
            }
        }
    }

    private function scheduleReconnect(int $chargerId): void
    {
        if (!isset($this->sessions[$chargerId])) {
            return;
        }

        // If a status exchange failed during a synchronous download or install phase,
        // put that phase back into a schedulable state before this charger reconnects.
        $this->firmwareUpdates?->recoverInterrupted();

        $connectionFailedBeforeOpen = $this->sessions[$chargerId]['connection'] === null;
        $charger = $this->chargers->get($chargerId);
        if (!$connectionFailedBeforeOpen && ($charger['boot_status'] ?? null) === 'Accepted') {
            $this->offlineStatuses->begin($chargerId);
        }
        if ($connectionFailedBeforeOpen) {
            $attempts = $this->sessions[$chargerId]['network_profile_attempts'] + 1;
            $maximumAttempts = $this->deviceModelSettingInt($chargerId, 'NetworkProfileConnectionAttempts', 3, 1);
            if ($attempts >= $maximumAttempts) {
                if ($charger === null) {
                    unset($this->sessions[$chargerId]);

                    return;
                }
                $index = ($this->sessions[$chargerId]['network_profile_index'] + 1)
                    % count($this->sessions[$chargerId]['network_profiles']);
                $this->selectNetworkProfile($chargerId, $index, $charger);
                $attempts = 0;
            }
            $this->sessions[$chargerId]['network_profile_attempts'] = $attempts;
        }

        $this->transactionEvents->markPendingOffline($chargerId);
        $attempt = $this->sessions[$chargerId]['reconnect_attempt'] + 1;
        $this->sessions[$chargerId]['connection'] = null;
        $this->sessions[$chargerId]['reconnect_attempt'] = $attempt;
        $this->sessions[$chargerId]['next_reconnect_at'] = microtime(true) + $this->nextReconnectDelay($chargerId, $attempt);

        $firmwareUpdate = $this->firmwareUpdates?->current($chargerId);
        if (($firmwareUpdate['state'] ?? null) === 'InstallRebooting') {
            $charger = $this->chargers->get($chargerId);
            if ($charger !== null) {
                $this->sessions[$chargerId]['boot_payload'] = $this->resetBootPayload($charger, 'FirmwareUpdate');
                $this->sessions[$chargerId]['next_boot_at'] = $this->sessions[$chargerId]['next_reconnect_at'];
                $this->sessions[$chargerId]['next_heartbeat_at'] = null;
                $this->chargers->setBootStatus($chargerId, 'Not connected');
            }
        }
    }

    private function nextReconnectDelay(int $chargerId, int $attempt): int
    {
        $minimumWait = $this->deviceModelSettingInt($chargerId, 'RetryBackOffWaitMinimum', 5, 1);
        $randomRange = $this->deviceModelSettingInt($chargerId, 'RetryBackOffRandomRange', 5, 0);
        $repeatTimes = $this->deviceModelSettingInt($chargerId, 'RetryBackOffRepeatTimes', 3, 0);
        $randomSeconds = $randomRange === 0 ? 0 : random_int(0, $randomRange);

        return NetworkReconnectBackoff::delaySeconds(
            $minimumWait,
            $randomRange,
            $repeatTimes,
            $attempt,
            $randomSeconds,
        );
    }

    private function prioritizedNetworkProfiles(int $chargerId, array $charger): array
    {
        $priority = $this->deviceModelSettings->get($chargerId, 'NetworkConfigurationPriority') ?? '0';
        $profiles = $this->networkProfiles->prioritized($chargerId, $charger, $priority);
        $profiles = $profiles === [] ? $this->networkProfiles->prioritized($chargerId, $charger, '0') : $profiles;
        foreach ($profiles as &$profile) {
            $profile['password'] = $charger['csms_password'];
            if (($charger['protocol_version'] ?? null) === 'ocpp1.6'
                && $this->deviceModelSettings->get($chargerId, 'SecurityProfile') === '2') {
                $url = $profile['connectionData']['ocppCsmsUrl'] ?? '';
                if (is_string($url)) {
                    $profile['connectionData']['ocppCsmsUrl'] = OcppConnectionUrl::forSecurityProfile($url, 2);
                }
                $profile['connectionData']['securityProfile'] = 2;
            }
        }
        unset($profile);

        return $profiles;
    }

    private function refreshSessionNetworkProfiles(int $chargerId, array $charger): void
    {
        $session = $this->sessions[$chargerId] ?? null;
        if ($session === null) {
            return;
        }

        $selectedSlot = $session['network_profiles'][$session['network_profile_index']]['slot'] ?? null;
        $profiles = $this->prioritizedNetworkProfiles($chargerId, $charger);
        $selectedIndex = 0;
        foreach ($profiles as $index => $profile) {
            if ($profile['slot'] === $selectedSlot) {
                $selectedIndex = $index;
                break;
            }
        }

        $this->sessions[$chargerId]['network_profiles'] = $profiles;
        $this->selectNetworkProfile($chargerId, $selectedIndex, $charger);
    }

    private function basicAuthPasswordUpdateAccepted(array $payload, array $response): bool
    {
        foreach ($payload['setVariableData'] ?? [] as $index => $variable) {
            if (($variable['component']['name'] ?? null) === 'SecurityCtrlr'
                && ($variable['variable']['name'] ?? null) === 'BasicAuthPassword'
                && ($response['setVariableResult'][$index]['attributeStatus'] ?? null) === 'Accepted') {
                return true;
            }
        }

        return false;
    }

    private function acceptedAuthorizationKeyPassword(array $payload, array $response): ?string
    {
        $value = $payload['value'] ?? null;
        if (($response['status'] ?? null) !== 'Accepted'
            || ($payload['key'] ?? null) !== 'AuthorizationKey'
            || !is_string($value)
            || preg_match('/\A(?:[a-fA-F0-9]{2}){16,20}\z/', $value) !== 1) {
            return null;
        }

        $password = hex2bin($value);

        return is_string($password) ? $password : null;
    }

    private function reconnectAfterBasicAuthPasswordChange(int $chargerId): void
    {
        if (!isset($this->sessions[$chargerId])) {
            return;
        }

        $charger = $this->chargers->get($chargerId);
        if ($charger === null) {
            return;
        }

        $password = (string) $charger['csms_password'];
        foreach ($this->sessions[$chargerId]['network_profiles'] as &$profile) {
            $profile['password'] = $password;
        }
        unset($profile);

        $this->sessions[$chargerId]['password'] = $password;
        if (($charger['boot_status'] ?? null) === 'Accepted') {
            $this->offlineStatuses->begin($chargerId);
        }
        $this->sessions[$chargerId]['connection'] = null;
        $this->sessions[$chargerId]['next_reconnect_at'] = microtime(true);
        $this->sessions[$chargerId]['reconnect_attempt'] = 0;
        $this->sessions[$chargerId]['network_profile_attempts'] = 0;
        $this->sessions[$chargerId]['next_heartbeat_at'] = null;
        $this->transactionEvents->markPendingOffline($chargerId);
    }

    private function redactBasicAuthPasswordFromLog(string $direction, string $action, string $message): string
    {
        if ($direction !== 'incoming' || !in_array($action, ['ChangeConfiguration', 'SetVariables'], true)) {
            return $message;
        }

        $frame = json_decode($message, true);
        if (!is_array($frame) || !is_array($frame[3] ?? null)) {
            return '[redacted ' . $action . ' request]';
        }

        if ($action === 'ChangeConfiguration'
            && ($frame[3]['key'] ?? null) === 'AuthorizationKey'
            && array_key_exists('value', $frame[3])) {
            $frame[3]['value'] = '[redacted]';

            return json_encode($frame, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        foreach ($frame[3]['setVariableData'] ?? [] as $index => $variable) {
            if (($variable['component']['name'] ?? null) === 'SecurityCtrlr'
                && ($variable['variable']['name'] ?? null) === 'BasicAuthPassword'
                && array_key_exists('attributeValue', $variable)) {
                $frame[3]['setVariableData'][$index]['attributeValue'] = '[redacted]';
            }
        }

        return json_encode($frame, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function selectNetworkProfile(int $chargerId, int $index, array $charger): void
    {
        $profile = $this->sessions[$chargerId]['network_profiles'][$index];
        $this->sessions[$chargerId]['network_profile_index'] = $index;
        $this->sessions[$chargerId]['url'] = OcppConnectionUrl::fromEndpoint(
            $profile['connectionData']['ocppCsmsUrl'],
            $charger['station_identity'],
        );
        $this->sessions[$chargerId]['connection_timeout'] = $profile['connectionData']['messageTimeout'];
        $this->sessions[$chargerId]['username'] = $profile['username'];
        $this->sessions[$chargerId]['password'] = $profile['password'];
    }

    private function deviceModelSettingInt(int $chargerId, string $variable, int $default, int $minimum): int
    {
        return $this->deviceModelSettings->getInteger($chargerId, $variable, $default, $minimum);
    }

    private function currentBootStatus(?array $charger): ?string
    {
        $bootStatus = $charger['boot_status'] ?? null;

        return is_string($bootStatus) ? $bootStatus : null;
    }

    private function applyBootNotificationResponse(int $chargerId, array $charger, array $bootNotificationResponse): void
    {
        if ($this->resets->isReconnecting($chargerId)) {
            $this->resets->complete($chargerId);
            unset($this->ocpp16ResetTypes[$chargerId]);
        }

        $bootStatus = is_string($bootNotificationResponse['status'] ?? null) ? $bootNotificationResponse['status'] : 'Unknown response';
        $retryIntervalSeconds = $bootNotificationResponse['interval'] ?? 300;
        $retryIntervalSeconds = is_int($retryIntervalSeconds) && $retryIntervalSeconds > 0 ? $retryIntervalSeconds : 300;
        if ($bootStatus === 'Accepted') {
            $this->sessions[$chargerId]['next_boot_at'] = null;
            $this->sessions[$chargerId]['heartbeat_interval'] = $retryIntervalSeconds;
            $this->sessions[$chargerId]['next_heartbeat_at'] = microtime(true) + $retryIntervalSeconds;
            $this->deviceModelSettings->set($chargerId, 'HeartbeatInterval', (string) $retryIntervalSeconds);
            $this->chargers->setBootStatus($chargerId, $bootStatus);
            $this->chargers->setConnectionStatus($chargerId, 'Connected');
            if (($charger['protocol_version'] ?? 'ocpp2.0.1') === 'ocpp1.6') {
                $firmwareUpdate = $this->firmwareUpdates?->current($chargerId);
                if (($firmwareUpdate['state'] ?? null) === 'InstallRebooting') {
                    $this->firmwareUpdates?->complete($chargerId);
                }
                $this->reportAvailableOutlets($chargerId, $charger);
                if (($firmwareUpdate['state'] ?? null) === 'InstallRebooting') {
                    $this->sendFirmwareStatusNotification($chargerId, (int) $firmwareUpdate['request_id'], 'Installed');
                    $this->sendSecurityEventNotification($chargerId, 'FirmwareUpdated');
                }
                unset($this->firmwareUnavailableReported[$chargerId]);
                $this->offlineStatuses->clear($chargerId);

                return;
            }

            $firmwareUpdate = $this->firmwareUpdates?->current($chargerId);
            if (($firmwareUpdate['state'] ?? null) === 'InstallRebooting') {
                $this->sendFirmwareStatusNotification($chargerId, (int) $firmwareUpdate['request_id'], 'Installed');
                $this->sendSecurityEventNotification($chargerId, 'FirmwareUpdated');
                $this->firmwareUpdates?->complete($chargerId);
            }
            $this->reportAvailableOutlets($chargerId, $charger);
            unset($this->firmwareUnavailableReported[$chargerId]);
            $this->offlineStatuses->clear($chargerId);
            $this->sendSecurityEventNotification($chargerId, 'StartupOfTheDevice');

            return;
        }

        $this->sessions[$chargerId]['next_boot_at'] = microtime(true) + $retryIntervalSeconds;
        $retryAt = gmdate(DATE_ATOM, (int) ceil($this->sessions[$chargerId]['next_boot_at']));
        $this->chargers->setBootStatus($chargerId, $bootStatus, $retryAt);
        $this->sessions[$chargerId]['next_heartbeat_at'] = null;
        $this->chargers->setConnectionStatus($chargerId, $bootStatus);
    }

    private function createOcppClient(int $chargerId): OcppClient
    {
        $deviceModel = new DeviceModel(
            $this->outletSessions,
            $this->deviceModelSettings,
            $chargerId,
            $this->availability,
            fn (string $password): mixed => $this->chargers->setCsmsPassword($chargerId, $password),
            fn (array $component, array $variable): ?string => $this->runtimeDeviceModelVariableValue($chargerId, $component, $variable),
            $this->networkProfiles,
            fn (string $priority): bool => $this->canApplyNetworkConfigurationPriority($chargerId, $priority),
            fn (array $_outlet): bool => $this->firmwareBlocksNewSessions($chargerId),
        );
        $baseReport = new BaseReportRequestHandler($deviceModel);
        $changeAvailability = new ChangeAvailabilityRequestHandler($chargerId, $this->availability);
        $remoteStart = new RemoteStartRequestHandler(
            $chargerId,
            $this->outletSessions,
            $this->commands,
            $this->availability,
            $this->resets,
        );
        $remoteStop = new RemoteStopRequestHandler($chargerId, $this->outletSessions, $this->commands);
        $reset = new ResetRequestHandler($chargerId, $this->resets);
        $transactionStatus = new TransactionStatusRequestHandler($chargerId, $this->outletSessions, $this->transactionEvents);
        $triggerMessage = new TriggerMessageRequestHandler(
            $chargerId,
            $this->outletSessions,
            $this->availability,
            $this->resets,
            $this->deviceModelSettings,
        );
        $activeSession = $this->sessions[$chargerId] ?? [];
        $activeSecurityProfile = $activeSession['network_profiles'][$activeSession['network_profile_index']]['connectionData']['securityProfile'] ?? null;
        $networkProfile = new SetNetworkProfileRequestHandler(
            $this->networkProfiles,
            $chargerId,
            is_int($activeSecurityProfile) ? $activeSecurityProfile : null,
        );
        $unlockConnector = new UnlockConnectorRequestHandler($chargerId, $this->outletSessions);
        $dataTransfer = new DataTransferRequestHandler();
        $customerInformation = new CustomerInformationRequestHandler($chargerId, $this->authorizationLists);
        $clearCache = new ClearCacheRequestHandler();
        $localListVersion = new GetLocalListVersionRequestHandler($chargerId, $this->authorizationLists);
        $sendLocalList = new SendLocalListRequestHandler($chargerId, $this->authorizationLists);

        $connection = $this->sessions[$chargerId]['connection'];
        if (!$connection instanceof WebSocketConnection) {
            throw new RuntimeException('The charger is waiting to reconnect to the CSMS.');
        }

        return new OcppClient(
            $connection,
            function (string $direction, string $action, string $message) use ($chargerId): void {
                $this->logs->record(
                    $chargerId,
                    $direction,
                    $action,
                    $this->redactBasicAuthPasswordFromLog($direction, $action, $message),
                );
            },
            function (string $action, array $payload) use ($deviceModel, $baseReport, $changeAvailability, $remoteStart, $remoteStop, $reset, $transactionStatus, $triggerMessage, $networkProfile, $unlockConnector, $dataTransfer, $customerInformation, $clearCache, $localListVersion, $sendLocalList, $chargerId): ?array {
                $charger = $this->chargers->get($chargerId);
                $isOcpp16 = ($charger['protocol_version'] ?? 'ocpp2.0.1') === 'ocpp1.6';
                $deviceModelResponse = $isOcpp16 ? null : $deviceModel->processVariableAction($action, $payload);
                if ($deviceModelResponse !== null) {
                    return $deviceModelResponse;
                }

                if ($isOcpp16 && in_array($action, ['GetConfiguration', 'ChangeConfiguration'], true)) {
                    $configuration = new Ocpp16ConfigurationRequestHandler(
                        $this->deviceModelSettings,
                        $chargerId,
                        (int) ($charger['outlet_count'] ?? 0),
                    );
                    if ($action === 'GetConfiguration') {
                        return $configuration->getConfiguration($payload);
                    }

                    $result = $configuration->changeConfiguration($payload);
                    if (($result['status'] ?? null) === 'Accepted' && ($payload['key'] ?? null) === 'HeartbeatInterval') {
                        $heartbeatInterval = $this->deviceModelSettingInt($chargerId, 'HeartbeatInterval', 300, 1);
                        $this->sessions[$chargerId]['heartbeat_interval'] = $heartbeatInterval;
                        if ($this->sessions[$chargerId]['next_heartbeat_at'] !== null) {
                            $this->sessions[$chargerId]['next_heartbeat_at'] = microtime(true) + $heartbeatInterval;
                        }
                    }

                    return $result;
                }

                if ($isOcpp16 && $action === 'RemoteStartTransaction') {
                    return $this->ocpp16Transactions->requestRemoteStart($chargerId, $payload);
                }

                if ($isOcpp16 && $action === 'RemoteStopTransaction') {
                    return $this->ocpp16Transactions->requestRemoteStop($chargerId, $payload);
                }

                if ($isOcpp16 && $action === 'ChangeAvailability') {
                    $connectorId = $payload['connectorId'] ?? null;
                    $type = $payload['type'] ?? null;
                    if (!is_int($connectorId) || $connectorId < 0
                        || !is_string($type) || !in_array($type, ['Operative', 'Inoperative'], true)) {
                        return ['status' => 'Rejected'];
                    }
                    $availabilityPayload = ['operationalStatus' => $type];
                    if ($connectorId > 0) {
                        if ($charger === null) {
                            return ['status' => 'Rejected'];
                        }
                        $outlet = null;
                        foreach ((new OutletMap((int) $charger['outlet_count'], $charger['outlet_topology']))->outlets() as $candidate) {
                            if ($candidate['number'] === $connectorId) {
                                $outlet = $candidate;
                                break;
                            }
                        }
                        if ($outlet === null) {
                            return ['status' => 'Rejected'];
                        }
                        $availabilityPayload['evse'] = [
                            'id' => $outlet['evse_id'],
                            'connectorId' => $outlet['connector_id'],
                        ];
                    }

                    return $changeAvailability->requestChange($availabilityPayload);
                }

                if ($isOcpp16 && $action === 'UnlockConnector') {
                    $connectorId = $payload['connectorId'] ?? null;
                    if (!is_int($connectorId) || $connectorId < 1 || $charger === null) {
                        return ['status' => 'UnlockFailed'];
                    }
                    $outlet = null;
                    foreach ((new OutletMap((int) $charger['outlet_count'], $charger['outlet_topology']))->outlets() as $candidate) {
                        if ($candidate['number'] === $connectorId) {
                            $outlet = $candidate;
                            break;
                        }
                    }
                    if ($outlet === null) {
                        return ['status' => 'UnlockFailed'];
                    }
                    $result = $unlockConnector->unlock([
                        'evseId' => $outlet['evse_id'],
                        'connectorId' => $outlet['connector_id'],
                    ]);

                    return ['status' => ($result['status'] ?? null) === 'Unlocked' ? 'Unlocked' : 'UnlockFailed'];
                }

                if ($isOcpp16 && $action === 'Reset') {
                    $resetType = $payload['type'] ?? null;
                    if (!in_array($resetType, ['Soft', 'Hard'], true)) {
                        return ['status' => 'Rejected'];
                    }
                    $this->ocpp16ResetTypes[$chargerId] = $resetType;

                    return $reset->requestReset(['type' => 'Immediate']);
                }

                if ($isOcpp16 && $action === 'TriggerMessage') {
                    $requestedMessage = $payload['requestedMessage'] ?? null;
                    if ($requestedMessage === 'TransactionEvent') {
                        return ['status' => 'NotImplemented'];
                    }
                    if (in_array($requestedMessage, ['StatusNotification', 'MeterValues'], true)
                        && array_key_exists('connectorId', $payload)) {
                        $connectorId = $payload['connectorId'];
                        if (!is_int($connectorId) || $connectorId < 0 || $charger === null) {
                            return ['status' => 'Rejected'];
                        }
                        if ($connectorId > 0) {
                            $outlet = null;
                            foreach ((new OutletMap((int) $charger['outlet_count'], $charger['outlet_topology']))->outlets() as $candidate) {
                                if ($candidate['number'] === $connectorId) {
                                    $outlet = $candidate;
                                    break;
                                }
                            }
                            if ($outlet === null) {
                                return ['status' => 'Rejected'];
                            }
                            $payload['evse'] = [
                                'id' => $outlet['evse_id'],
                                'connectorId' => $outlet['connector_id'],
                            ];
                        }
                        unset($payload['connectorId']);
                    }
                }

                if ($action === 'GetBaseReport') {
                    return $baseReport->getBaseReport($payload);
                }

                if ($action === 'SetNetworkProfile') {
                    return $networkProfile->setNetworkProfile($payload);
                }

                if ($action === 'UnlockConnector') {
                    return $unlockConnector->unlock($payload);
                }

                if ($action === 'DataTransfer') {
                    return $dataTransfer->transfer($payload);
                }

                if ($action === 'GetLog') {
                    return $this->logRetrievals->request($chargerId, $payload, $this->sessions[$chargerId]['url'] ?? null);
                }

                if ($isOcpp16 && $action === 'GetDiagnostics') {
                    $response = $this->logRetrievals->requestDiagnostics(
                        $chargerId,
                        $payload,
                        $this->sessions[$chargerId]['url'] ?? null,
                    );
                    $this->logRetrievals->diagnosticsResponseSent($chargerId, $response['fileName']);

                    return $response;
                }

                if ($action === 'CustomerInformation') {
                    return $customerInformation->request($payload);
                }

                if ($action === 'ClearCache') {
                    $response = $clearCache->clear($payload);
                    if ($isOcpp16) {
                        $this->authorizationCache->clearForCharger($chargerId);
                    }

                    return $response;
                }

                if ($action === 'GetLocalListVersion') {
                    return $localListVersion->getVersion($payload);
                }

                if ($action === 'SendLocalList') {
                    return $sendLocalList->send($payload);
                }

                if ($action === 'ChangeAvailability') {
                    return $changeAvailability->requestChange($payload);
                }

                if ($action === 'RequestStartTransaction') {
                    if ($this->firmwareBlocksNewSessions($chargerId)) {
                        return ['status' => 'Rejected'];
                    }

                    return $remoteStart->requestStart($payload);
                }

                if ($action === 'RequestStopTransaction') {
                    return $remoteStop->requestStop($payload);
                }

                if ($action === 'Reset') {
                    return $reset->requestReset($payload);
                }

                if ($action === 'UpdateFirmware' || ($isOcpp16 && $action === 'SignedUpdateFirmware')) {
                    return $this->firmwareUpdates?->requestUpdate($chargerId, $payload);
                }

                if ($action === 'InstallCertificate') {
                    if ($isOcpp16 && ($payload['certificateType'] ?? null) === 'CentralSystemRootCertificate') {
                        $payload['certificateType'] = 'CSMSRootCertificate';
                    }

                    return $this->certificateManagement?->install($chargerId, $payload);
                }

                if ($action === 'GetInstalledCertificateIds') {
                    if ($isOcpp16) {
                        $certificateType = $payload['certificateType'] ?? null;
                        if (!is_string($certificateType)) {
                            return ['status' => 'NotFound'];
                        }
                        if ($certificateType === 'CentralSystemRootCertificate') {
                            $certificateType = 'CSMSRootCertificate';
                        }
                        $response = $this->certificateManagement?->getInstalledCertificateIds($chargerId, [
                            'certificateType' => [$certificateType],
                        ]);
                        if (!is_array($response) || ($response['status'] ?? null) !== 'Accepted') {
                            return ['status' => $response['status'] ?? 'NotFound'];
                        }

                        return [
                            'status' => 'Accepted',
                            'certificateHashData' => array_values(array_map(
                                static fn (array $chain): array => $chain['certificateHashData'],
                                $response['certificateHashDataChain'] ?? [],
                            )),
                        ];
                    }

                    return $this->certificateManagement?->getInstalledCertificateIds($chargerId, $payload);
                }

                if ($action === 'DeleteCertificate') {
                    return $this->certificateManagement?->delete($chargerId, $payload);
                }

                if ($action === 'TriggerMessage') {
                    $bootStatus = ($payload['requestedMessage'] ?? null) === 'BootNotification'
                        ? $this->currentBootStatus($this->chargers->get($chargerId))
                        : null;

                    return $triggerMessage->triggerMessage($payload, $bootStatus);
                }

                return $action === 'GetTransactionStatus' ? $transactionStatus->getTransactionStatus($payload) : null;
            },
            function () use ($chargerId): ?string {
                return $this->currentBootStatus($this->chargers->get($chargerId));
            },
            function (string $action, array $_payload, array $response) use ($baseReport, $changeAvailability, $chargerId, $triggerMessage, $customerInformation): void {
                if ($action === 'SetVariables') {
                    if ($this->basicAuthPasswordUpdateAccepted($_payload, $response)) {
                        $this->reconnectAfterBasicAuthPasswordChange($chargerId);
                    }

                    return;
                }

                if ($action === 'ChangeConfiguration') {
                    $password = $this->acceptedAuthorizationKeyPassword($_payload, $response);
                    if ($password !== null) {
                        $this->chargers->setCsmsPassword($chargerId, $password);
                        $this->reconnectAfterBasicAuthPasswordChange($chargerId);
                    }

                    return;
                }

                if ($action === 'InstallCertificate') {
                    $securityEvent = $this->certificateManagement?->takePendingSecurityEvent();
                    if (is_string($securityEvent)) {
                        $this->sendSecurityEventNotification($chargerId, $securityEvent);
                    }

                    return;
                }

                if ($action === 'Reset') {
                    if (in_array($response['status'] ?? null, ['Accepted', 'Scheduled'], true)) {
                        $this->reportPendingResetUnavailable($chargerId);
                        $this->processPendingReset($chargerId);
                    }

                    return;
                }

                if ($action === 'UpdateFirmware' || $action === 'SignedUpdateFirmware') {
                    $securityEvent = $this->firmwareUpdates?->takePendingSecurityEvent();
                    if (is_string($securityEvent)) {
                        $this->sendSecurityEventNotification($chargerId, $securityEvent);
                    }

                    if (($response['status'] ?? null) === 'Accepted' && $this->firmwareUpdates !== null) {
                        $update = $this->firmwareUpdates->current($chargerId);
                        if ((int) ($update['request_id'] ?? -1) === (int) ($_payload['requestId'] ?? -2)) {
                            $this->sendFirmwareStatusNotification($chargerId, (int) $update['request_id'], 'DownloadScheduled');
                            if ($this->firmwareBlocksNewSessions($chargerId)) {
                                $this->reportFirmwareUnavailable($chargerId);
                            }
                        }
                    }

                    return;
                }

                if ($action === 'GetLog' && in_array($response['status'] ?? null, ['Accepted', 'AcceptedCanceled'], true)) {
                    $this->logRetrievals->acceptedResponse($chargerId, (int) ($_payload['requestId'] ?? -1));
                    $this->sendPendingLogStatusNotifications($chargerId);

                    return;
                }

                if ($action === 'CustomerInformation' && ($response['status'] ?? null) === 'Accepted') {
                    $notifications = $customerInformation->takeNotifications();
                    if ($notifications === []) {
                        $customerInformation->responseSent();
                    }
                    foreach ($notifications as $notification) {
                        $this->createOcppClient($chargerId)->request('NotifyCustomerInformation', $notification);
                    }
                    if ($notifications !== []) {
                        $customerInformation->notificationsSent();
                    }

                    return;
                }

                if ($action === 'TriggerMessage') {
                    if (($response['status'] ?? null) === 'Accepted') {
                        if ($triggerMessage->takeHeartbeatRequest()) {
                            $this->sendHeartbeat($chargerId);
                        }

                        $charger = $this->chargers->get($chargerId);
                        if (($charger['protocol_version'] ?? 'ocpp2.0.1') === 'ocpp1.6') {
                            if ($triggerMessage->takeFirmwareStatusNotificationRequest()) {
                                $update = $this->firmwareUpdates?->current($chargerId);
                                $state = $update['state'] ?? 'Idle';
                                $status = match ($state) {
                                    'DownloadScheduled', 'Downloading', 'Downloaded', 'DownloadFailed',
                                    'InstallationFailed', 'Installing', 'Installed' => $state,
                                    'InstallScheduled' => 'InstallationRequested',
                                    'InstallRebooting' => 'Installing',
                                    default => 'Idle',
                                };
                                $this->createOcppClient($chargerId)->request('FirmwareStatusNotification', ['status' => $status]);
                            }

                            foreach ($triggerMessage->takeStatusNotifications() as $statusNotification) {
                                $this->sendStatusNotification(
                                    $chargerId,
                                    $statusNotification['evseId'],
                                    $statusNotification['connectorId'],
                                    $statusNotification['connectorStatus'],
                                );
                            }

                            if (($_payload['requestedMessage'] ?? null) === 'MeterValues') {
                                $connectorId = is_int($_payload['connectorId'] ?? null) ? $_payload['connectorId'] : null;
                                $this->ocpp16Transactions->sendTriggeredMeterValues($chargerId, $connectorId);
                            }

                            return;
                        }

                        if ($triggerMessage->takeFirmwareStatusNotificationRequest()) {
                            $update = $this->firmwareUpdates?->current($chargerId);
                            if (is_array($update)
                                && is_numeric($update['request_id'] ?? null)
                                && in_array($update['state'] ?? null, [
                                    'DownloadScheduled', 'Downloading', 'Downloaded', 'InstallScheduled', 'Installing', 'InstallRebooting',
                                ], true)) {
                                $this->sendFirmwareStatusNotification($chargerId, (int) $update['request_id'], $update['state']);
                            } else {
                                $this->sendFirmwareStatusNotification($chargerId, null, 'Idle');
                            }
                        }

                        foreach ($triggerMessage->takeStatusNotifications() as $statusNotification) {
                            $this->createOcppClient($chargerId)->request('StatusNotification', $statusNotification);
                        }

                        foreach ($triggerMessage->takeTransactionSessions() as $session) {
                            $this->sendTriggeredTransactionEvent($chargerId, $session);
                        }

                        foreach ($triggerMessage->takeMeterValueRequests() as $meterValueRequest) {
                            $measurands = MeterMeasurands::parse(
                                $this->deviceModelSettings->get($chargerId, 'Measurands') ?? '',
                            ) ?? [];
                            $this->createOcppClient($chargerId)->request('MeterValues', [
                                'evseId' => $meterValueRequest['evse_id'],
                                'meterValue' => $this->meterValueReporter->value(
                                    $meterValueRequest['meter_wh'],
                                    'Trigger',
                                    measurands: $measurands,
                                    powerW: $meterValueRequest['power_w'],
                                ),
                            ]);
                        }
                    }

                    return;
                }

                if ($action === 'GetBaseReport' && ($response['status'] ?? null) === 'Accepted') {
                    $report = $baseReport->takeReport();
                    if ($report !== null) {
                        $this->createOcppClient($chargerId)->request('NotifyReport', $report);
                    }

                    return;
                }

                if ($action !== 'ChangeAvailability') {
                    return;
                }

                foreach ($changeAvailability->takeStatusChanges() as $change) {
                    $this->sendStatusNotification(
                        $chargerId,
                        $change['evse_id'],
                        $change['connector_id'],
                        $change['status'],
                    );
                }
            },
        );
    }

    private function activeNetworkProfileSlot(int $chargerId, array $profile): int
    {
        $slot = $profile['slot'] ?? null;
        if (is_int($slot) && $slot >= 0) {
            return $slot;
        }
        if (is_string($slot) && ctype_digit($slot)) {
            return (int) $slot;
        }

        return $this->deviceModelSettingInt($chargerId, 'ActiveNetworkProfile', 0, 0);
    }

    private function runtimeDeviceModelVariableValue(int $chargerId, array $component, array $variable): ?string
    {
        $componentName = $component['name'] ?? null;
        $variableName = $variable['name'] ?? null;
        if (!is_string($componentName) || !is_string($variableName)) {
            return null;
        }

        if ($componentName === 'SecurityCtrlr') {
            if ($variableName === 'CertificateEntries') {
                return (string) ($this->certificateManagement?->certificateCount($chargerId) ?? 0);
            }
            if ($variableName === 'SecurityProfile') {
                $session = $this->sessions[$chargerId] ?? null;
                $profile = is_array($session)
                    ? ($session['network_profiles'][$session['network_profile_index']]['connectionData']['securityProfile'] ?? null)
                    : null;
                if (is_int($profile)) {
                    return (string) $profile;
                }

                $charger = $this->chargers->get($chargerId);

                return str_starts_with((string) ($charger['csms_url'] ?? ''), 'wss://') ? '2' : '1';
            }
        }

        if ($componentName === 'OCPPCommCtrlr' && $variableName === 'MessageTimeout'
            && ($variable['instance'] ?? null) === 'Default') {
            return (string) ($this->sessions[$chargerId]['connection_timeout'] ?? 8);
        }

        return null;
    }

    private function canApplyNetworkConfigurationPriority(int $chargerId, string $priority): bool
    {
        $currentSecurityProfile = (int) ($this->runtimeDeviceModelVariableValue(
            $chargerId,
            ['name' => 'SecurityCtrlr'],
            ['name' => 'SecurityProfile'],
        ) ?? '1');
        $charger = $this->chargers->get($chargerId);
        if ($charger === null) {
            return false;
        }

        foreach (explode(',', $priority) as $slotValue) {
            $slot = (int) $slotValue;
            $profile = $this->networkProfiles->get($chargerId, $slot);
            $securityProfile = is_int($profile['securityProfile'] ?? null)
                ? $profile['securityProfile']
                : ($slot === 0 && str_starts_with((string) ($charger['csms_url'] ?? ''), 'wss://') ? 2 : 1);
            if ($securityProfile < $currentSecurityProfile || $securityProfile > 2) {
                return false;
            }
            if ($securityProfile > $currentSecurityProfile
                && $this->tlsTrustBundle(
                    $chargerId,
                    $this->workspaceSettings->getTlsSettings()['tls_ca_certificate'],
                ) === null) {
                return false;
            }
        }

        return true;
    }

    private function tlsTrustBundle(int $chargerId, string $workspaceCaCertificate): ?string
    {
        if ($this->certificateManagement !== null) {
            return $this->certificateManagement->csmsTlsTrustBundle($chargerId, $workspaceCaCertificate);
        }

        $workspaceCaCertificate = trim($workspaceCaCertificate);

        return $workspaceCaCertificate === '' ? null : $workspaceCaCertificate;
    }

    private function reportAvailableOutlets(int $chargerId, array $charger): void
    {
        $outlets = (new OutletMap((int) $charger['outlet_count'], $charger['outlet_topology']))->outlets();
        $this->outletSessions->initialize($chargerId, $outlets);
        $this->availability->applyPendingChanges($chargerId);
        if (($charger['protocol_version'] ?? 'ocpp2.0.1') === 'ocpp1.6') {
            $this->sendStatusNotification($chargerId, 0, 0, 'Available');
        }
        foreach ($outlets as $outlet) {
            $session = $this->outletSessions->find($chargerId, $outlet['evse_id'], $outlet['connector_id']);
            $this->sendStatusNotification(
                $chargerId,
                $outlet['evse_id'],
                $outlet['connector_id'],
                $this->availability->connectorStatus(
                    $chargerId,
                    $outlet['evse_id'],
                    $outlet['connector_id'],
                    $session['connector_status'] ?? 'Available',
                ),
            );
        }
    }

    private function reportPendingResetUnavailable(int $chargerId): bool
    {
        $pendingReset = $this->resets->pending($chargerId);
        if ($pendingReset === null || $pendingReset['type'] !== 'OnIdle'
            || $this->resets->isReconnecting($chargerId)
            || $this->resets->unavailableReported($chargerId)) {
            return false;
        }

        foreach ($this->outletSessions->allForCharger($chargerId) as $session) {
            if ($session['connector_status'] === 'Available' && $session['transaction_id'] === null) {
                $this->sendStatusNotification(
                    $chargerId,
                    $session['evse_id'],
                    $session['connector_id'],
                    'Unavailable',
                );
            }
        }

        $this->resets->markUnavailableReported($chargerId);

        return true;
    }

    private function processPendingReset(int $chargerId): bool
    {
        $pendingReset = $this->resets->pending($chargerId);
        if ($pendingReset === null || $this->resets->isReconnecting($chargerId)) {
            return false;
        }

        $activeSessions = array_values(array_filter(
            $this->outletSessions->allForCharger($chargerId),
            static fn (array $session): bool => $session['transaction_id'] !== null,
        ));
        if ($activeSessions !== []) {
            if ($pendingReset['type'] === 'OnIdle') {
                return false;
            }

            if (($this->sessions[$chargerId]['protocol_version'] ?? 'ocpp2.0.1') === 'ocpp1.6') {
                $resetType = $this->ocpp16ResetTypes[$chargerId] ?? 'Hard';
                $this->ocpp16Transactions->stopForReset(
                    $chargerId,
                    $activeSessions[0],
                    $resetType === 'Soft' ? 'SoftReset' : 'HardReset',
                );
            } else {
                $this->outletTransactions->endTransaction($chargerId, $activeSessions[0], 'ImmediateReset', 'ImmediateReset');
            }

            return true;
        }

        if ($this->transactionEvents->hasPending($chargerId)) {
            return false;
        }

        $charger = $this->chargers->get($chargerId);
        if ($charger === null || !isset($this->sessions[$chargerId])) {
            return false;
        }

        $this->resets->markReconnecting($chargerId);
        $this->sessions[$chargerId]['connection'] = null;
        $this->sessions[$chargerId]['network_profiles'] = $this->prioritizedNetworkProfiles($chargerId, $charger);
        $this->sessions[$chargerId]['network_profile_attempts'] = 0;
        $this->selectNetworkProfile($chargerId, 0, $charger);
        $this->sessions[$chargerId]['boot_payload'] = $this->resetBootPayload($charger);
        $this->sessions[$chargerId]['next_boot_at'] = microtime(true);
        $this->sessions[$chargerId]['next_heartbeat_at'] = null;
        $this->sessions[$chargerId]['reconnect_attempt'] = 1;
        $this->sessions[$chargerId]['next_reconnect_at'] = microtime(true) + 0.2;
        $this->chargers->setBootStatus($chargerId, 'Not connected');
        $this->chargers->setConnectionStatus($chargerId, 'Not connected');

        return true;
    }

    private function resetBootPayload(array $charger, string $reason = 'RemoteReset'): array
    {
        return [
            'chargingStation' => array_filter([
                'model' => $charger['model'],
                'vendorName' => $charger['vendor_name'],
                'serialNumber' => $charger['serial_number'] !== '' ? $charger['serial_number'] : null,
                'firmwareVersion' => $this->firmwareVersion((int) $charger['id']),
            ], static fn (mixed $value): bool => $value !== null),
            'reason' => $reason,
        ];
    }

    private function coldBoot(int $chargerId, array $charger): array
    {
        if (($charger['boot_status'] ?? null) !== 'Accepted' || !isset($this->sessions[$chargerId])) {
            throw new RuntimeException('Accept BootNotification before cold booting the charger.');
        }

        $this->scheduleReconnect($chargerId);
        $reconnectAt = microtime(true) + 0.2;
        $this->sessions[$chargerId]['boot_payload'] = $this->resetBootPayload($charger, 'PowerUp');
        $this->sessions[$chargerId]['next_boot_at'] = $reconnectAt;
        $this->sessions[$chargerId]['next_reconnect_at'] = $reconnectAt;
        $this->sessions[$chargerId]['next_heartbeat_at'] = null;
        $this->chargers->setBootStatus($chargerId, 'Not connected');
        $this->chargers->setConnectionStatus($chargerId, 'Not connected');

        return ['status' => 'Restarting'];
    }

    private function sendStatusNotification(int $chargerId, int $evseId, int $connectorId, string $status): void
    {
        if ($status === 'Available' && $this->firmwareBlocksNewSessions($chargerId)) {
            $status = 'Unavailable';
            $this->firmwareUnavailableReported[$chargerId] = true;
        }

        $connection = $this->sessions[$chargerId]['connection'] ?? null;
        if (!$connection instanceof WebSocketConnection) {
            $this->offlineStatuses->markConnectorChanged($chargerId, $evseId, $connectorId);

            return;
        }

        try {
            $charger = $this->chargers->get($chargerId);
            if (($charger['protocol_version'] ?? 'ocpp2.0.1') === 'ocpp1.6') {
                $outlets = (new OutletMap((int) $charger['outlet_count'], $charger['outlet_topology']))->outlets();
                $outletNumber = $connectorId;
                foreach ($outlets as $outlet) {
                    if ($outlet['evse_id'] === $evseId && $outlet['connector_id'] === $connectorId) {
                        $outletNumber = $outlet['number'];
                        break;
                    }
                }
                $outletSession = $this->outletSessions->find($chargerId, $evseId, $connectorId);
                $ocpp16Status = $status === 'Occupied'
                    ? (($outletSession['id_token'] ?? null) === null
                        || ($outletSession['remote_start_pending'] ?? false)
                        || ($outletSession['authorization_pending'] ?? false)
                        ? 'Preparing'
                        : 'Charging')
                    : $status;
                $this->createOcppClient($chargerId)->request('StatusNotification', [
                    'connectorId' => $outletNumber,
                    'errorCode' => 'NoError',
                    'status' => $ocpp16Status,
                    'timestamp' => gmdate(DATE_ATOM),
                ]);

                return;
            }

            $this->createOcppClient($chargerId)->request('StatusNotification', [
                'timestamp' => gmdate(DATE_ATOM),
                'connectorStatus' => $status,
                'evseId' => $evseId,
                'connectorId' => $connectorId,
            ]);
        } catch (Throwable $exception) {
            if (!$this->isOcppCallError($exception)) {
                $this->offlineStatuses->begin($chargerId);
                $this->offlineStatuses->markConnectorChanged($chargerId, $evseId, $connectorId);
            }

            throw $exception;
        }
    }

    private function reportOfflineStatusChanges(int $chargerId): bool
    {
        $pending = $this->offlineStatuses->pending($chargerId);
        $charger = $this->chargers->get($chargerId);
        if ($pending === null
            || !isset($this->sessions[$chargerId])
            || !$this->sessions[$chargerId]['connection'] instanceof WebSocketConnection
            || ($charger['boot_status'] ?? null) !== 'Accepted') {
            return false;
        }

        $threshold = $this->deviceModelSettingInt($chargerId, 'OfflineThreshold', 0, 0);
        $reportAll = microtime(true) - $pending['offline_since'] > $threshold;
        if ($reportAll) {
            $outlets = $this->outletSessions->allForCharger($chargerId);
        } else {
            $outlets = [];
            foreach ($pending['changed_connectors'] as $connector) {
                $outlet = $this->outletSessions->find($chargerId, $connector['evse_id'], $connector['connector_id']);
                if ($outlet !== null) {
                    $outlets[] = $outlet;
                }
            }
        }

        foreach ($outlets as $outlet) {
            $status = $this->availability->connectorStatus(
                $chargerId,
                $outlet['evse_id'],
                $outlet['connector_id'],
                $outlet['connector_status'],
            );
            $this->sendStatusNotification($chargerId, $outlet['evse_id'], $outlet['connector_id'], $status);
        }

        $this->offlineStatuses->clear($chargerId);

        return true;
    }

    private function processLogRetrieval(int $chargerId): bool
    {
        if ($this->sendPendingLogStatusNotifications($chargerId)) {
            return true;
        }

        return $this->logRetrievals->uploadWhenDue($chargerId);
    }

    private function sendPendingLogStatusNotifications(int $chargerId): bool
    {
        $sent = false;
        while (($notification = $this->logRetrievals->takeNextNotification($chargerId)) !== null) {
            if (!array_key_exists('requestId', $notification)) {
                $status = $notification['status'] === 'UploadFailure' ? 'UploadFailed' : $notification['status'];
                $this->createOcppClient($chargerId)->request('DiagnosticsStatusNotification', ['status' => $status]);
            } else {
                $this->createOcppClient($chargerId)->request('LogStatusNotification', $notification);
            }
            $sent = true;
        }

        return $sent;
    }

    private function processFirmwareUpdate(int $chargerId): bool
    {
        if ($this->firmwareUpdates === null) {
            return false;
        }

        $update = $this->firmwareUpdates->current($chargerId);
        $requestId = $update['request_id'];
        $state = $update['state'];
        if (!is_int($requestId) && !is_numeric($requestId)) {
            return false;
        }
        $requestId = (int) $requestId;

        if (isset($this->firmwareUnavailableReported[$chargerId])
            && !$this->firmwareBlocksNewSessions($chargerId)) {
            unset($this->firmwareUnavailableReported[$chargerId]);
            $charger = $this->chargers->get($chargerId);
            if ($charger !== null) {
                $this->reportAvailableOutlets($chargerId, $charger);
            }

            return true;
        }

        if ($state === 'DownloadScheduled' && $this->firmwareUpdates->isDue($update)) {
            if ($this->activeFirmwareBlockingTransactions($chargerId) !== []) {
                if ($this->firmwareBlocksNewSessions($chargerId)) {
                    $this->reportFirmwareUnavailable($chargerId);
                }

                return false;
            }
            if ($this->firmwareBlocksNewSessions($chargerId)) {
                $this->reportFirmwareUnavailable($chargerId);
            }
            if ((int) $update['download_attempts'] > 0) {
                $this->sendFirmwareStatusNotification($chargerId, $requestId, 'DownloadScheduled');
            }
            $this->firmwareUpdates->beginDownload($chargerId);
            $this->sendFirmwareStatusNotification($chargerId, $requestId, 'Downloading');
            try {
                $tlsSettings = $this->workspaceSettings->getTlsSettings();
                $package = $this->firmwareUpdates->downloadAndStore(
                    $chargerId,
                    $tlsSettings['tls_ca_certificate'] !== '' ? $tlsSettings['tls_ca_certificate'] : null,
                );
            } catch (Throwable $exception) {
                $this->firmwareUpdates->fail($chargerId, 'DownloadFailed', $exception->getMessage());
                $this->sendFirmwareStatusNotification($chargerId, $requestId, 'DownloadFailed');
                $this->logs->record($chargerId, 'system', 'UpdateFirmware', $exception->getMessage());

                return true;
            }

            $this->firmwareUpdates->recordDownloadedPackage($chargerId, $package);
            $this->sendFirmwareStatusNotification($chargerId, $requestId, 'Downloaded');
            try {
                $this->firmwareUpdates->verifyDownloadedPackage($chargerId);
            } catch (FirmwareSignatureException $exception) {
                $this->firmwareUpdates->fail($chargerId, 'InvalidSignature', $exception->getMessage());
                $this->sendSecurityEventNotification($chargerId, $exception->securityEventType);
                $this->sendFirmwareStatusNotification($chargerId, $requestId, 'InvalidSignature');
                $this->logs->record($chargerId, 'system', 'UpdateFirmware', $exception->getMessage());

                return true;
            } catch (Throwable $exception) {
                $this->firmwareUpdates->fail($chargerId, 'InvalidSignature', $exception->getMessage());
                $this->sendFirmwareStatusNotification($chargerId, $requestId, 'InvalidSignature');
                $this->logs->record($chargerId, 'system', 'UpdateFirmware', $exception->getMessage());

                return true;
            }

            $this->sendFirmwareStatusNotification($chargerId, $requestId, 'SignatureVerified');
            $installAt = $update['install_at'] === null ? null : (int) $update['install_at'];
            if ($installAt !== null && $installAt > time()) {
                $this->firmwareUpdates->scheduleInstall($chargerId, $installAt);
                $this->sendFirmwareStatusNotification($chargerId, $requestId, 'InstallScheduled');
            }

            return true;
        }

        if (in_array($state, ['Downloaded', 'InstallScheduled'], true)
            && $this->firmwareUpdates->isDue($update)) {
            $activeSessions = array_filter(
                $this->outletSessions->allForCharger($chargerId),
                static fn (array $session): bool => $session['transaction_id'] !== null,
            );
            if ($activeSessions !== []) {
                if ($this->firmwareBlocksNewSessions($chargerId)) {
                    $this->reportFirmwareUnavailable($chargerId);
                }
                if ($state === 'Downloaded') {
                    $this->firmwareUpdates->scheduleInstall($chargerId, time() + 30);
                    $this->sendFirmwareStatusNotification($chargerId, $requestId, 'InstallScheduled');
                } else {
                    $this->firmwareUpdates->scheduleInstall($chargerId, time() + 30);
                }

                return true;
            }

            $this->firmwareUpdates->beginInstall($chargerId, time() + 1);
            $this->sendFirmwareStatusNotification($chargerId, $requestId, 'Installing');

            return true;
        }

        if ($state === 'Installing' && $this->firmwareUpdates->isDue($update)) {
            try {
                $this->firmwareUpdates->prepareReboot($chargerId);
            } catch (FirmwareInstallationVerificationException $exception) {
                $this->firmwareUpdates->fail($chargerId, 'InstallVerificationFailed', $exception->getMessage());
                $this->sendFirmwareStatusNotification($chargerId, $requestId, 'InstallVerificationFailed');
                $this->logs->record($chargerId, 'system', 'UpdateFirmware', $exception->getMessage());

                return true;
            } catch (Throwable $exception) {
                $this->firmwareUpdates->fail($chargerId, 'InstallationFailed', $exception->getMessage());
                $this->sendFirmwareStatusNotification($chargerId, $requestId, 'InstallationFailed');
                $this->logs->record($chargerId, 'system', 'UpdateFirmware', $exception->getMessage());

                return true;
            }

            $this->sendFirmwareStatusNotification($chargerId, $requestId, 'InstallRebooting');
            $this->simulateFirmwareReboot($chargerId);

            return true;
        }

        return false;
    }

    private function firmwareBlocksNewSessions(int $chargerId): bool
    {
        if (($this->deviceModelSettings->get($chargerId, 'AllowNewSessionsPendingFirmwareUpdate') ?? 'false') === 'true'
            || $this->firmwareUpdates === null) {
            return false;
        }

        $update = $this->firmwareUpdates->current($chargerId);
        $state = $update['state'] ?? null;
        if (in_array($state, ['Downloading', 'Downloaded', 'Installing', 'InstallRebooting'], true)) {
            return true;
        }

        if ($state === 'InstallScheduled' && is_string($update['package_sha256'] ?? null)) {
            return true;
        }

        return $state === 'DownloadScheduled' && $this->firmwareUpdates->isDue($update);
    }

    /** @return list<array<string, mixed>> */
    private function activeFirmwareBlockingTransactions(int $chargerId): array
    {
        return array_values(array_filter(
            $this->outletSessions->allForCharger($chargerId),
            static fn (array $session): bool => $session['transaction_id'] !== null,
        ));
    }

    private function reportFirmwareUnavailable(int $chargerId): void
    {
        if (isset($this->firmwareUnavailableReported[$chargerId])) {
            return;
        }

        $charger = $this->chargers->get($chargerId);
        if (($charger['protocol_version'] ?? 'ocpp2.0.1') === 'ocpp1.6') {
            $this->sendStatusNotification($chargerId, 0, 0, 'Unavailable');
        }

        foreach ($this->outletSessions->allForCharger($chargerId) as $session) {
            if ($session['transaction_id'] !== null || $session['connector_status'] !== 'Available') {
                continue;
            }

            $status = $this->availability->connectorStatus(
                $chargerId,
                $session['evse_id'],
                $session['connector_id'],
                $session['connector_status'],
            );
            if ($status === 'Available') {
                $this->sendStatusNotification($chargerId, $session['evse_id'], $session['connector_id'], 'Unavailable');
            }
        }

        $this->firmwareUnavailableReported[$chargerId] = true;
    }

    private function simulateFirmwareReboot(int $chargerId): void
    {
        $charger = $this->chargers->get($chargerId);
        if ($charger === null || !isset($this->sessions[$chargerId])) {
            return;
        }

        $this->sessions[$chargerId]['connection'] = null;
        $this->sessions[$chargerId]['boot_payload'] = $this->resetBootPayload($charger, 'FirmwareUpdate');
        $this->sessions[$chargerId]['next_boot_at'] = microtime(true) + 0.2;
        $this->sessions[$chargerId]['next_heartbeat_at'] = null;
        $this->sessions[$chargerId]['reconnect_attempt'] = 1;
        $this->sessions[$chargerId]['next_reconnect_at'] = microtime(true) + 0.2;
        $this->sessions[$chargerId]['network_profile_attempts'] = 0;
        $this->chargers->setBootStatus($chargerId, 'Not connected');
        $this->chargers->setConnectionStatus($chargerId, 'Not connected');
    }

    private function sendFirmwareStatusNotification(int $chargerId, ?int $requestId, string $status): void
    {
        $payload = ['status' => $status];
        if ($requestId !== null) {
            $payload['requestId'] = $requestId;
        }
        $charger = $this->chargers->get($chargerId);
        $action = ($charger['protocol_version'] ?? 'ocpp2.0.1') === 'ocpp1.6'
            ? 'SignedFirmwareStatusNotification'
            : 'FirmwareStatusNotification';
        $this->createOcppClient($chargerId)->request($action, $payload);
    }

    private function firmwareVersion(int $chargerId): string
    {
        return $this->firmwareUpdates?->firmwareVersion($chargerId) ?? '1.0.0';
    }

    private function bootPayloadForProtocol(int $chargerId, array $charger, array $payload): array
    {
        if (($charger['protocol_version'] ?? 'ocpp2.0.1') !== 'ocpp1.6') {
            $payload['chargingStation']['firmwareVersion'] = $this->firmwareVersion($chargerId);

            return $payload;
        }

        return array_filter([
            'chargePointVendor' => $charger['vendor_name'],
            'chargePointModel' => $charger['model'],
            'chargePointSerialNumber' => $charger['serial_number'] !== '' ? $charger['serial_number'] : null,
            'firmwareVersion' => $this->firmwareVersion($chargerId),
        ], static fn (mixed $value): bool => $value !== null);
    }

    private function sendHeartbeat(int $chargerId): void
    {
        $result = $this->createOcppClient($chargerId)->request('Heartbeat', new \stdClass());
        if (!isset($result['currentTime']) || !is_string($result['currentTime'])) {
            throw new OcppProtocolException('The CSMS Heartbeat response did not include currentTime.');
        }
    }

    private function sendSecurityEventNotification(int $chargerId, string $type): void
    {
        $this->createOcppClient($chargerId)->request('SecurityEventNotification', [
            'type' => $type,
            'timestamp' => gmdate('Y-m-d\\TH:i:s\\Z'),
        ]);
    }

    private function sendPendingTlsVersionSecurityEvent(int $chargerId): void
    {
        if (!isset($this->tlsVersionSecurityEventPending[$chargerId])) {
            return;
        }

        $this->sendSecurityEventNotification($chargerId, 'InvalidTLSVersion');
        unset($this->tlsVersionSecurityEventPending[$chargerId]);
    }

    private function sendPendingTlsCertificateSecurityEvent(int $chargerId): void
    {
        if (!isset($this->tlsCertificateSecurityEventPending[$chargerId])) {
            return;
        }

        $this->sendSecurityEventNotification($chargerId, 'InvalidCentralSystemCertificate');
        unset($this->tlsCertificateSecurityEventPending[$chargerId]);
    }

    private function sendTriggeredTransactionEvent(int $chargerId, array $session): void
    {
        $transactionId = $session['transaction_id'];
        if (!is_string($transactionId) || $transactionId === '') {
            throw new RuntimeException('The active transaction is missing its transaction ID.');
        }

        $timestamp = gmdate(DATE_ATOM);
        $transactionInfo = ['transactionId' => $transactionId];
        if (!$session['remote_start_pending'] && !$session['authorization_pending']) {
            $transactionInfo['chargingState'] = match ($session['suspended_by']) {
                'EV' => 'SuspendedEV',
                'EVSE' => 'SuspendedEVSE',
                default => $session['id_token'] !== null && $session['stop_reason'] === null
                    ? 'Charging'
                    : 'EVConnected',
            };
        }

        $event = [
            'eventType' => 'Updated',
            'timestamp' => $timestamp,
            'triggerReason' => 'Trigger',
            'seqNo' => $session['seq_no'] + 1,
            'transactionInfo' => $transactionInfo,
            'evse' => ['id' => $session['evse_id'], 'connectorId' => $session['connector_id']],
        ];
        $measurands = MeterMeasurands::parse(
            $this->deviceModelSettings->get($chargerId, 'TxUpdatedMeasurands') ?? '',
        ) ?? [];
        if ($measurands !== []) {
            $event['meterValue'] = $this->meterValueReporter->value(
                $session['meter_wh'],
                'Trigger',
                $timestamp,
                $measurands,
                SimulatedMeter::powerForOutlet($session),
            );
        }

        $queuedEvent = $this->transactionEventDelivery->enqueueForActiveTransaction(
            $chargerId,
            $event,
            $session['evse_id'],
            $session['connector_id'],
            $transactionId,
            $session['seq_no'],
        );
        $this->transactionEventDelivery->deliverThrough($chargerId, $queuedEvent['id']);
    }

    private function isOcppCallError(Throwable $exception): bool
    {
        return $exception instanceof OcppProtocolException
            && str_starts_with($exception->getMessage(), 'CSMS returned OCPP-J CALLERROR ');
    }


}
