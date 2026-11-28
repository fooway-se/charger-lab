<?php

declare(strict_types=1);

namespace ChargerEmulator\Protocol;

use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\ResetRepository;
use Closure;
use RuntimeException;

/** Owns transaction state transitions and their ordered OCPP events. */
final class OutletTransactionManager
{
    private const SIMULATED_SESSION_ENERGY_WH = 1000;

    /** @var Closure(int): bool */
    private readonly Closure $firmwareBlocksNewSessions;

    /** @var Closure(int): bool */
    private readonly Closure $isConnected;

    /** @var Closure(int, int, int, string): void */
    private readonly Closure $sendStatusNotification;

    public function __construct(
        private readonly ChargerRepository $chargers,
        private readonly OutletSessionRepository $outletSessions,
        private readonly AvailabilityRepository $availability,
        private readonly ResetRepository $resets,
        private readonly DeviceModelSettingsRepository $deviceModelSettings,
        private readonly TransactionEventDelivery $transactionEventDelivery,
        private readonly MeterValueReporter $meterValueReporter,
        Closure $firmwareBlocksNewSessions,
        Closure $isConnected,
        Closure $sendStatusNotification,
    ) {
        $this->firmwareBlocksNewSessions = $firmwareBlocksNewSessions;
        $this->isConnected = $isConnected;
        $this->sendStatusNotification = $sendStatusNotification;
    }

    public function attachAuthorizedToken(int $chargerId, array $outlet, array $idToken): void
    {
        $session = $this->outletSessions->find($chargerId, $outlet['evse_id'], $outlet['connector_id']);
        if ($session !== null && $session['connector_status'] === 'Available'
            && $session['transaction_id'] === null) {
            $this->startAuthorizationFirstTransaction($chargerId, $outlet, $session, $idToken);

            return;
        }

        if ($session === null || $session['connector_status'] !== 'Occupied' || $session['transaction_id'] === null) {
            throw new RuntimeException('Plug in the selected outlet before presenting an RFID token.');
        }

        if ($session['id_token'] === $idToken['idToken']) {
            $chargingSequence = $session['seq_no'] + 1;
            $chargingEvent = [
                'eventType' => 'Updated',
                'timestamp' => gmdate(DATE_ATOM),
                'triggerReason' => 'ChargingStateChanged',
                'seqNo' => $chargingSequence,
                'transactionInfo' => ['transactionId' => $session['transaction_id'], 'chargingState' => 'Charging'],
                'evse' => ['id' => $outlet['evse_id'], 'connectorId' => $outlet['connector_id']],
            ];
            $queuedEvent = $this->transactionEventDelivery->enqueue($chargerId, $chargingEvent);
            $this->outletSessions->attachToken(
                $chargerId,
                $outlet['evse_id'],
                $outlet['connector_id'],
                $session['transaction_id'],
                $idToken['idToken'],
                $chargingSequence,
            );
            $this->transactionEventDelivery->deliverThrough($chargerId, $queuedEvent['id']);

            return;
        }

        $sequence = $session['seq_no'] + 1;
        $authorizationEvent = [
            'eventType' => 'Updated',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'Authorized',
            'seqNo' => $sequence,
            'transactionInfo' => ['transactionId' => $session['transaction_id']],
            'evse' => ['id' => $outlet['evse_id'], 'connectorId' => $outlet['connector_id']],
            'idToken' => $idToken,
        ];
        $queuedAuthorization = $this->transactionEventDelivery->enqueue($chargerId, $authorizationEvent);
        $this->outletSessions->attachToken(
            $chargerId,
            $outlet['evse_id'],
            $outlet['connector_id'],
            $session['transaction_id'],
            $idToken['idToken'],
            $sequence,
        );
        $authorizationResult = $this->transactionEventDelivery->deliverThrough($chargerId, $queuedAuthorization['id']);
        if (($authorizationResult['idTokenInfo']['status'] ?? null) !== 'Accepted') {
            return;
        }

        $chargingSequence = $sequence + 1;
        $chargingEvent = [
            'eventType' => 'Updated',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'ChargingStateChanged',
            'seqNo' => $chargingSequence,
            'transactionInfo' => ['transactionId' => $session['transaction_id'], 'chargingState' => 'Charging'],
            'evse' => ['id' => $outlet['evse_id'], 'connectorId' => $outlet['connector_id']],
        ];
        $queuedCharging = $this->transactionEventDelivery->enqueue($chargerId, $chargingEvent);
        $this->outletSessions->attachToken(
            $chargerId,
            $outlet['evse_id'],
            $outlet['connector_id'],
            $session['transaction_id'],
            $idToken['idToken'],
            $chargingSequence,
        );
        $this->transactionEventDelivery->deliverThrough($chargerId, $queuedCharging['id']);
    }

