<?php

declare(strict_types=1);

namespace ChargerEmulator\Protocol;

use ChargerEmulator\Domain\OutletMap;
use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\ResetRepository;
use Closure;
use RuntimeException;

/** Owns OCPP 1.6J authorization and transaction lifecycle messages. */
final class Ocpp16TransactionManager
{
    private const SIMULATED_SESSION_ENERGY_WH = 1000;

    /** @var Closure(int, string, array<string, mixed>): array<string, mixed> */
    private readonly Closure $request;

    /** @var Closure(int, int, int, string): void */
    private readonly Closure $sendStatusNotification;

    /** @var Closure(int): bool */
    private readonly Closure $firmwareBlocksNewSessions;

    public function __construct(
        private readonly ChargerRepository $chargers,
        private readonly OutletSessionRepository $outletSessions,
        private readonly AvailabilityRepository $availability,
        private readonly ResetRepository $resets,
        private readonly DeviceModelSettingsRepository $deviceModelSettings,
        private readonly MeterValueReporter $meterValueReporter,
        Closure $request,
        Closure $sendStatusNotification,
        Closure $firmwareBlocksNewSessions,
    ) {
        $this->request = $request;
        $this->sendStatusNotification = $sendStatusNotification;
        $this->firmwareBlocksNewSessions = $firmwareBlocksNewSessions;
    }

    public function plugIn(int $chargerId, array $payload): array
    {
        $evseId = $this->requiredOutletId($payload, 'evseId');
        $connectorId = $this->requiredOutletId($payload, 'connectorId');
        $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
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
        $result = ($this->request)($chargerId, 'Authorize', ['idTag' => $idTag]);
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
        $this->startTransaction($chargerId, $session);

        return $result;
    }

    public function unplug(int $chargerId, array $payload, string $reason = 'EVDisconnected'): array
    {
        $evseId = $this->requiredOutletId($payload, 'evseId');
        $connectorId = $this->requiredOutletId($payload, 'connectorId');
        $session = $this->outletSessions->find($chargerId, $evseId, $connectorId);
        if ($session === null || $session['connector_status'] !== 'Occupied' || $session['transaction_id'] === null) {
            throw new RuntimeException('The selected outlet has no active vehicle.');
        }

        $transactionId = $session['transaction_id'];
        if (is_string($transactionId) && ctype_digit($transactionId) && $session['id_token'] !== null) {
            $meterStop = $session['meter_wh']
                + ($session['suspended_by'] === null ? self::SIMULATED_SESSION_ENERGY_WH : 0);
            $stopPayload = [
                'transactionId' => (int) $transactionId,
                'timestamp' => gmdate(DATE_ATOM),
                'meterStop' => $meterStop,
                'reason' => $reason,
                'idTag' => $session['id_token'],
            ];
            ($this->request)($chargerId, 'StopTransaction', $stopPayload);
        } else {
            $meterStop = $session['meter_wh'];
        }

        $this->outletSessions->markAvailable($chargerId, $evseId, $connectorId, $transactionId, $meterStop);
        ($this->sendStatusNotification)($chargerId, $evseId, $connectorId, 'Available');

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

    private function startTransaction(int $chargerId, array $session): array
    {
        $pendingTransactionId = $session['transaction_id'];
        $idTag = $session['id_token'];
        if (!is_string($pendingTransactionId) || !is_string($idTag)) {
            throw new RuntimeException('The OCPP 1.6 transaction is missing its pending ID or authorized tag.');
        }

        $result = ($this->request)($chargerId, 'StartTransaction', [
            'connectorId' => $this->ocpp16ConnectorId($chargerId, $session['evse_id'], $session['connector_id']),
            'idTag' => $idTag,
            'meterStart' => $session['meter_wh'],
            'timestamp' => gmdate(DATE_ATOM),
        ]);
        $transactionId = $result['transactionId'] ?? null;
        if (($result['idTagInfo']['status'] ?? null) !== 'Accepted' || !is_int($transactionId)) {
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

        $this->outletSessions->replacePendingTransactionId(
            $chargerId,
            $session['evse_id'],
            $session['connector_id'],
            $pendingTransactionId,
            $transactionId,
            $idTag,
        );
        ($this->sendStatusNotification)($chargerId, $session['evse_id'], $session['connector_id'], 'Occupied');
        $meterValues = $this->meterValueReporter->beginTransactionValue($chargerId, $session['meter_wh']);
        if ($meterValues !== null) {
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
                'transactionId' => $transactionId,
                'meterValue' => $meterValues,
            ]);
        }

        return ['status' => 'Started', 'transactionId' => $transactionId];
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

    private function requiredOutletId(array $payload, string $key): int
    {
        $value = $payload[$key] ?? null;
        if (!is_int($value) || $value < 1) {
            throw new RuntimeException('The outlet command contains an invalid EVSE or connector ID.');
        }

        return $value;
    }
}
