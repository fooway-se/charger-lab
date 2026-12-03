<?php

declare(strict_types=1);

namespace ChargerEmulator\Protocol;

use ChargerEmulator\Domain\OutletMap;
use ChargerEmulator\Domain\MeterMeasurands;
use ChargerEmulator\Domain\SimulatedMeter;
use ChargerEmulator\Domain\ClockAlignedMeterValueSchedule;
use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;
use ChargerEmulator\Storage\Ocpp16AuthorizationCacheRepository;
use ChargerEmulator\Storage\Ocpp16TransactionMessageRepository;
use ChargerEmulator\Storage\OcppCommandRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\ResetRepository;
use Closure;
use RuntimeException;
use Throwable;

/** Owns OCPP 1.6J authorization and transaction lifecycle messages. */
final class Ocpp16TransactionManager
{
    private const SIMULATED_SESSION_ENERGY_WH = 1000;

    private const PERIODIC_ENERGY_WH = 100;

    /** @var array<int, array{interval:int,next_at:int}> */
    private array $clockAlignedSchedules = [];

    /** @var Closure(int, string, array<string, mixed>, ?string): array<string, mixed> */
    private readonly Closure $request;

    /** @var Closure(int): bool */
    private readonly Closure $isConnected;

    /** @var Closure(int, int, int, string): void */
    private readonly Closure $sendStatusNotification;

    /** @var Closure(int): bool */
    private readonly Closure $firmwareBlocksNewSessions;

    public function __construct(
        private readonly ChargerRepository $chargers,
        private readonly OcppCommandRepository $commands,
        private readonly OutletSessionRepository $outletSessions,
        private readonly AvailabilityRepository $availability,
        private readonly ResetRepository $resets,
        private readonly DeviceModelSettingsRepository $deviceModelSettings,
        private readonly MeterValueReporter $meterValueReporter,
        private readonly Ocpp16AuthorizationCacheRepository $authorizationCache,
        private readonly Ocpp16TransactionMessageRepository $transactionMessages,
        Closure $request,
        Closure $isConnected,
        Closure $sendStatusNotification,
        Closure $firmwareBlocksNewSessions,
    ) {
        $this->request = $request;
        $this->isConnected = $isConnected;
        $this->sendStatusNotification = $sendStatusNotification;
        $this->firmwareBlocksNewSessions = $firmwareBlocksNewSessions;
    }

    public function plugIn(int $chargerId, array $payload): array
    {
        $evseId = $this->requiredOutletId($payload, 'evseId');
        $connectorId = $this->requiredOutletId($payload, 'connectorId');
        $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
        if ($session !== null && $session['remote_start_pending']) {
            $transactionId = $session['transaction_id'];
            if (!is_string($transactionId)) {
                throw new RuntimeException('The remote-start transaction is missing its pending ID.');
            }
            $this->outletSessions->markRemoteStartConnected(
                $chargerId,
                $evseId,
                $connectorId,
                $transactionId,
                $session['seq_no'] + 1,
            );
            $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
            if ($session === null) {
                throw new RuntimeException('The remote-start transaction could not be reloaded.');
            }

            return $this->startTransaction($chargerId, $session, requestRemoteAuthorization: true);
        }
        if ($session !== null && $session['authorization_pending']) {
            $transactionId = $session['transaction_id'];
            if (!is_string($transactionId)) {
                throw new RuntimeException('The authorization-first transaction is missing its pending ID.');
            }
            $this->outletSessions->markAuthorizationFirstConnected(
                $chargerId,
                $evseId,
                $connectorId,
                $transactionId,
                $session['seq_no'] + 1,
            );
            $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
            if ($session === null) {
                throw new RuntimeException('The authorization-first transaction could not be reloaded.');
            }

            return $this->startTransaction($chargerId, $session);
        }

        if (($this->firmwareBlocksNewSessions)($chargerId)
            || $this->resets->blocksNewTransactions($chargerId)
            || $session === null || $session['connector_status'] !== 'Available'
            || $session['transaction_id'] !== null
            || !$this->availability->canStartTransaction($chargerId, $evseId, $connectorId)) {
            throw new RuntimeException('The selected outlet is not available.');
        }

        $transactionId = $this->chargers->nextTransactionId($chargerId);
        $this->outletSessions->markOccupied($chargerId, $evseId, $connectorId, $transactionId);
        ($this->sendStatusNotification)($chargerId, $evseId, $connectorId, 'Occupied');

        return ['status' => 'PluggedIn', 'transactionId' => $transactionId];
    }

