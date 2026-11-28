<?php

declare(strict_types=1);

use ChargerEmulator\Controller\BulkChargerImportController;
use ChargerEmulator\Controller\ChargerInput;
use ChargerEmulator\Controller\StationStatePresenter;
use ChargerEmulator\Http\Request;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;

it('persists charger origin so CSV profiles can be shown separately from user-added chargers', function (): void {
    $database = Database::connect(':memory:');
    $chargers = new ChargerRepository($database);
    $settings = new WorkspaceSettingsRepository($database);
    $settings->saveCsmsUrl('wss://csms.example/ocpp');
    $manualId = $chargers->create([
        'station_identity' => 'ManualStation',
        'csms_url' => 'wss://csms.example/ocpp',
        'vendor_name' => 'Vendor',
        'model' => 'Model',
        'serial_number' => '',
    ]);
    $importer = new BulkChargerImportController($chargers, new ChargerInput($chargers, $settings));
    $response = $importer->import(new Request('POST', '/api/charger/import', [], [], [
        'csv' => "station_identity,password\nCsvStation,secret-for-csv-station\n",
        'vendor_name' => 'Vendor',
        'model' => 'Model',
        'outlet_count' => 1,
        'outlet_topology' => 'independent',
    ]));
    $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    $csvCharger = $chargers->get($body['charger_ids'][0]);
    $publicCsvCharger = StationStatePresenter::publicCharger($csvCharger);

    expect($response->status)->toBe(201)
        ->and($chargers->get($manualId)['creation_source'] ?? null)->toBe('manual')
        ->and($csvCharger['creation_source'] ?? null)->toBe('csv')
        ->and($publicCsvCharger['creation_source'] ?? null)->toBe('csv')
        ->and(isset($publicCsvCharger['csms_password']))->toBeFalse();
});

it('allows an existing charger to be assigned to the load-test view', function (): void {
    $database = Database::connect(':memory:');
    $chargers = new ChargerRepository($database);
    $settings = new WorkspaceSettingsRepository($database);
    $chargerId = $chargers->create([
        'station_identity' => 'MoveToLoadTest',
        'csms_url' => 'ws://csms.example/ocpp',
        'vendor_name' => 'Vendor',
        'model' => 'Model',
        'serial_number' => '',
    ]);
    $input = new ChargerInput($chargers, $settings);

    $validated = $input->validatedCharger($chargerId, ['creation_source' => 'csv']);
    $chargers->save($chargerId, $validated);

    expect($validated['creation_source'])->toBe('csv');
    expect($chargers->get($chargerId)['creation_source'])->toBe('csv');
});
