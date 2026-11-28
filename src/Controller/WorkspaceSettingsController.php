<?php

declare(strict_types=1);

namespace ChargerEmulator\Controller;

use ChargerEmulator\Http\Request;
use ChargerEmulator\Http\Response;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;
use InvalidArgumentException;

/** Validates and persists workspace-wide CSMS and TLS settings. */
final class WorkspaceSettingsController
{
    public function __construct(
        private readonly WorkspaceSettingsRepository $settings,
        private readonly ChargerInput $chargerInput,
    ) {
    }

    public function saveCsmsUrl(Request $request): Response
    {
        try {
            $url = $this->chargerInput->requiredString($request->body(), 'default_csms_url');
            $this->chargerInput->validateCsmsUrl($url);
        } catch (InvalidArgumentException $exception) {
            return Response::json(422, ['error' => $exception->getMessage()]);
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
            return Response::json(422, ['error' => $exception->getMessage()]);
        }

        $this->settings->saveTlsSettings($serverName, $certificate);

        return Response::json(200, [
            'notice' => 'TLS trust settings saved.',
            'tls_server_name' => $serverName,
            'has_tls_ca_certificate' => $certificate !== '',
        ]);
    }
}