    public function authorize(int $chargerId, array $payload, ?array $outlet): array
    {
        $idToken = $payload['idToken'] ?? null;
        if (!is_array($idToken) || !is_string($idToken['idToken'] ?? null)) {
            throw new RuntimeException('The RFID authorization does not contain a valid ID token.');
        }
        $idTag = $idToken['idToken'];
        $result = $this->authorizeIdTag($chargerId, $idTag);
        if (($result['idTagInfo']['status'] ?? null) !== 'Accepted' || $outlet === null) {
            return $result;
        }

        $session = $this->outletSessions->find($chargerId, $outlet['evse_id'], $outlet['connector_id']);
        if ($session === null) {
            throw new RuntimeException('The selected outlet is no longer available for authorization.');
        }

        if ($session['connector_status'] === 'Available' && $session['transaction_id'] === null) {
            if (($this->firmwareBlocksNewSessions)($chargerId)
                || $this->resets->blocksNewTransactions($chargerId)
                || !$this->availability->canStartTransaction($chargerId, $outlet['evse_id'], $outlet['connector_id'])) {
                throw new RuntimeException('The selected outlet is not available for authorization-first start.');
            }
            $timeout = $this->deviceModelSettings->getInteger($chargerId, 'EVConnectionTimeOut', 30, 1);
            $this->outletSessions->beginAuthorizationFirst(
                $chargerId,
                $outlet['evse_id'],
                $outlet['connector_id'],
                $this->chargers->nextTransactionId($chargerId),
                $idTag,
                gmdate(DATE_ATOM, time() + $timeout),
            );

            return $result;
        }

        if ($session['connector_status'] !== 'Occupied' || $session['transaction_id'] === null
            || $session['id_token'] !== null || $session['remote_start_pending']) {
            throw new RuntimeException('The selected outlet cannot start an OCPP 1.6 transaction.');
        }

        $session['id_token'] = $idTag;
        $this->outletSessions->attachToken(
            $chargerId,
            $outlet['evse_id'],
            $outlet['connector_id'],
            $session['transaction_id'],
            $idTag,
            $session['seq_no'],
        );
        $this->startTransaction($chargerId, $session);

        return $result;
    }

    public function deliverPendingTransactionMessages(int $chargerId): bool
    {
        $messages = $this->transactionMessages->dueForCharger($chargerId);
        if ($messages === []) {
            return false;
        }

        $message = $messages[0];
        if ($message['start_status'] === 'pending') {
            $result = $this->requestTransactionMessage(
                $chargerId,
                'StartTransaction',
                $message['start_payload'],
                $message['start_message_id'],
                $message['id'],
                'start',
            );
            $transactionId = $result['transactionId'] ?? null;
            $idTagStatus = $result['idTagInfo']['status'] ?? null;
            if (!is_int($transactionId) || !is_string($idTagStatus)) {
                $this->transactionMessages->discard($message['id']);
                $session = $this->outletSessions->find($chargerId, $message['evse_id'], $message['connector_id']);
                if ($session !== null && $session['connector_status'] === 'Occupied'
                    && $session['transaction_id'] === $message['local_transaction_id']) {
                    $this->outletSessions->clearToken(
                        $chargerId,
                        $message['evse_id'],
                        $message['connector_id'],
                        $message['local_transaction_id'],
                        $session['seq_no'] + 1,
                    );
                    ($this->sendStatusNotification)(
                        $chargerId,
                        $message['evse_id'],
                        $message['connector_id'],
                        'Occupied',
                    );
                }

                return true;
            }

            $stopForInvalidId = $idTagStatus !== 'Accepted'
                && $this->deviceModelSettings->get($chargerId, 'StopTxOnInvalidId') === 'true';
            $stopAlreadyQueued = $message['stop_status'] === 'pending';
            $this->transactionMessages->markStartDelivered($message['id'], $transactionId);
            $session = $this->outletSessions->find($chargerId, $message['evse_id'], $message['connector_id']);
            if ($session !== null && $session['connector_status'] === 'Occupied'
                && $session['transaction_id'] === $message['local_transaction_id']) {
                $this->outletSessions->replacePendingTransactionId(
                    $chargerId,
                    $message['evse_id'],
                    $message['connector_id'],
                    $message['local_transaction_id'],
                    $transactionId,
                    (string) $message['start_payload']['idTag'],
                );
                ($this->sendStatusNotification)(
                    $chargerId,
                    $message['evse_id'],
                    $message['connector_id'],
                    'Occupied',
                );
                if ($stopForInvalidId && !$stopAlreadyQueued) {
                    $this->unplug($chargerId, [
                        'evseId' => $message['evse_id'],
                        'connectorId' => $message['connector_id'],
                    ], 'DeAuthorized', 'Finishing');
                } elseif (!$stopForInvalidId) {
                    $this->sendStartMeterValue($chargerId, $message, $transactionId);
                }
            } elseif ($stopForInvalidId && !$stopAlreadyQueued) {
                $stop = $this->transactionMessages->queueStop($chargerId, (string) $transactionId, [
                    'timestamp' => gmdate(DATE_ATOM),
                    'meterStop' => (int) ($message['start_payload']['meterStart'] ?? 0),
                    'reason' => 'DeAuthorized',
                    'idTag' => (string) ($message['start_payload']['idTag'] ?? ''),
                ]);
                $this->deliverStopTransaction($chargerId, $stop);
            }

            return true;
        }

        $this->deliverStopTransaction($chargerId, $message);
        $session = $this->outletSessions->find($chargerId, $message['evse_id'], $message['connector_id']);
        if ($session !== null && $session['connector_status'] === 'Occupied'
            && $session['transaction_id'] === (string) $message['transaction_id']) {
            $this->outletSessions->markAvailable(
                $chargerId,
                $message['evse_id'],
                $message['connector_id'],
                $session['transaction_id'],
                (int) $message['stop_payload']['meterStop'],
            );
            ($this->sendStatusNotification)(
                $chargerId,
                $message['evse_id'],
                $message['connector_id'],
                'Available',
            );
        }

        return true;
    }

