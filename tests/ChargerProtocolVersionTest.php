<?php

declare(strict_types=1);

use ChargerEmulator\Controller\ChargerInput;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;

it('persists the selected protocol version for a charger', function (): void {
    $database = Database::connect(':memory:');
    $chargers = new ChargerRepository($database);

    $chargerId = $chargers->create([
        'station_identity' => 'Ocpp16Station',
        'csms_url' => 'ws://localhost:9000/ocpp',
        'vendor_name' => 'Test Vendor',
        'model' => 'Test Model',
        'serial_number' => '',
        'protocol_version' => 'ocpp1.6',
    ]);

    expect($chargers->get($chargerId)['protocol_version'] ?? null)->toBe('ocpp1.6');
});

it('defaults new chargers to OCPP 2.0.1 and validates per-charger protocol selection', function (): void {
    $database = Database::connect(':memory:');
    $chargers = new ChargerRepository($database);
    $settings = new WorkspaceSettingsRepository($database);
    $chargerId = $chargers->create([
        'station_identity' => 'ProtocolDefault',
        'csms_url' => 'ws://localhost:9000/ocpp',
        'vendor_name' => 'Test Vendor',
        'model' => 'Test Model',
        'serial_number' => '',
    ]);
    $input = new ChargerInput($chargers, $settings);
    $defaultProtocolVersion = $chargers->get($chargerId)['protocol_version'] ?? null;
    $selectedCharger = $input->validatedCharger($chargerId, ['protocol_version' => 'ocpp1.6']);
    $chargers->save($chargerId, $selectedCharger);

    expect($defaultProtocolVersion)->toBe('ocpp2.0.1')
        ->and($chargers->get($chargerId)['protocol_version'] ?? null)
        ->toBe('ocpp1.6')
        ->and(fn () => $input->validatedCharger($chargerId, ['protocol_version' => 'ocpp2.1']))
        ->toThrow(InvalidArgumentException::class);
});

it('exposes protocol selection in the charger settings form', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');

    expect(!is_string($html))->toBeFalse()
        ->and($html)->toContain('name="protocol_version"')
        ->toContain('value="ocpp2.0.1"')
        ->toContain('value="ocpp1.6"');
});

it('labels Charger Lab as supporting both configured OCPP protocols', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');

    expect(!is_string($html))->toBeFalse()
        ->and($html)->toContain('<title>Charger Lab · OCPP-J station simulator</title>')
        ->and($html)->toContain('OCPP-J · 2.0.1 + 1.6J')
        ->and($html)->not->toContain('OCPP 2.0.1 · CORE PROFILE');
});
