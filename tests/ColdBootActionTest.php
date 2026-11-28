<?php

declare(strict_types=1);

use ChargerEmulator\Controller\ChargerInput;
use ChargerEmulator\Controller\OcppActionController;
use ChargerEmulator\Http\Request;
use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\OcppCommandRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\ResetRepository;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;

it('rejects a cold boot before the CSMS has accepted the station', function (): void {
    $database = Database::connect(':memory:');
    $chargers = new ChargerRepository($database);
    $chargerId = $chargers->createDefault();
    $outlets = new OutletSessionRepository($database);
    $settings = new WorkspaceSettingsRepository($database);
    $commands = new OcppCommandRepository($database);
    $controller = new OcppActionController(
        $chargers,
        $settings,
        $commands,
        $outlets,
        new AvailabilityRepository($database),
        new ResetRepository($database, $outlets),
    );

    $response = $controller->coldBoot(new Request('POST', '/api/cold-boot', [], [], [
        'charger_id' => $chargerId,
    ]));
    $queuedCommands = (int) $database->query('SELECT COUNT(*) FROM ocpp_command')->fetchColumn();

    expect($response->status)->toBe(409)
        ->and($queuedCommands)->toBe(0);
});