    public function unplug(
        int $chargerId,
        array $payload,
        string $reason = 'EVDisconnected',
        string $finalStatus = 'Available',
    ): array
    {
        $evseId = $this->requiredOutletId($payload, 'evseId');
        $connectorId = $this->requiredOutletId($payload, 'connectorId');
        $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
        if ($session === null || $session['connector_status'] !== 'Occupied' || $session['transaction_id'] === null) {
            throw new RuntimeException('The selected outlet has no active vehicle.');
        }

        $transactionId = $session['transaction_id'];
        if (is_string($transactionId) && $session['id_token'] !== null) {
            $meterStop = $session['meter_wh']
                + ($session['suspended_by'] === null ? self::SIMULATED_SESSION_ENERGY_WH : 0);
            $stopPayload = [
                'timestamp' => gmdate(DATE_ATOM),
                'meterStop' => $meterStop,
                'reason' => $reason,
                'idTag' => $session['id_token'],
            ];
            if (ctype_digit($transactionId)) {
                $this->transactionMessages->rememberStartedTransaction(
                    $chargerId,
                    $evseId,
                    $connectorId,
                    (int) $transactionId,
                );
            }
            $message = $this->transactionMessages->queueStop($chargerId, $transactionId, $stopPayload);
            if (($message['start_status'] === 'delivered') && ($this->isConnected)($chargerId)) {
                try {
                    $this->deliverStopTransaction($chargerId, $message);
                } catch (Throwable $exception) {
                    $this->outletSessions->markAvailable($chargerId, $evseId, $connectorId, $transactionId, $meterStop);
                    ($this->sendStatusNotification)($chargerId, $evseId, $connectorId, $finalStatus);

                    throw $exception;
                }
            }
        } else {
            $meterStop = $session['meter_wh'];
        }

        $this->outletSessions->markAvailable($chargerId, $evseId, $connectorId, $transactionId, $meterStop);
        ($this->sendStatusNotification)($chargerId, $evseId, $connectorId, $finalStatus);

        return ['status' => 'Unplugged'];
    }

    public function localStop(int $chargerId, array $payload): array
    {
        $outlet = $payload['_outlet'] ?? null;
        $idToken = $payload['idToken']['idToken'] ?? null;
        if (!is_array($outlet) || !is_int($outlet['evse_id'] ?? null)
            || !is_int($outlet['connector_id'] ?? null) || !is_string($idToken)) {
            throw new RuntimeException('The local RFID stop does not identify a valid outlet and tag.');
        }
        $session = $this->outletSessions->find($chargerId, $outlet['evse_id'], $outlet['connector_id']);
        if ($session === null || $session['transaction_id'] === null || $session['id_token'] !== $idToken
            || ($session['connector_status'] !== 'Occupied' && !$session['authorization_pending'])) {
            throw new RuntimeException('The presented RFID does not match an active transaction that can be stopped.');
        }

        if ($session['authorization_pending']) {
            $this->outletSessions->markAvailable(
                $chargerId,
                $outlet['evse_id'],
                $outlet['connector_id'],
                $session['transaction_id'],
                $session['meter_wh'],
            );
            ($this->sendStatusNotification)($chargerId, $outlet['evse_id'], $outlet['connector_id'], 'Available');

            return ['status' => 'Stopped'];
        }

        if ($session['remote_start_pending'] || $session['stop_reason'] !== null) {
            throw new RuntimeException('The presented RFID does not match an active transaction that can be stopped.');
        }

        return $this->unplug($chargerId, [
            'evseId' => $outlet['evse_id'],
            'connectorId' => $outlet['connector_id'],
        ], 'Local');
    }

