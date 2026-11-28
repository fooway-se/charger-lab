<?php

declare(strict_types=1);

use ChargerEmulator\Controller\StationStatePresenter;
use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\ExchangeRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\ResetRepository;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;

it('builds a UI state projection without exposing the station password', function (): void {
    $database = Database::connect(':memory:');
    $chargers = new ChargerRepository($database);
    $chargerId = $chargers->create([
        'station_identity' => 'PasswordHiddenStation',
        'csms_url' => 'ws://localhost:9000/ocpp',
        'csms_password' => 'one-time-test-password',
        'vendor_name' => 'Test Vendor',
        'model' => 'Test Model',
        'serial_number' => '',
    ]);
    $outletSessions = new OutletSessionRepository($database);
    $outletSessions->initialize($chargerId, [['number' => 1, 'evse_id' => 1, 'connector_id' => 1]]);

    $state = (new StationStatePresenter(
        $chargers,
        new ExchangeRepository($database),
        new WorkspaceSettingsRepository($database),
        $outletSessions,
        new AvailabilityRepository($database),
        new ResetRepository($database, $outletSessions),
    ))->build();

    expect($state['chargers'][0]['station_identity'])->toBe('PasswordHiddenStation')
        ->and($state['chargers'][0]['has_password'])->toBeTrue()
        ->and(array_key_exists('csms_password', $state['chargers'][0]))->toBeFalse()
        ->and($state['chargers'][0]['outlets'][0]['can_start_transaction'])->toBeTrue();
});
