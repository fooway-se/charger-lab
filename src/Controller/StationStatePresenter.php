<?php

declare(strict_types=1);

namespace ChargerEmulator\Controller;

use ChargerEmulator\Domain\OutletMap;
use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\ExchangeRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\ResetRepository;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;

/** Builds the public state projection consumed by the browser UI. */
final class StationStatePresenter
{
    public function __construct(
        private readonly ChargerRepository $chargers,
        private readonly ExchangeRepository $logs,
        private readonly WorkspaceSettingsRepository $settings,
        private readonly OutletSessionRepository $outletSessions,
        private readonly AvailabilityRepository $availability,
        private readonly ResetRepository $resets,
    ) {
    }

    public function build(): array
    {
        $defaultCsmsUrl = $this->settings->getCsmsUrl();
        $tlsSettings = $this->settings->getTlsSettings();
        $chargers = [];
        foreach ($this->chargers->all() as $charger) {
            $charger['uses_default_csms'] = (bool) $charger['uses_default_csms'];
            if ($charger['uses_default_csms']) {
                $charger['csms_url'] = $defaultCsmsUrl;
            }
            $charger = self::publicCharger($charger);

            $outletStates = [];
            foreach ($this->outletSessions->allForCharger((int) $charger['id']) as $outletState) {
                $outletStates[$outletState['evse_id'] . ':' . $outletState['connector_id']] = $outletState;
            }

            $chargerId = (int) $charger['id'];
            $resetPending = $this->resets->blocksNewTransactions($chargerId);
            $charger['outlets'] = array_map(function (array $outlet) use ($chargerId, $outletStates, $resetPending): array {
                $state = $outletStates[$outlet['evse_id'] . ':' . $outlet['connector_id']] ?? null;
                $outlet['connector_status'] = $this->availability->connectorStatus(
                    $chargerId,
                    $outlet['evse_id'],
                    $outlet['connector_id'],
                    $state['connector_status'] ?? 'Available',
                );
                if ($resetPending && $outlet['connector_status'] === 'Available') {
                    $outlet['connector_status'] = 'Unavailable';
                }
                $outlet['transaction_id'] = $state['transaction_id'] ?? null;
                $outlet['remote_start_pending'] = $state['remote_start_pending'] ?? false;
                $outlet['authorization_pending'] = $state['authorization_pending'] ?? false;
                $outlet['suspended_by'] = $state['suspended_by'] ?? null;
                $outlet['can_suspend_charging'] = $state !== null
                    && $state['connector_status'] === 'Occupied'
                    && $state['transaction_id'] !== null
                    && $state['id_token'] !== null
                    && $state['stop_reason'] === null
                    && !$state['remote_start_pending']
                    && !$state['authorization_pending'];
                $outlet['can_start_transaction'] = $state !== null
                    && $state['connector_status'] === 'Available'
                    && $state['transaction_id'] === null
                    && $this->availability->canStartTransaction(
                        $chargerId,
                        $outlet['evse_id'],
                        $outlet['connector_id'],
                    )
                    && !$resetPending;
                $outlet['is_charging'] = $state !== null
                    && $state['connector_status'] === 'Occupied'
                    && !$state['authorization_pending']
                    && $state['id_token'] !== null
                    && $state['stop_reason'] === null
                    && $state['suspended_by'] === null
                    && !$state['remote_start_pending'];

                return $outlet;
            }, (new OutletMap((int) $charger['outlet_count'], $charger['outlet_topology']))->outlets());
            $charger['entries'] = $this->logs->recent((int) $charger['id']);
            $chargers[] = $charger;
        }

        return [
            'settings' => [
                'default_csms_url' => $defaultCsmsUrl,
                'tls_server_name' => $tlsSettings['tls_server_name'],
                'has_tls_ca_certificate' => $tlsSettings['tls_ca_certificate'] !== '',
            ],
            'chargers' => $chargers,
        ];
    }

    public static function publicCharger(array $charger): array
    {
        $charger['has_password'] = ($charger['csms_password'] ?? '') !== '';
        unset($charger['csms_password']);

        return $charger;
    }
}