    public function endTransaction(
        int $chargerId,
        array $session,
        string $triggerReason,
        string $stoppedReason,
        ?string $chargingState = null,
        ?int $meterWh = null,
        bool $reportCurrentStatus = true,
    ): void {
        $timestamp = gmdate(DATE_ATOM);
        $transactionInfo = [
            'transactionId' => $session['transaction_id'],
            'stoppedReason' => $stoppedReason,
        ];
        if ($chargingState !== null) {
            $transactionInfo['chargingState'] = $chargingState;
        }

        $latestSession = $this->outletSessions->find(
            $chargerId,
            $session['evse_id'],
            $session['connector_id'],
        );
        $meterValues = [
            ...($latestSession['meter_end_samples'] ?? $session['meter_end_samples'] ?? []),
            ...($this->meterValueReporter->endTransactionValue($chargerId, $meterWh ?? $session['meter_wh']) ?? []),
        ];
        $event = [
            'eventType' => 'Ended',
            'timestamp' => $timestamp,
            'triggerReason' => $triggerReason,
            'seqNo' => $session['seq_no'] + 1,
            'transactionInfo' => $transactionInfo,
            'evse' => ['id' => $session['evse_id'], 'connectorId' => $session['connector_id']],
        ];
        if ($meterValues !== []) {
            $event['meterValue'] = $meterValues;
        }

        $queuedEvent = $this->transactionEventDelivery->enqueue($chargerId, $event);
        $this->outletSessions->markAvailable(
            $chargerId,
            $session['evse_id'],
            $session['connector_id'],
            $session['transaction_id'],
            $meterWh ?? $session['meter_wh'],
        );
        if (($this->isConnected)($chargerId)) {
            $this->transactionEventDelivery->deliverThrough($chargerId, $queuedEvent['id']);
        }
        $this->reportReleasedOutlet($chargerId, $session['evse_id'], $session['connector_id'], $reportCurrentStatus);
    }

    public function handleTransactionEventResponse(int $chargerId, array $event, array $response): void
    {
        $token = $event['idToken']['idToken'] ?? null;
        $status = $response['idTokenInfo']['status'] ?? null;
        $transactionId = $event['transactionInfo']['transactionId'] ?? null;
        if (!is_string($token) || !is_string($transactionId) || !is_string($status) || $status === 'Accepted') {
            return;
        }

        $session = $this->outletSessions->findByTransactionId($chargerId, $transactionId);
        if ($session === null
            || $session['id_token'] !== $token
            || $session['connector_status'] !== 'Occupied'
            || $session['authorization_pending']
            || $session['remote_start_pending']
            || $session['stop_reason'] !== null) {
            return;
        }

        $stopTxOnInvalidId = $this->deviceModelSettings->get($chargerId, 'StopTxOnInvalidId') === 'true';
        $triggerReason = $stopTxOnInvalidId ? 'Deauthorized' : 'ChargingStateChanged';
        $chargingState = $stopTxOnInvalidId ? 'EVConnected' : 'SuspendedEVSE';
        $sequence = $session['seq_no'] + 1;
        $deauthorizedEvent = [
            'eventType' => 'Updated',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => $triggerReason,
            'seqNo' => $sequence,
            'transactionInfo' => [
                'transactionId' => $transactionId,
                'chargingState' => $chargingState,
            ],
            'evse' => ['id' => $session['evse_id'], 'connectorId' => $session['connector_id']],
        ];
        $queuedEvent = $this->transactionEventDelivery->enqueueForActiveTransaction(
            $chargerId,
            $deauthorizedEvent,
            $session['evse_id'],
            $session['connector_id'],
            $transactionId,
            $session['seq_no'],
            'EVSE',
            updateSuspension: true,
            clearAuthorization: true,
        );
        $this->transactionEventDelivery->deliverThrough($chargerId, $queuedEvent['id']);
    }

