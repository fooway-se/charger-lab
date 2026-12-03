<?php

declare(strict_types=1);

namespace ChargerEmulator\Controller;

use ChargerEmulator\Http\Request;
use ChargerEmulator\Http\Response;
use ChargerEmulator\Protocol\OcppConnectionUrl;
use ChargerEmulator\Protocol\WebSocketConnection;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;
use Throwable;

/** Checks whether a configured station can negotiate its CSMS WebSocket. */
final class CsmsConnectionController
{
    public function __construct(
        private readonly ChargerRepository $chargers,
        private readonly WorkspaceSettingsRepository $settings,
        private readonly ChargerInput $chargerInput,
    ) {
    }

    public function testConnection(Request $request): Response
    {
        try {
            $chargerId = $this->chargerInput->chargerId($request->body());
        } catch (\InvalidArgumentException $exception) {
            return Response::json(422, ['error' => $exception->getMessage()]);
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
                subprotocol: $charger['protocol_version'],
            );
            unset($connection);
        } catch (Throwable $exception) {
            return Response::json(502, ['error' => 'Connection test failed: ' . $exception->getMessage()]);
        }

        return Response::json(200, [
            'notice' => 'WebSocket connection succeeded and negotiated ' . $charger['protocol_version'] . '. No OCPP request was sent.',
        ]);
    }
}
