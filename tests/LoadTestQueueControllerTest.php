<?php

declare(strict_types=1);

use ChargerEmulator\Controller\ChargerInput;
use ChargerEmulator\Controller\OcppActionController;
use ChargerEmulator\Controller\OutletActionController;
use ChargerEmulator\Controller\OcppCommandStatusController;
use ChargerEmulator\Domain\OutletMap;
use ChargerEmulator\Http\Request;
use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\OcppCommandRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\ResetRepository;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;

function loadTestQueueFixture(): array
{
    $database = Database::connect(':memory:');
    $chargers = new ChargerRepository($database);
    $settings = new WorkspaceSettingsRepository($database);
    $commands = new OcppCommandRepository($database);
    $outletSessions = new OutletSessionRepository($database);
    $availability = new AvailabilityRepository($database);
    $resets = new ResetRepository($database, $outletSessions);
    $chargerId = $chargers->create([
        'station_identity' => 'QueuedLoadTestStation',
        'csms_url' => 'ws://csms.example/ocpp',
        'csms_password' => 'bulk-secret-do-not-return',
        'vendor_name' => 'Test Vendor',
        'model' => 'Test Model',
        'serial_number' => '',
    ]);
    $outletSessions->initialize($chargerId, (new OutletMap(1, 'independent'))->outlets());

    return [$database, $chargers, $settings, $commands, $outletSessions, $availability, $resets, $chargerId];
}

it('queues a boot command without blocking the HTTP request and exposes only its safe result status', function (): void {
    [$database, $chargers, $settings, $commands, $outlets, $availability, $resets, $chargerId] = loadTestQueueFixture();
    $controller = new OcppActionController($chargers, $settings, $commands, $outlets, $availability, $resets);

    $response = $controller->execute(new Request('POST', '/api/boot', [], [], [
        'charger_id' => $chargerId,
        'async' => true,
    ]), 'BootNotification');
    $queued = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    $queuedCommand = $commands->get($queued['command_id']);
    $statusController = new OcppCommandStatusController($commands);
    $statusResponse = $statusController->get(new Request('GET', '/api/command/status', ['command_id' => $queued['command_id']], []));
    $status = json_decode($statusResponse->body, true, flags: JSON_THROW_ON_ERROR);
    $cancelResponse = $statusController->cancel(new Request('POST', '/api/command/cancel', [], [], ['command_id' => $queued['command_id']]));
    $cancelled = json_decode($cancelResponse->body, true, flags: JSON_THROW_ON_ERROR);

    expect($response->status)->toBe(202)
        ->and($queuedCommand['status'])->toBe('pending')
        ->and($statusResponse->status)->toBe(200)
        ->and($status['status'])->toBe('pending')
        ->and($statusResponse->body)->not->toContain('payload')
        ->not->toContain('bulk-secret-do-not-return')
        ->and($cancelResponse->status)->toBe(200)
        ->and($cancelled['status'])->toBe('failed')
        ->and($cancelled['error'])->toBe('Command cancelled by user.');
});

it('queues outlet actions asynchronously for the station worker', function (): void {
    [, $chargers, $settings, $commands, $outlets, $availability, $resets, $chargerId] = loadTestQueueFixture();
    $chargers->setBootStatus($chargerId, 'Accepted');
    $controller = new OutletActionController($chargers, $commands, $outlets, $availability, $resets, $settings);

    $response = $controller->execute(new Request('POST', '/api/outlet/plug-in', [], [], [
        'charger_id' => $chargerId,
        'outlet_number' => 1,
        'async' => true,
    ]), 'PlugIn');
    $queued = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

    expect($response->status)->toBe(202)
        ->and($commands->get($queued['command_id'])['action'])->toBe('PlugIn')
        ->and($commands->get($queued['command_id'])['status'])->toBe('pending');
});