    private function startAuthorizationFirstTransaction(int $chargerId, array $outlet, array $session, array $idToken): void
    {
        if (($this->firmwareBlocksNewSessions)($chargerId)
            || !$this->availability->canStartTransaction($chargerId, $outlet['evse_id'], $outlet['connector_id'])
            || $this->resets->blocksNewTransactions($chargerId)) {
            throw new RuntimeException('The selected outlet is no longer available for an authorization-first transaction.');
        }

        $transactionId = $this->chargers->nextTransactionId($chargerId);
        $timeout = $this->deviceModelSettings->getInteger($chargerId, 'EVConnectionTimeOut', 30, 1);
        $deadline = gmdate(DATE_ATOM, time() + $timeout);
        $this->outletSessions->beginAuthorizationFirst(
            $chargerId,
            $outlet['evse_id'],
            $outlet['connector_id'],
            $transactionId,
            $idToken['idToken'],
            $deadline,
        );

        $event = [
            'eventType' => 'Started',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'Authorized',
            'seqNo' => 0,
            'transactionInfo' => ['transactionId' => $transactionId],
            'evse' => ['id' => $outlet['evse_id'], 'connectorId' => $outlet['connector_id']],
            'idToken' => $idToken,
        ];
        $meterValue = $this->meterValueReporter->beginTransactionValue($chargerId, $session['meter_wh']);
        if ($meterValue !== null) {
            $event['meterValue'] = $meterValue;
        }

        $queuedEvent = $this->transactionEventDelivery->enqueue($chargerId, $event);
        $result = $this->transactionEventDelivery->deliverThrough($chargerId, $queuedEvent['id']);
        if (($result['idTokenInfo']['status'] ?? null) !== 'Accepted') {
            $this->outletSessions->markAvailable(
                $chargerId,
                $outlet['evse_id'],
                $outlet['connector_id'],
                $transactionId,
                $session['meter_wh'],
            );
            $this->reportReleasedOutlet($chargerId, $outlet['evse_id'], $outlet['connector_id']);
        }
    }

    public function reportReleasedOutlet(int $chargerId, int $evseId, int $connectorId, bool $reportCurrentStatus = true): void
    {
        if ($this->resets->blocksNewTransactions($chargerId)) {
            ($this->sendStatusNotification)($chargerId, $evseId, $connectorId, 'Unavailable');

            return;
        }

        $changes = $this->availability->applyPendingChanges($chargerId);
        $reportedCurrentOutlet = false;
        foreach ($changes as $change) {
            if ($change['evse_id'] === $evseId && $change['connector_id'] === $connectorId) {
                $reportedCurrentOutlet = true;
            }

            ($this->sendStatusNotification)(
                $chargerId,
                $change['evse_id'],
                $change['connector_id'],
                $change['status'],
            );
        }

        if (!$reportedCurrentOutlet && $reportCurrentStatus) {
            $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
            $status = $this->availability->connectorStatus(
                $chargerId,
                $evseId,
                $connectorId,
                $session['connector_status'] ?? 'Available',
            );
            ($this->sendStatusNotification)($chargerId, $evseId, $connectorId, $status);
        }
    }
    public function plugIn(int $chargerId, array $payload): array
    {
        $evseId = $this->requiredOutletId($payload, 'evseId');
        $connectorId = $this->requiredOutletId($payload, 'connectorId');
        $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
        if ($session !== null && $session['remote_start_pending']) {
            return $this->connectRemoteStartedVehicle($chargerId, $session);
        }

        if ($session !== null && $session['authorization_pending']) {
            return $this->connectAuthorizationFirstVehicle($chargerId, $session);
        }

        if (($this->firmwareBlocksNewSessions)($chargerId)) {
            throw new RuntimeException('The charger is waiting to install firmware and cannot start a new transaction.');
        }

        if ($this->resets->blocksNewTransactions($chargerId)) {
            throw new RuntimeException('The charger is waiting to reset and cannot start a new transaction.');
        }

        if (($this->firmwareBlocksNewSessions)($chargerId)
            || $session === null || $session['connector_status'] !== 'Available'
            || !$this->availability->canStartTransaction($chargerId, $evseId, $connectorId)) {
            throw new RuntimeException('The selected outlet is not available.');
        }

        $transactionId = $this->chargers->nextTransactionId($chargerId);
        $meterWh = $session['meter_wh'];
        $transactionEvent = [
            'eventType' => 'Started',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'CablePluggedIn',
            'seqNo' => 0,
            'transactionInfo' => ['transactionId' => $transactionId, 'chargingState' => 'EVConnected'],
            'evse' => ['id' => $evseId, 'connectorId' => $connectorId],
        ];
        $meterValue = $this->meterValueReporter->beginTransactionValue($chargerId, $meterWh);
        if ($meterValue !== null) {
            $transactionEvent['meterValue'] = $meterValue;
        }

        $queuedEvent = $this->transactionEventDelivery->enqueue($chargerId, $transactionEvent);
        $this->outletSessions->markOccupied($chargerId, $evseId, $connectorId, $transactionId);
        ($this->sendStatusNotification)($chargerId, $evseId, $connectorId, 'Occupied');
        if (($this->isConnected)($chargerId)) {
            $this->transactionEventDelivery->deliverThrough($chargerId, $queuedEvent['id']);
        }

        return ['status' => 'PluggedIn', 'transactionId' => $transactionId];
    }

