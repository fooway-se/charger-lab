<?php

declare(strict_types=1);

use ChargerEmulator\Controller\BulkChargerImportController;
use ChargerEmulator\Controller\ChargerInput;
use ChargerEmulator\Http\Request;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;

function bulkImportFixture(): array
{
    $database = Database::connect(':memory:');
    $chargers = new ChargerRepository($database);
    $settings = new WorkspaceSettingsRepository($database);
    $settings->saveCsmsUrl('wss://csms.example/ocpp');
    $controller = new BulkChargerImportController($chargers, new ChargerInput($chargers, $settings));

    return [$database, $chargers, $controller];
}

function bulkImportRequest(string $csv): Request
{
    return new Request('POST', '/api/charger/import', [], [], [
        'csv' => $csv,
        'vendor_name' => 'AllMeter Lab',
        'model' => 'Load Test 2',
        'outlet_count' => 2,
        'outlet_topology' => 'independent',
    ]);
}

it('previews station identities and validates credentials without returning or saving passwords', function (): void {
    [$database, $chargers, $controller] = bulkImportFixture();
    $csv = "station_identity,password\nStation-A,secret-for-station-a\n\"Station,B\",secret-for-station-b\n";

    $response = $controller->preview(bulkImportRequest($csv));
    $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

    expect($response->status)->toBe(200)
        ->and($body['valid'])->toBeTrue()
        ->and($body['count'])->toBe(2)
        ->and(array_column($body['rows'], 'station_identity'))->toBe(['Station-A', 'Station,B'])
        ->and($response->body)->not->toContain('secret-for-station')
        ->and((int) $database->query('SELECT COUNT(*) FROM charger')->fetchColumn())->toBe(0);
});

it('imports all valid rows atomically with shared charger defaults and per-station passwords', function (): void {
    [, $chargers, $controller] = bulkImportFixture();
    $csv = "\xEF\xBB\xBFstation_identity,password\r\nStation-A,secret-for-station-a\r\nStation-B,secret-for-station-b\r\n";

    $response = $controller->import(bulkImportRequest($csv));
    $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    $rows = $chargers->all();

    expect($response->status)->toBe(201)
        ->and($body['count'])->toBe(2)
        ->and(count($body['charger_ids']))->toBe(2)
        ->and(array_column($rows, 'station_identity'))->toBe(['Station-A', 'Station-B'])
        ->and(array_column($rows, 'csms_password'))->toBe(['secret-for-station-a', 'secret-for-station-b'])
        ->and(array_column($rows, 'csms_url'))->toBe(['wss://csms.example/ocpp', 'wss://csms.example/ocpp'])
        ->and(array_column($rows, 'model'))->toBe(['Load Test 2', 'Load Test 2'])
        ->and(array_column($rows, 'outlet_count'))->toBe([2, 2])
        ->and(array_column($rows, 'outlet_topology'))->toBe(['independent', 'independent'])
        ->and($response->body)->not->toContain('secret-for-station');
});

it('rejects duplicate identities and invalid credentials without partially importing rows', function (): void {
    [$database, , $controller] = bulkImportFixture();
    $csv = "station_identity,password\nStation-A,secret-for-station-a\nStation-A,secret-for-station-b\nStation-C,\n";

    $response = $controller->import(bulkImportRequest($csv));
    $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

    expect($response->status)->toBe(422)
        ->and($body['errors'])->toContain('Row 3: station identity is duplicated in this CSV.')
        ->toContain('Row 4: station identity and password are required.')
        ->and((int) $database->query('SELECT COUNT(*) FROM charger')->fetchColumn())->toBe(0)
        ->and($response->body)->not->toContain('secret-for-station');
});

it('rejects identities already configured in the workspace', function (): void {
    [, $chargers, $controller] = bulkImportFixture();
    $chargers->create([
        'station_identity' => 'AlreadyConfigured',
        'csms_url' => 'wss://csms.example/ocpp',
        'vendor_name' => 'Existing',
        'model' => 'Existing',
        'serial_number' => '',
    ]);

    $response = $controller->preview(bulkImportRequest("station_identity,password\nAlreadyConfigured,secret-for-station-a\n"));
    $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

    expect($response->status)->toBe(200)
        ->and($body['valid'])->toBeFalse()
        ->and($body['errors'])->toContain('Row 2: station identity is already configured.')
        ->and($response->body)->not->toContain('secret-for-station-a');
});