    public function setChargingState(int $chargerId, array $payload): array
    {
        $evseId = $this->requiredOutletId($payload, 'evseId');
        $connectorId = $this->requiredOutletId($payload, 'connectorId');
        $chargingState = $payload['chargingState'] ?? null;
        if (!is_string($chargingState) || !in_array($chargingState, ['Charging', 'SuspendedEV', 'SuspendedEVSE'], true)) {
            throw new RuntimeException('The charging state must be Charging, SuspendedEV, or SuspendedEVSE.');
        }
        $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
        $suspendedBy = match ($chargingState) {
            'SuspendedEV' => 'EV',
            'SuspendedEVSE' => 'EVSE',
            default => null,
        };
        $canSuspend = $session !== null && $session['suspended_by'] === null
            && in_array($chargingState, ['SuspendedEV', 'SuspendedEVSE'], true);
        $canResume = $session !== null && $session['suspended_by'] !== null && $chargingState === 'Charging';
        if ($session === null || $session['connector_status'] !== 'Occupied'
            || $session['transaction_id'] === null || $session['id_token'] === null
            || $session['stop_reason'] !== null || $session['remote_start_pending']
            || $session['authorization_pending'] || (!$canSuspend && !$canResume)) {
            throw new RuntimeException('The selected outlet has no active authorized transaction that can change charging state.');
        }

        $this->outletSessions->setChargingSuspension(
            $chargerId,
            $evseId,
            $connectorId,
            $session['transaction_id'],
            $suspendedBy,
            $session['seq_no'] + 1,
        );
        ($this->sendStatusNotification)($chargerId, $evseId, $connectorId, $chargingState);

        return ['chargingState' => $chargingState];
    }

    public function expireAuthorizationFirstStart(int $chargerId): bool
    {
        $dueSessions = $this->outletSessions->dueAuthorizationFirstStarts($chargerId, gmdate(DATE_ATOM));
        if ($dueSessions === []) {
            return false;
        }
        $session = $dueSessions[0];
        $this->outletSessions->markAvailable(
            $chargerId,
            $session['evse_id'],
            $session['connector_id'],
            $session['transaction_id'],
            $session['meter_wh'],
        );
        ($this->sendStatusNotification)($chargerId, $session['evse_id'], $session['connector_id'], 'Available');

        return true;
    }

    public function requestRemoteStart(int $chargerId, array $payload): array
    {
        $idTag = $payload['idTag'] ?? null;
        $requestedConnector = $payload['connectorId'] ?? null;
        if (!is_string($idTag) || trim($idTag) === '' || strlen($idTag) > 20
            || ($requestedConnector !== null && (!is_int($requestedConnector) || $requestedConnector < 0))
            || $this->resets->blocksNewTransactions($chargerId)
            || ($this->firmwareBlocksNewSessions)($chargerId)) {
            return ['status' => 'Rejected'];
        }

        $charger = $this->chargers->get($chargerId);
        if ($charger === null) {
            return ['status' => 'Rejected'];
        }
        foreach ((new OutletMap((int) $charger['outlet_count'], $charger['outlet_topology']))->outlets() as $outlet) {
            if (is_int($requestedConnector) && $requestedConnector > 0 && $outlet['number'] !== $requestedConnector) {
                continue;
            }
            $session = $this->outletSessions->find($chargerId, $outlet['evse_id'], $outlet['connector_id']);
            if ($session === null || $session['connector_status'] !== 'Available' || $session['transaction_id'] !== null
                || !$this->availability->canStartTransaction($chargerId, $outlet['evse_id'], $outlet['connector_id'])) {
                continue;
            }

            $this->commands->enqueue($chargerId, 'RemoteStart', [
                'idTag' => $idTag,
                'evseId' => $outlet['evse_id'],
                'connectorId' => $outlet['connector_id'],
            ]);

            return ['status' => 'Accepted'];
        }

        return ['status' => 'Rejected'];
    }