    public function remoteStart(int $chargerId, array $payload): array
    {
        $evseId = $this->requiredOutletId($payload, 'evseId');
        $connectorId = $this->requiredOutletId($payload, 'connectorId');
        $remoteStartId = $payload['remoteStartId'] ?? null;
        $idToken = $payload['idToken'] ?? null;
        $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
        if ($session === null || $session['connector_status'] !== 'Available'
            || !$this->availability->canStartTransaction($chargerId, $evseId, $connectorId)
            || !is_int($remoteStartId) || !is_array($idToken)) {
            throw new RuntimeException('The accepted remote-start request is no longer valid for this outlet.');
        }

        $transactionId = $this->chargers->nextTransactionId($chargerId);
        $connectionTimeout = $this->deviceModelSettings->getInteger($chargerId, 'EVConnectionTimeOut', 30, 1);
        $deadline = gmdate(DATE_ATOM, time() + $connectionTimeout);
        $this->outletSessions->beginRemoteStart(
            $chargerId,
            $evseId,
            $connectorId,
            $transactionId,
            $idToken['idToken'],
            $deadline,
        );
        $transactionEvent = [
            'eventType' => 'Started',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'RemoteStart',
            'seqNo' => 0,
            'transactionInfo' => [
                'transactionId' => $transactionId,
                'remoteStartId' => $remoteStartId,
            ],
            'evse' => ['id' => $evseId, 'connectorId' => $connectorId],
            'idToken' => $idToken,
        ];
        $meterValue = $this->meterValueReporter->beginTransactionValue($chargerId, $session['meter_wh']);
        if ($meterValue !== null) {
            $transactionEvent['meterValue'] = $meterValue;
        }

        $queuedEvent = $this->transactionEventDelivery->enqueue($chargerId, $transactionEvent);
        ($this->sendStatusNotification)($chargerId, $evseId, $connectorId, 'Occupied');
        $result = $this->transactionEventDelivery->deliverThrough($chargerId, $queuedEvent['id']);
        if (($result['idTokenInfo']['status'] ?? null) !== 'Accepted') {
            $this->outletSessions->markAvailable($chargerId, $evseId, $connectorId, $transactionId, $session['meter_wh']);
            $this->reportReleasedOutlet($chargerId, $evseId, $connectorId);

            return ['status' => 'Rejected'];
        }

        return ['status' => 'AwaitingVehicle', 'transactionId' => $transactionId];
    }

