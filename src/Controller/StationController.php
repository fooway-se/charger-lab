<?php

declare(strict_types=1);

namespace ChargerEmulator\Controller;

use ChargerEmulator\Http\Request;
use ChargerEmulator\Http\Response;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\ExchangeRepository;
use ChargerEmulator\Storage\OcppCommandRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use InvalidArgumentException;

/** Handles charger setup and persisted exchange-log actions. */
final class StationController
{
    public function __construct(
        private readonly ChargerRepository $chargers,
        private readonly ExchangeRepository $logs,
        private readonly OcppCommandRepository $commands,
        private readonly OutletSessionRepository $outletSessions,
        private readonly ChargerInput $chargerInput,
    ) {
    }

    public function create(Request $request): Response
    {
        $id = $this->chargers->createDefault();

        return Response::json(201, ['notice' => 'Charger added.', 'charger_id' => $id]);
    }

    public function save(Request $request): Response
    {
        try {
            $input = $request->body();
            $id = $this->chargerInput->chargerId($input);
            $charger = $this->chargerInput->validatedCharger($id, $input);
        } catch (InvalidArgumentException $exception) {
            return $this->invalidInputResponse($exception);
        }

        $current = $this->chargers->get($id);
        if ($current !== null
            && $this->outletSessions->hasActiveTransactions($id)
            && ($current['station_identity'] !== $charger['station_identity']
                || $current['csms_url'] !== $charger['csms_url']
                || (int) $current['outlet_count'] !== $charger['outlet_count']
                || $current['outlet_topology'] !== $charger['outlet_topology'])) {
            return Response::json(409, ['error' => 'End outlet transactions before changing the charger identity, CSMS URL, or outlet map.']);
        }

        $this->chargers->save($id, $charger);

        return Response::json(200, [
            'notice' => 'Charger configuration saved.',
            'charger' => StationStatePresenter::publicCharger($this->chargers->get($id) ?? []),
        ]);
    }

    public function clearLog(Request $request): Response
    {
        try {
            $this->logs->clear($this->chargerInput->chargerId($request->body()));
        } catch (InvalidArgumentException $exception) {
            return $this->invalidInputResponse($exception);
        }

        return Response::json(200, ['notice' => 'Exchange log cleared.']);
    }

    public function delete(Request $request): Response
    {
        try {
            $id = $this->chargerInput->chargerId($request->body());
        } catch (InvalidArgumentException $exception) {
            return $this->invalidInputResponse($exception);
        }

        if (count($this->chargers->all()) < 2) {
            return Response::json(409, ['error' => 'Keep at least one charger in the workspace.']);
        }
        if ($this->outletSessions->hasActiveTransactions($id)) {
            return Response::json(409, ['error' => 'Unplug all vehicles before removing this charger.']);
        }

        $disconnectId = $this->commands->enqueue($id, 'Disconnect', []);
        $disconnect = $this->commands->waitForCompletion($disconnectId);
        if ($disconnect === null || in_array($disconnect['status'], ['pending', 'processing'], true)) {
            return Response::json(504, ['error' => 'The station session worker did not respond in time.']);
        }
        if ($disconnect['status'] === 'failed') {
            return Response::json(502, ['error' => $disconnect['error'] ?? 'The charger could not be disconnected.']);
        }
        if ($this->outletSessions->hasActiveTransactions($id)) {
            return Response::json(409, ['error' => 'Unplug all vehicles before removing this charger.']);
        }

        $this->chargers->delete($id);

        return Response::json(200, ['notice' => 'Charger removed.']);
    }

    private function invalidInputResponse(InvalidArgumentException $exception): Response
    {
        return Response::json(422, ['error' => $exception->getMessage()]);
    }
}