    public function remoteStart(int $chargerId, array $payload): array
    {
        $evseId = $this->requiredOutletId($payload, 'evseId');
        $connectorId = $this->requiredOutletId($payload, 'connectorId');
        $idTag = $payload['idTag'] ?? null;
        $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
        if (!is_string($idTag) || $session === null || $session['connector_status'] !== 'Available'
            || $session['transaction_id'] !== null || !$this->availability->canStartTransaction($chargerId, $evseId, $connectorId)
            || $this->resets->blocksNewTransactions($chargerId) || ($this->firmwareBlocksNewSessions)($chargerId)) {
            return ['status' => 'Rejected'];
        }

        $timeout = $this->deviceModelSettings->getInteger($chargerId, 'EVConnectionTimeOut', 30, 1);
        $this->outletSessions->beginRemoteStart(
            $chargerId,
            $evseId,
            $connectorId,
            $this->chargers->nextTransactionId($chargerId),
            $idTag,
            gmdate(DATE_ATOM, time() + $timeout),
        );
        ($this->sendStatusNotification)($chargerId, $evseId, $connectorId, 'Occupied');

        return ['status' => 'AwaitingVehicle'];
    }

    public function requestRemoteStop(int $chargerId, array $payload): array
    {
        $transactionId = $payload['transactionId'] ?? null;
        if (!is_int($transactionId) || $transactionId < 0) {
            return ['status' => 'Rejected'];
        }
        $session = $this->outletSessions->findByTransactionId($chargerId, (string) $transactionId);
        if ($session === null || $session['connector_status'] !== 'Occupied' || $session['id_token'] === null
            || $session['remote_start_pending'] || $session['authorization_pending']) {
            return ['status' => 'Rejected'];
        }

        $this->commands->enqueue($chargerId, 'RemoteStop', [
            'transactionId' => (string) $transactionId,
            'evseId' => $session['evse_id'],
            'connectorId' => $session['connector_id'],
        ]);

        return ['status' => 'Accepted'];
    }

    public function remoteStop(int $chargerId, array $payload): array
    {
        $transactionId = $payload['transactionId'] ?? null;
        $evseId = $this->requiredOutletId($payload, 'evseId');
        $connectorId = $this->requiredOutletId($payload, 'connectorId');
        $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
        if (!is_string($transactionId) || $session === null || $session['transaction_id'] !== $transactionId
            || $session['id_token'] === null || $session['remote_start_pending']) {
            return ['status' => 'Rejected'];
        }

        return $this->unplug($chargerId, [
            'evseId' => $evseId,
            'connectorId' => $connectorId,
        ], 'Remote');
    }

    public function expireRemoteStart(int $chargerId): bool
    {
        $dueSessions = $this->outletSessions->dueRemoteStarts($chargerId, gmdate(DATE_ATOM));
        if ($dueSessions === []) {
            return false;
        }
        $session = $dueSessions[0];
        $this->outletSessions->markAvailable(
            $chargerId,
            $session['evse_id'],
            $session['connector_id'],
            $session['transaction_id'],
            $session['meter_wh'],
        );
        ($this->sendStatusNotification)($chargerId, $session['evse_id'], $session['connector_id'], 'Available');

        return true;
    }

    public function sendPeriodicMeterValues(int $chargerId): bool
    {
        $interval = $this->deviceModelSettings->getInteger($chargerId, 'TxUpdatedInterval', 0, 0);
        $measurands = MeterMeasurands::parse($this->deviceModelSettings->get($chargerId, 'TxUpdatedMeasurands') ?? '') ?? [];
        if ($interval < 1 || $measurands === []) {
            return false;
        }

        foreach ($this->outletSessions->allForCharger($chargerId) as $session) {
            $transactionId = $session['transaction_id'];
            if ($session['connector_status'] !== 'Occupied' || !is_string($transactionId)
                || !ctype_digit($transactionId) || $session['id_token'] === null
                || $session['stop_reason'] !== null || $session['remote_start_pending']
                || $session['authorization_pending']) {
                continue;
            }
            $lastSampleAt = $session['meter_updated_at'] === null
                ? false
                : strtotime($session['meter_updated_at']);
            if ($lastSampleAt !== false && time() < $lastSampleAt + $interval) {
                continue;
            }

            $sampledAt = gmdate(DATE_ATOM);
            $powerW = SimulatedMeter::powerForOutlet($session);
            $meterWh = $session['meter_wh'] + ($powerW > 0 ? self::PERIODIC_ENERGY_WH : 0);
            $meterValues = $this->meterValueReporter->value(
                $meterWh,
                'Sample.Periodic',
                $sampledAt,
                $measurands,
                $powerW,
            );
            foreach ($meterValues as &$meterValue) {
                foreach ($meterValue['sampledValue'] as &$sample) {
                    $unit = $sample['unitOfMeasure']['unit'] ?? null;
                    unset($sample['unitOfMeasure']);
                    $sample['value'] = (string) $sample['value'];
                    if (is_string($unit)) {
                        $sample['unit'] = $unit;
                    }
                }
                unset($sample);
            }
            unset($meterValue);

            ($this->request)($chargerId, 'MeterValues', [
                'connectorId' => $this->ocpp16ConnectorId($chargerId, $session['evse_id'], $session['connector_id']),
                'transactionId' => (int) $transactionId,
                'meterValue' => $meterValues,
            ]);
            $this->outletSessions->recordMeterSample(
                $chargerId,
                $session['evse_id'],
                $session['connector_id'],
                $transactionId,
                $meterWh,
                $session['seq_no'] + 1,
                $sampledAt,
            );

            return true;
        }

        return false;
    }