    private function connectRemoteStartedVehicle(int $chargerId, array $session): array
    {
        $transactionId = $session['transaction_id'];
        if (!is_string($transactionId) || $transactionId === '') {
            throw new RuntimeException('The remote-start transaction is missing its transaction ID.');
        }

        $evseId = $session['evse_id'];
        $connectorId = $session['connector_id'];
        $connectedSequence = $session['seq_no'] + 1;
        $connectedEvent = [
            'eventType' => 'Updated',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'CablePluggedIn',
            'seqNo' => $connectedSequence,
            'transactionInfo' => [
                'transactionId' => $transactionId,
                'chargingState' => 'EVConnected',
            ],
            'evse' => ['id' => $evseId, 'connectorId' => $connectorId],
        ];
        $queuedConnectedEvent = $this->transactionEventDelivery->enqueue($chargerId, $connectedEvent);
        $this->outletSessions->markRemoteStartConnected(
            $chargerId,
            $evseId,
            $connectorId,
            $transactionId,
            $connectedSequence,
        );
        $this->transactionEventDelivery->deliverThrough($chargerId, $queuedConnectedEvent['id']);

        $chargingSequence = $connectedSequence + 1;
        $chargingEvent = [
            'eventType' => 'Updated',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'ChargingStateChanged',
            'seqNo' => $chargingSequence,
            'transactionInfo' => [
                'transactionId' => $transactionId,
                'chargingState' => 'Charging',
            ],
            'evse' => ['id' => $evseId, 'connectorId' => $connectorId],
        ];
        $queuedChargingEvent = $this->transactionEventDelivery->enqueue($chargerId, $chargingEvent);
        $this->outletSessions->updateSequence($chargerId, $evseId, $connectorId, $transactionId, $chargingSequence);
        $this->transactionEventDelivery->deliverThrough($chargerId, $queuedChargingEvent['id']);

        return ['status' => 'PluggedIn', 'transactionId' => $transactionId];
    }

    private function connectAuthorizationFirstVehicle(int $chargerId, array $session): array
    {
        $transactionId = $session['transaction_id'];
        if (!is_string($transactionId) || $transactionId === '') {
            throw new RuntimeException('The authorization-first transaction is missing its transaction ID.');
        }

        $evseId = $session['evse_id'];
        $connectorId = $session['connector_id'];
        $connectedSequence = $session['seq_no'] + 1;
        $this->outletSessions->markAuthorizationFirstConnected(
            $chargerId,
            $evseId,
            $connectorId,
            $transactionId,
            $connectedSequence,
        );
        ($this->sendStatusNotification)($chargerId, $evseId, $connectorId, 'Occupied');

        $chargingEvent = [
            'eventType' => 'Updated',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'ChargingStateChanged',
            'seqNo' => $connectedSequence,
            'transactionInfo' => [
                'transactionId' => $transactionId,
                'chargingState' => 'Charging',
            ],
            'evse' => ['id' => $evseId, 'connectorId' => $connectorId],
        ];
        $queuedChargingEvent = $this->transactionEventDelivery->enqueue($chargerId, $chargingEvent);
        $this->transactionEventDelivery->deliverThrough($chargerId, $queuedChargingEvent['id']);

        return ['status' => 'PluggedIn', 'transactionId' => $transactionId];
    }

    public function expireRemoteStart(int $chargerId): bool
    {
        $dueSessions = $this->outletSessions->dueRemoteStarts($chargerId, gmdate(DATE_ATOM));
        if ($dueSessions === []) {
            return false;
        }

        $this->endTransaction($chargerId, $dueSessions[0], 'EVConnectTimeout', 'Timeout');

        return true;
    }

    public function expireAuthorizationFirstStart(int $chargerId): bool
    {
        $dueSessions = $this->outletSessions->dueAuthorizationFirstStarts($chargerId, gmdate(DATE_ATOM));
        if ($dueSessions === []) {
            return false;
        }

        $this->endTransaction(
            $chargerId,
            $dueSessions[0],
            'EVConnectTimeout',
            'Timeout',
            reportCurrentStatus: false,
        );

        return true;
    }

    public function remoteStop(int $chargerId, array $payload): array
    {
        $evseId = $this->requiredOutletId($payload, 'evseId');
        $connectorId = $this->requiredOutletId($payload, 'connectorId');
        $transactionId = $payload['transactionId'] ?? null;
        $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
        if (!is_string($transactionId) || $session === null || $session['transaction_id'] !== $transactionId) {
            throw new RuntimeException('The accepted remote-stop request no longer matches an active transaction.');
        }

        if ($session['authorization_pending']) {
            $this->endTransaction($chargerId, $session, 'RemoteStop', 'Remote', reportCurrentStatus: false);

            return ['status' => 'Stopped'];
        }

        if ($session['connector_status'] !== 'Occupied') {
            throw new RuntimeException('The accepted remote-stop request no longer matches an active transaction.');
        }

        if ($session['remote_start_pending']) {
            $this->endTransaction($chargerId, $session, 'RemoteStop', 'Remote');

            return ['status' => 'Stopped'];
        }

        $sequence = $session['seq_no'] + 1;
        $transactionEvent = [
            'eventType' => 'Updated',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'RemoteStop',
            'seqNo' => $sequence,
            'transactionInfo' => [
                'transactionId' => $transactionId,
                'chargingState' => 'EVConnected',
            ],
            'evse' => ['id' => $evseId, 'connectorId' => $connectorId],
        ];
        $queuedEvent = $this->transactionEventDelivery->enqueue($chargerId, $transactionEvent);
        $this->outletSessions->markRemoteStopRequested($chargerId, $evseId, $connectorId, $transactionId, $sequence);
        $this->transactionEventDelivery->deliverThrough($chargerId, $queuedEvent['id']);

        return ['status' => 'StopRequested'];
    }

