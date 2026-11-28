<?php

declare(strict_types=1);

namespace ChargerEmulator\Controller;

use ChargerEmulator\Domain\OutletMap;
use ChargerEmulator\Http\Request;
use ChargerEmulator\Http\Response;
use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\OcppCommandRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\ResetRepository;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;
use InvalidArgumentException;

/** Validates station-level OCPP calls initiated from the test bench. */
final class OcppActionController
{
    private readonly ChargerInput $chargerInput;

    public function __construct(
        private readonly ChargerRepository $chargers,
        WorkspaceSettingsRepository $settings,
        private readonly OcppCommandRepository $commands,
        private readonly OutletSessionRepository $outletSessions,
        private readonly AvailabilityRepository $availability,
        private readonly ResetRepository $resets,
    ) {
        $this->chargerInput = new ChargerInput($this->chargers, $settings);
    }

    public function coldBoot(Request $request): Response
    {
        try {
            $id = $this->chargerInput->chargerId($request->body());
            $charger = $this->chargers->get($id);
            if ($charger === null) {
                throw new InvalidArgumentException('Select a valid charger.');
            }
            if ($charger['boot_status'] !== 'Accepted') {
                return Response::json(409, ['error' => 'Accept BootNotification before cold booting the charger.']);
            }
        } catch (InvalidArgumentException $exception) {
            return Response::json(422, ['error' => $exception->getMessage()]);
        }

        $commandId = $this->commands->enqueue($id, 'ColdBoot', []);
        $command = $this->commands->waitForCompletion($commandId);
        if ($command === null || in_array($command['status'], ['pending', 'processing'], true)) {
            return Response::json(504, ['error' => 'The station session worker did not respond in time.']);
        }
        if ($command['status'] === 'failed') {
            return Response::json(502, ['error' => $command['error'] ?? 'The charger could not cold boot.']);
        }

        return Response::json(200, ['notice' => 'Cold boot started.', 'result' => $command['result'] ?? []]);
    }

    public function execute(Request $request, string $action): Response
    {
        $outlet = null;
        $asynchronous = false;
        try {
            $input = $request->body();
            $asynchronous = $this->chargerInput->booleanValue($input, 'async', false);
            $id = $this->chargerInput->chargerId($input);
            $charger = $this->chargerInput->validatedCharger($id, $input);
            $current = $this->chargers->get($id);
            if ($action === 'BootNotification'
                && in_array($current['boot_status'] ?? null, ['Pending', 'Rejected'], true)
                && is_string($current['boot_retry_at'] ?? null)
                && ($retryTimestamp = strtotime($current['boot_retry_at'])) !== false
                && $retryTimestamp > time()) {
                return Response::json(409, ['error' => 'Wait for the CSMS BootNotification retry interval before retrying.']);
            }
            if ($action === 'Authorize' && ($current['boot_status'] ?? null) !== 'Accepted') {
                return Response::json(409, ['error' => 'Accept BootNotification before authorizing a vehicle.']);
            }
            $token = $action === 'Authorize' ? $this->chargerInput->requiredString($input, 'rfid_token') : null;
            if ($action === 'Authorize' && array_key_exists('outlet_number', $input)) {
                $outletNumber = $this->chargerInput->integerValue($input, 'outlet_number', 0);
                foreach ((new OutletMap($charger['outlet_count'], $charger['outlet_topology']))->outlets() as $candidate) {
                    if ($candidate['number'] === $outletNumber) {
                        $outlet = ['evse_id' => $candidate['evse_id'], 'connector_id' => $candidate['connector_id']];
                        break;
                    }
                }

                if ($outlet === null) {
                    throw new InvalidArgumentException('Select a valid outlet for this RFID token.');
                }

                $outletState = $this->outletSessions->find($id, $outlet['evse_id'], $outlet['connector_id']);
                if ($outletState === null) {
                    return Response::json(409, ['error' => 'The selected outlet is not available for authorization.']);
                }
                if ($outletState['authorization_pending']) {
                    return Response::json(409, ['error' => 'This outlet is already waiting for the authorized vehicle.']);
                }

                if ($outletState['connector_status'] === 'Available' && $outletState['transaction_id'] === null) {
                    if (!$this->availability->canStartTransaction($id, $outlet['evse_id'], $outlet['connector_id'])
                        || $this->resets->blocksNewTransactions($id)) {
                        return Response::json(409, ['error' => 'The selected outlet is not available for a new transaction.']);
                    }
                } elseif ($outletState['connector_status'] !== 'Occupied' || $outletState['transaction_id'] === null) {
                    return Response::json(409, ['error' => 'The selected outlet cannot start an authorization-first transaction.']);
                }

                if ($outletState['id_token'] === $token
                    && !$outletState['remote_start_pending']
                    && $outletState['stop_reason'] === null) {
                    $action = 'LocalStop';
                }
            }
        } catch (InvalidArgumentException $exception) {
            return Response::json(422, ['error' => $exception->getMessage()]);
        }

        if (in_array($action, ['Authorize', 'LocalStop'], true) && trim((string) $token) === '') {
            return Response::json(422, ['error' => 'Enter an RFID token to present.']);
        }

        $this->chargers->save($id, $charger);
        $payload = $action === 'BootNotification'
            ? [
                'chargingStation' => array_filter([
                    'model' => $charger['model'],
                    'vendorName' => $charger['vendor_name'],
                    'serialNumber' => $charger['serial_number'] !== '' ? $charger['serial_number'] : null,
                ], static fn (mixed $value): bool => $value !== null),
                'reason' => 'PowerUp',
            ]
            : ['idToken' => ['idToken' => $token, 'type' => 'ISO14443']];
        if ($outlet !== null) {
            $payload['_outlet'] = $outlet;
        }

        $commandId = $this->commands->enqueue($id, $action, $payload);
        if ($asynchronous) {
            return Response::json(202, ['command_id' => $commandId]);
        }
        $command = $this->commands->waitForCompletion($commandId);
        if ($command === null || in_array($command['status'], ['pending', 'processing'], true)) {
            return Response::json(504, ['error' => 'The station session worker did not respond in time.']);
        }
        if ($command['status'] === 'failed') {
            return Response::json(502, ['error' => $command['error'] ?? 'The OCPP request failed.']);
        }

        $result = is_array($command['result']) ? $command['result'] : [];
        $notice = match ($action) {
            'BootNotification' => 'BootNotification received: ' . (string) ($result['status'] ?? 'unknown') . '.',
            'LocalStop' => 'Local RFID stop requested.',
            default => 'RFID token response: ' . (string) ($result['idTokenInfo']['status'] ?? 'Unknown response') . '.',
        };

        return Response::json(200, ['notice' => $notice, 'result' => $result]);
    }
}