    public function sendClockAlignedMeterValues(int $chargerId): bool
    {
        $interval = $this->deviceModelSettings->getInteger($chargerId, 'Interval', 0, 0);
        $measurands = MeterMeasurands::parse($this->deviceModelSettings->get($chargerId, 'Measurands') ?? '') ?? [];
        if ($interval < 1 || $measurands === []) {
            unset($this->clockAlignedSchedules[$chargerId]);

            return false;
        }

        $now = time();
        $schedule = new ClockAlignedMeterValueSchedule();
        if (!isset($this->clockAlignedSchedules[$chargerId])
            || $this->clockAlignedSchedules[$chargerId]['interval'] !== $interval) {
            $this->clockAlignedSchedules[$chargerId] = [
                'interval' => $interval,
                'next_at' => $schedule->nextSampleAt($interval, $now) ?? PHP_INT_MAX,
            ];

            return false;
        }

        $sampleTimestamp = $this->clockAlignedSchedules[$chargerId]['next_at'];
        if ($now < $sampleTimestamp) {
            return false;
        }
        $this->clockAlignedSchedules[$chargerId]['next_at'] = $schedule->nextSampleAt($interval, $sampleTimestamp) ?? PHP_INT_MAX;

        $sampledAt = gmdate(DATE_ATOM, $sampleTimestamp);
        $sessions = $this->outletSessions->allForCharger($chargerId);
        $stationMeterWh = 0;
        $stationPowerW = 0;
        $activeSamples = [];
        foreach ($sessions as $session) {
            $meterWh = $session['meter_wh'];
            $transactionId = $session['transaction_id'];
            if ($session['connector_status'] !== 'Occupied' || !is_string($transactionId)
                || !ctype_digit($transactionId) || $session['id_token'] === null
                || $session['remote_start_pending'] || $session['authorization_pending']) {
                $stationMeterWh += $meterWh;

                continue;
            }

            $powerW = SimulatedMeter::powerForOutlet($session);
            $meterWh += $powerW > 0 ? self::PERIODIC_ENERGY_WH : 0;
            $stationPowerW += $powerW;
            $stationMeterWh += $meterWh;
            $activeSamples[] = [$session, $transactionId, $meterWh, $powerW];
        }

        ($this->request)($chargerId, 'MeterValues', [
            'connectorId' => 0,
            'meterValue' => $this->ocpp16MeterValues($this->meterValueReporter->value(
                $stationMeterWh,
                'Sample.Clock',
                $sampledAt,
                $measurands,
                $stationPowerW,
            )),
        ]);

        foreach ($activeSamples as [$session, $transactionId, $meterWh, $powerW]) {
            $meterValues = $this->meterValueReporter->value($meterWh, 'Sample.Clock', $sampledAt, $measurands, $powerW);
            ($this->request)($chargerId, 'MeterValues', [
                'connectorId' => $this->ocpp16ConnectorId($chargerId, $session['evse_id'], $session['connector_id']),
                'transactionId' => (int) $transactionId,
                'meterValue' => $this->ocpp16MeterValues($meterValues),
            ]);
            $this->outletSessions->recordMeterSample(
                $chargerId,
                $session['evse_id'],
                $session['connector_id'],
                $transactionId,
                $meterWh,
                $session['seq_no'] + 1,
                $sampledAt,
            );
        }

        return true;
    }

    public function sendTriggeredMeterValues(int $chargerId, ?int $requestedConnectorId): bool
    {
        $measurands = MeterMeasurands::parse($this->deviceModelSettings->get($chargerId, 'Measurands') ?? '');
        if ($measurands === null || $measurands === []) {
            return false;
        }

        foreach ($this->outletSessions->allForCharger($chargerId) as $session) {
            if ($requestedConnectorId !== null && $requestedConnectorId > 0
                && $this->ocpp16ConnectorId($chargerId, $session['evse_id'], $session['connector_id']) !== $requestedConnectorId) {
                continue;
            }
            $powerW = SimulatedMeter::powerForOutlet($session);
            $payload = [
                'connectorId' => $this->ocpp16ConnectorId($chargerId, $session['evse_id'], $session['connector_id']),
                'meterValue' => $this->ocpp16MeterValues(
                    $this->meterValueReporter->value(
                        $session['meter_wh'],
                        'Trigger',
                        measurands: $measurands,
                        powerW: $powerW,
                    ),
                ),
            ];
            if (is_string($session['transaction_id']) && ctype_digit($session['transaction_id'])) {
                $payload['transactionId'] = (int) $session['transaction_id'];
            }
            ($this->request)($chargerId, 'MeterValues', $payload);
        }

        return true;
    }