    public function unplug(int $chargerId, array $payload): array
    {
        $evseId = $this->requiredOutletId($payload, 'evseId');
        $connectorId = $this->requiredOutletId($payload, 'connectorId');
        $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
        if ($session === null || $session['connector_status'] !== 'Occupied' || $session['transaction_id'] === null) {
            throw new RuntimeException('The selected outlet has no active vehicle.');
        }

        if (isset($payload['transactionId']) && $payload['transactionId'] !== $session['transaction_id']) {
            throw new RuntimeException('The active outlet transaction changed before remote stop completed.');
        }

        $meterWh = $session['meter_wh']
            + ($session['suspended_by'] === null ? self::SIMULATED_SESSION_ENERGY_WH : 0);
        $stoppedReason = $session['stop_reason'] === 'Remote' ? 'Remote' : 'EVDisconnected';
        $this->endTransaction(
            $chargerId,
            $session,
            'EVCommunicationLost',
            $stoppedReason,
            chargingState: 'Idle',
            meterWh: $meterWh,
        );

        return ['status' => 'Unplugged'];
    }

    public function localStop(int $chargerId, array $payload): array
    {
        $outlet = $payload['_outlet'] ?? null;
        if (!is_array($outlet) || !is_int($outlet['evse_id'] ?? null) || !is_int($outlet['connector_id'] ?? null)) {
            throw new RuntimeException('The local RFID stop does not identify a valid outlet.');
        }

        $evseId = $outlet['evse_id'];
        $connectorId = $outlet['connector_id'];
        $idToken = $payload['idToken'] ?? null;
        $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
        if (!is_array($idToken) || !is_string($idToken['idToken'] ?? null)
            || $session === null || $session['connector_status'] !== 'Occupied'
            || $session['transaction_id'] === null || $session['remote_start_pending']
            || $session['stop_reason'] !== null || $session['id_token'] !== $idToken['idToken']) {
            throw new RuntimeException('The presented RFID does not match an active transaction that can be stopped.');
        }

        $sequence = $session['seq_no'] + 1;
        $transactionEvent = [
            'eventType' => 'Updated',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'StopAuthorized',
            'seqNo' => $sequence,
            'transactionInfo' => [
                'transactionId' => $session['transaction_id'],
                'chargingState' => 'EVConnected',
            ],
            'evse' => ['id' => $evseId, 'connectorId' => $connectorId],
            'idToken' => $idToken,
        ];
        $queuedEvent = $this->transactionEventDelivery->enqueue($chargerId, $transactionEvent);
        $this->outletSessions->markLocalStopRequested(
            $chargerId,
            $evseId,
            $connectorId,
            $session['transaction_id'],
            $idToken['idToken'],
            $sequence,
        );
        if (($this->isConnected)($chargerId)) {
            $this->transactionEventDelivery->deliverThrough($chargerId, $queuedEvent['id']);
        }

        return ['status' => 'LocalStopRequested'];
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

        $event = [
            'eventType' => 'Updated',
            'timestamp' => gmdate(DATE_ATOM),
            'triggerReason' => 'ChargingStateChanged',
            'seqNo' => $session['seq_no'] + 1,
            'transactionInfo' => [
                'transactionId' => $session['transaction_id'],
                'chargingState' => $chargingState,
            ],
            'evse' => ['id' => $evseId, 'connectorId' => $connectorId],
        ];
        $queuedEvent = $this->transactionEventDelivery->enqueueForActiveTransaction(
            $chargerId,
            $event,
            $evseId,
            $connectorId,
            $session['transaction_id'],
            $session['seq_no'],
            $suspendedBy,
            updateSuspension: true,
        );
        $this->transactionEventDelivery->deliverThrough($chargerId, $queuedEvent['id']);

        return ['chargingState' => $chargingState];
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
