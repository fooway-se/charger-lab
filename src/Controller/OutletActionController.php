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

/** Validates and queues simulated vehicle and charging-state changes. */
final class OutletActionController
{
    private readonly ChargerInput $chargerInput;

    public function __construct(
        private readonly ChargerRepository $chargers,
        private readonly OcppCommandRepository $commands,
        private readonly OutletSessionRepository $outletSessions,
        private readonly AvailabilityRepository $availability,
        private readonly ResetRepository $resets,
        WorkspaceSettingsRepository $settings,
    ) {
        $this->chargerInput = new ChargerInput($this->chargers, $settings);
    }

    public function execute(Request $request, string $action): Response
    {
        $asynchronous = false;
        try {
            $input = $request->body();
            $asynchronous = $this->chargerInput->booleanValue($input, 'async', false);
            $id = $this->chargerInput->chargerId($input);
            $charger = $this->chargers->get($id);
            if ($charger === null) {
                throw new InvalidArgumentException('Select a valid charger.');
            }

            $outletNumber = $this->chargerInput->integerValue($input, 'outlet_number', 0);
            $outlet = null;
            foreach ((new OutletMap((int) $charger['outlet_count'], $charger['outlet_topology']))->outlets() as $candidate) {
                if ($candidate['number'] === $outletNumber) {
                    $outlet = $candidate;
                    break;
                }
            }

            if ($outlet === null) {
                throw new InvalidArgumentException('Select a valid outlet.');
            }
            $chargingState = null;
            if ($action === 'SetChargingState') {
                $chargingState = $input['charging_state'] ?? null;
                if (!is_string($chargingState) || !in_array($chargingState, ['Charging', 'SuspendedEV', 'SuspendedEVSE'], true)) {
                    throw new InvalidArgumentException('Select Charging, SuspendedEV, or SuspendedEVSE.');
                }
            }
            if ($charger['boot_status'] !== 'Accepted') {
                return Response::json(409, ['error' => 'Accept BootNotification before simulating a vehicle.']);
            }

            $outletState = $this->outletSessions->find($id, $outlet['evse_id'], $outlet['connector_id']);
            if ($action === 'PlugIn' && ($outletState === null
                || ($outletState['connector_status'] !== 'Available'
                    && !$outletState['remote_start_pending'])
                || ($outletState['transaction_id'] !== null && !$outletState['remote_start_pending']
                    && !$outletState['authorization_pending'])
                || (!$outletState['remote_start_pending'] && !$outletState['authorization_pending']
                    && (!$this->availability->canStartTransaction($id, $outlet['evse_id'], $outlet['connector_id'])
                        || $this->resets->blocksNewTransactions($id))))) {
                return Response::json(409, ['error' => 'The selected outlet is not available for a vehicle.']);
            }
            if ($action === 'Unplug' && ($outletState === null
                || $outletState['connector_status'] !== 'Occupied'
                || $outletState['remote_start_pending']
                || $outletState['authorization_pending'])) {
                return Response::json(409, ['error' => 'The selected outlet has no vehicle to unplug.']);
            }
            if ($action === 'SetChargingState') {
                $canSuspend = $outletState !== null && $outletState['suspended_by'] === null
                    && in_array($chargingState, ['SuspendedEV', 'SuspendedEVSE'], true);
                $canResume = $outletState !== null && $outletState['suspended_by'] !== null && $chargingState === 'Charging';
                if ($outletState === null || $outletState['connector_status'] !== 'Occupied'
                    || $outletState['transaction_id'] === null || $outletState['id_token'] === null
                    || $outletState['stop_reason'] !== null || $outletState['remote_start_pending']
                    || $outletState['authorization_pending'] || (!$canSuspend && !$canResume)) {
                    return Response::json(409, ['error' => 'The selected outlet has no active authorized transaction that can change charging state.']);
                }
            }
        } catch (InvalidArgumentException $exception) {
            return Response::json(422, ['error' => $exception->getMessage()]);
        }

        $commandId = $this->commands->enqueue($id, $action, [
            'evseId' => $outlet['evse_id'],
            'connectorId' => $outlet['connector_id'],
            ...($action === 'SetChargingState' ? ['chargingState' => $chargingState] : []),
        ]);
        if ($asynchronous) {
            return Response::json(202, ['command_id' => $commandId]);
        }
        $command = $this->commands->waitForCompletion($commandId);
        if ($command === null || in_array($command['status'], ['pending', 'processing'], true)) {
            return Response::json(504, ['error' => 'The station session worker did not respond in time.']);
        }
        if ($command['status'] === 'failed') {
            return Response::json(502, ['error' => $command['error'] ?? 'The outlet action failed.']);
        }

        $result = is_array($command['result']) ? $command['result'] : [];
        $notice = match ($action) {
            'PlugIn' => 'Vehicle plugged in.',
            'Unplug' => 'Vehicle unplugged.',
            default => 'Charging state changed to ' . (string) ($result['chargingState'] ?? 'unknown') . '.',
        };

        return Response::json(200, ['notice' => $notice, 'result' => $result]);
    }
}