    public function stopForReset(int $chargerId, array $session, string $reason): void
    {
        $transactionId = $session['transaction_id'];
        if ($session['connector_status'] === 'Occupied' && is_string($transactionId)
            && ctype_digit($transactionId) && $session['id_token'] !== null) {
            $meterStop = $session['meter_wh']
                + ($session['suspended_by'] === null ? self::SIMULATED_SESSION_ENERGY_WH : 0);
            ($this->request)($chargerId, 'StopTransaction', [
                'transactionId' => (int) $transactionId,
                'timestamp' => gmdate(DATE_ATOM),
                'meterStop' => $meterStop,
                'reason' => $reason,
                'idTag' => $session['id_token'],
            ]);
        } else {
            $meterStop = $session['meter_wh'];
        }

        if (is_string($transactionId)) {
            $this->outletSessions->markAvailable(
                $chargerId,
                $session['evse_id'],
                $session['connector_id'],
                $transactionId,
                $meterStop,
            );
        }
        ($this->sendStatusNotification)($chargerId, $session['evse_id'], $session['connector_id'], 'Unavailable');
    }

    private function startTransaction(int $chargerId, array $session, bool $requestRemoteAuthorization = false): array
    {
        $pendingTransactionId = $session['transaction_id'];
        $idTag = $session['id_token'];
        if (!is_string($pendingTransactionId) || !is_string($idTag)) {
            throw new RuntimeException('The OCPP 1.6 transaction is missing its pending ID or authorized tag.');
        }

        if ($requestRemoteAuthorization
            && $this->deviceModelSettings->get($chargerId, 'AuthorizeRemoteTxRequests') === 'true') {
            $authorization = $this->authorizeIdTag($chargerId, $idTag);
            if (($authorization['idTagInfo']['status'] ?? null) !== 'Accepted') {
                $this->outletSessions->clearToken(
                    $chargerId,
                    $session['evse_id'],
                    $session['connector_id'],
                    $pendingTransactionId,
                    $session['seq_no'] + 1,
                );
                ($this->sendStatusNotification)($chargerId, $session['evse_id'], $session['connector_id'], 'Occupied');

                return ['status' => 'Rejected'];
            }
        }

        $message = $this->transactionMessages->queueStart($chargerId, $session['evse_id'], $session['connector_id'], $pendingTransactionId, [
            'connectorId' => $this->ocpp16ConnectorId($chargerId, $session['evse_id'], $session['connector_id']),
            'idTag' => $idTag,
            'meterStart' => $session['meter_wh'],
            'timestamp' => gmdate(DATE_ATOM),
        ]);
        if (!(($this->isConnected)($chargerId))) {
            return ['status' => 'QueuedOffline', 'localTransactionId' => $pendingTransactionId];
        }

        $result = $this->requestTransactionMessage(
            $chargerId,
            'StartTransaction',
            $message['start_payload'],
            $message['start_message_id'],
            $message['id'],
            'start',
        );
        $transactionId = $result['transactionId'] ?? null;
        $idTagStatus = $result['idTagInfo']['status'] ?? null;
        if (!is_int($transactionId) || !is_string($idTagStatus)) {
            $this->transactionMessages->discard($message['id']);
            $this->outletSessions->clearToken(
                $chargerId,
                $session['evse_id'],
                $session['connector_id'],
                $pendingTransactionId,
                $session['seq_no'] + 1,
            );
            ($this->sendStatusNotification)($chargerId, $session['evse_id'], $session['connector_id'], 'Occupied');

            return ['status' => 'Rejected'];
        }

        $this->transactionMessages->markStartDelivered($message['id'], $transactionId);
        $this->outletSessions->replacePendingTransactionId(
            $chargerId,
            $session['evse_id'],
            $session['connector_id'],
            $pendingTransactionId,
            $transactionId,
            $idTag,
        );
        ($this->sendStatusNotification)($chargerId, $session['evse_id'], $session['connector_id'], 'Occupied');
        if ($idTagStatus !== 'Accepted'
            && $this->deviceModelSettings->get($chargerId, 'StopTxOnInvalidId') === 'true') {
            $this->unplug($chargerId, [
                'evseId' => $session['evse_id'],
                'connectorId' => $session['connector_id'],
            ], 'DeAuthorized', 'Finishing');

            return ['status' => 'Rejected'];
        }

        $this->sendStartMeterValue($chargerId, $message, $transactionId);

        return ['status' => 'Started', 'transactionId' => $transactionId];
    }

