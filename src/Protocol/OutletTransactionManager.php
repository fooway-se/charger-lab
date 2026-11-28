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
}
