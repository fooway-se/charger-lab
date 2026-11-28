<?php

declare(strict_types=1);

namespace ChargerEmulator\Controller;

use ChargerEmulator\Http\Request;
use ChargerEmulator\Http\Response;
use ChargerEmulator\Protocol\OcppConnectionUrl;
use ChargerEmulator\Protocol\WebSocketConnection;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\ExchangeRepository;
use ChargerEmulator\Storage\OcppCommandRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\ResetRepository;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;
use InvalidArgumentException;
use Throwable;

/**
 * Coordinates station configuration, OCPP requests, and the local exchange log.
 */
final class StationController
{
    private readonly ChargerInput $chargerInput;

    private readonly StationStatePresenter $statePresenter;

    public function __construct(
        private readonly ChargerRepository $chargers,
        private readonly ExchangeRepository $logs,
        private readonly WorkspaceSettingsRepository $settings,
        private readonly OcppCommandRepository $commands,
        private readonly OutletSessionRepository $outletSessions,
        private readonly AvailabilityRepository $availability,
        private readonly ResetRepository $resets,
    ) {
        $this->chargerInput = new ChargerInput($this->chargers, $this->settings);
        $this->statePresenter = new StationStatePresenter(
            $this->chargers,
            $this->logs,
            $this->settings,
            $this->outletSessions,
            $this->availability,
            $this->resets,
        );
    }

    public function state(Request $request): Response
    {
        return Response::json(200, $this->statePresenter->build());
    }

    public function saveWorkspaceSettings(Request $request): Response
    {
        try {
            $url = $this->chargerInput->requiredString($request->body(), 'default_csms_url');
            $this->chargerInput->validateCsmsUrl($url);
        } catch (InvalidArgumentException $exception) {
            return $this->invalidInputResponse($exception);
        }

        $this->settings->saveCsmsUrl($url);

        return Response::json(200, ['notice' => 'Workspace CSMS URL saved.', 'default_csms_url' => $url]);
    }

    public function saveTlsSettings(Request $request): Response
    {
        try {
            $input = $request->body();
            $serverName = $input['tls_server_name'] ?? '';
            if (!is_string($serverName)) {
                throw new InvalidArgumentException('TLS server name must be a string.');
            }
            $serverName = trim($serverName);
            $this->chargerInput->validateTlsServerName($serverName);

            $current = $this->settings->getTlsSettings();
            $clearCertificate = $this->chargerInput->booleanValue($input, 'clear_tls_ca_certificate', false);
            $certificate = $clearCertificate ? '' : ($input['tls_ca_certificate'] ?? '');
            if (!is_string($certificate)) {
                throw new InvalidArgumentException('TLS CA certificate must be a PEM string.');
            }
            if ($certificate === '' && !$clearCertificate) {
                $certificate = $current['tls_ca_certificate'];
            }
            if (strlen($certificate) > 65_536) {
                throw new InvalidArgumentException('TLS CA certificate must be 64 KiB or smaller.');
            }
            if ($certificate !== '' && (!str_contains($certificate, '-----BEGIN CERTIFICATE-----')
                || @openssl_x509_read($certificate) === false)) {
                throw new InvalidArgumentException('TLS CA certificate must contain a valid PEM X.509 certificate.');
            }
        } catch (InvalidArgumentException $exception) {
            return $this->invalidInputResponse($exception);
        }

        $this->settings->saveTlsSettings($serverName, $certificate);

        return Response::json(200, [
            'notice' => 'TLS trust settings saved.',
            'tls_server_name' => $serverName,
            'has_tls_ca_certificate' => $certificate !== '',
        ]);
    }

    public function testConnection(Request $request): Response
    {
        try {
            $chargerId = $this->chargerInput->chargerId($request->body());
        } catch (InvalidArgumentException $exception) {
            return $this->invalidInputResponse($exception);
        }

        $charger = $this->chargers->get($chargerId);
        if ($charger === null) {
            return Response::json(404, ['error' => 'The requested charger does not exist.']);
        }
        if ($charger['connection_status'] === 'Connected') {
            return Response::json(409, [
                'error' => 'The charger is already connected to a CSMS. Use the test bench, or reconnect after changing its setup.',
            ]);
        }

        $endpoint = (bool) $charger['uses_default_csms']
            ? $this->settings->getCsmsUrl()
            : $charger['csms_url'];
        $tlsSettings = $this->settings->getTlsSettings();

        try {
            $connectionUrl = OcppConnectionUrl::fromEndpoint($endpoint, $charger['station_identity']);
            $connection = new WebSocketConnection(
                $connectionUrl,
                timeoutSeconds: 5,
                username: $charger['station_identity'],
                password: $charger['csms_password'],
                tlsServerName: $tlsSettings['tls_server_name'] !== '' ? $tlsSettings['tls_server_name'] : null,
                tlsCaCertificatePem: $tlsSettings['tls_ca_certificate'] !== '' ? $tlsSettings['tls_ca_certificate'] : null,
            );
            unset($connection);
        } catch (Throwable $exception) {
            return Response::json(502, ['error' => 'Connection test failed: ' . $exception->getMessage()]);
        }

        return Response::json(200, [
            'notice' => 'WebSocket connection succeeded and negotiated ocpp2.0.1. No OCPP request was sent.',
        ]);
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
            'charger' => $this->statePresenter->publicCharger($this->chargers->get($id) ?? []),
        ]);
    }

    public function coldBoot(Request $request): Response
    {
        try {
            $input = $request->body();
            $id = $this->chargerInput->chargerId($input);
            $charger = $this->chargers->get($id);
            if ($charger === null) {
                throw new InvalidArgumentException('Select a valid charger.');
            }
            if ($charger['boot_status'] !== 'Accepted') {
                return Response::json(409, ['error' => 'Accept BootNotification before cold booting the charger.']);
            }
        } catch (InvalidArgumentException $exception) {
            return $this->invalidInputResponse($exception);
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