    private function authorizeIdTag(int $chargerId, string $idTag): array
    {
        if (($this->isConnected)($chargerId)) {
            $result = ($this->request)($chargerId, 'Authorize', ['idTag' => $idTag], null);
            if (is_array($result['idTagInfo'] ?? null)) {
                $this->authorizationCache->remember($chargerId, $idTag, $result['idTagInfo']);
            }

            return $result;
        }

        if ($this->deviceModelSettings->get($chargerId, 'LocalAuthorizeOffline') === 'true') {
            return ['idTagInfo' => $this->authorizationCache->find($chargerId, $idTag) ?? ['status' => 'Invalid']];
        }

        throw new RuntimeException('The station is offline and local offline authorization is disabled.');
    }

    private function requestTransactionMessage(
        int $chargerId,
        string $action,
        array $payload,
        string $messageId,
        int $queueId,
        string $stage,
    ): array {
        try {
            return ($this->request)($chargerId, $action, $payload, $messageId);
        } catch (Throwable $exception) {
            $maxAttempts = $this->deviceModelSettings->getInteger(
                $chargerId,
                'Ocpp16TransactionMessageAttempts',
                3,
                1,
            );
            $retryInterval = $this->deviceModelSettings->getInteger(
                $chargerId,
                'Ocpp16TransactionMessageRetryInterval',
                60,
                0,
            );
            $discarded = $this->transactionMessages->recordFailure(
                $queueId,
                $stage,
                $maxAttempts,
                $retryInterval,
                $exception->getMessage(),
            );
            if ($discarded && $stage === 'start') {
                $message = $this->transactionMessages->findById($queueId);
                if ($message !== null) {
                    $session = $this->outletSessions->find($chargerId, $message['evse_id'], $message['connector_id']);
                    if ($session !== null && $session['connector_status'] === 'Occupied'
                        && $session['transaction_id'] === $message['local_transaction_id']) {
                        $this->outletSessions->clearToken(
                            $chargerId,
                            $message['evse_id'],
                            $message['connector_id'],
                            $message['local_transaction_id'],
                            $session['seq_no'] + 1,
                        );
                    }
                }
            }

            throw $exception;
        }
    }

    private function deliverStopTransaction(int $chargerId, array $message): void
    {
        $payload = $message['stop_payload'];
        $payload['transactionId'] = $message['transaction_id'];
        $this->requestTransactionMessage(
            $chargerId,
            'StopTransaction',
            $payload,
            $message['stop_message_id'],
            $message['id'],
            'stop',
        );
        $this->transactionMessages->markStopDelivered($message['id']);
    }

    private function sendStartMeterValue(int $chargerId, array $message, int $transactionId): void
    {
        $meterValues = $this->meterValueReporter->beginTransactionValue($chargerId, (int) $message['start_payload']['meterStart']);
        if ($meterValues === null) {
            return;
        }

        ($this->request)($chargerId, 'MeterValues', [
            'connectorId' => $message['start_payload']['connectorId'],
            'transactionId' => $transactionId,
            'meterValue' => $this->ocpp16MeterValues($meterValues),
        ], null);
    }

    private function ocpp16ConnectorId(int $chargerId, int $evseId, int $connectorId): int
    {
        $charger = $this->chargers->get($chargerId);
        if ($charger === null) {
            throw new RuntimeException('The requested charger no longer exists.');
        }
        foreach ((new OutletMap((int) $charger['outlet_count'], $charger['outlet_topology']))->outlets() as $outlet) {
            if ($outlet['evse_id'] === $evseId && $outlet['connector_id'] === $connectorId) {
                return $outlet['number'];
            }
        }

        throw new RuntimeException('The requested outlet is not part of the charger topology.');
    }

    private function ocpp16MeterValues(array $meterValues): array
    {
        foreach ($meterValues as &$meterValue) {
            foreach ($meterValue['sampledValue'] as &$sample) {
                $unit = $sample['unitOfMeasure']['unit'] ?? null;
                unset($sample['unitOfMeasure']);
                $sample['value'] = (string) $sample['value'];
                if (is_string($unit)) {
                    $sample['unit'] = $unit;
                }
            }
            unset($sample);
        }
        unset($meterValue);

        return $meterValues;
    }

    private function requiredOutletId(array $payload, string $key): int
    {
        $value = $payload[$key] ?? null;
        if (!is_int($value) || $value < 1) {
            throw new RuntimeException('The outlet command contains an invalid EVSE or connector ID.');
        }

        return $value;
    }
}
