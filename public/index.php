<?php

declare(strict_types=1);

/**
 * Builds HTTP routes for the local charger emulator API.
 */
use ChargerEmulator\Controller\StationController;
use ChargerEmulator\Controller\OutletActionController;
use ChargerEmulator\Controller\OcppActionController;
use ChargerEmulator\Http\Request;
use ChargerEmulator\Http\Response;
use ChargerEmulator\Http\Router;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\ExchangeRepository;
use ChargerEmulator\Storage\OcppCommandRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\ResetRepository;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;

require __DIR__ . '/../src/autoload.php';

try {
    $request = Request::fromGlobals();
} catch (InvalidArgumentException $exception) {
    Response::json(400, ['error' => $exception->getMessage()])->send();
}

try {
    $database = Database::connect(getenv('DATA_PATH') ?: dirname(__DIR__) . '/data/emulator.sqlite');
    $outletSessions = new OutletSessionRepository($database);
    $chargers = new ChargerRepository($database);
    $logs = new ExchangeRepository($database);
    $settings = new WorkspaceSettingsRepository($database);
    $commands = new OcppCommandRepository($database);
    $availability = new AvailabilityRepository($database);
    $resets = new ResetRepository($database, $outletSessions);
    $controller = new StationController(
        $chargers,
        $logs,
        $settings,
        $commands,
        $outletSessions,
        $availability,
        $resets,
    );
    $outletActions = new OutletActionController(
        $chargers,
        $commands,
        $outletSessions,
        $availability,
        $resets,
        $settings,
    );
    $ocppActions = new OcppActionController(
        $chargers,
        $settings,
        $commands,
        $outletSessions,
        $availability,
        $resets,
    );
    $router = new Router();
    $router->add('GET', '/api/state', [$controller, 'state']);
    $router->add('POST', '/api/settings/csms', [$controller, 'saveWorkspaceSettings']);
    $router->add('POST', '/api/settings/tls', [$controller, 'saveTlsSettings']);
    $router->add('POST', '/api/connection/test', [$controller, 'testConnection']);
    $router->add('POST', '/api/charger/create', [$controller, 'create']);
    $router->add('POST', '/api/charger', [$controller, 'save']);
    $router->add('POST', '/api/charger/delete', [$controller, 'delete']);
    $router->add('POST', '/api/boot', static fn (Request $request): Response => $ocppActions->execute($request, 'BootNotification'));
    $router->add('POST', '/api/authorize', static fn (Request $request): Response => $ocppActions->execute($request, 'Authorize'));
    $router->add('POST', '/api/outlet/plug-in', static fn (Request $request): Response => $outletActions->execute($request, 'PlugIn'));
    $router->add('POST', '/api/outlet/unplug', static fn (Request $request): Response => $outletActions->execute($request, 'Unplug'));
    $router->add('POST', '/api/outlet/charging-state', static fn (Request $request): Response => $outletActions->execute($request, 'SetChargingState'));
    $router->add('POST', '/api/cold-boot', [$controller, 'coldBoot']);
    $router->add('POST', '/api/log/clear', [$controller, 'clearLog']);

    $router->dispatch($request)->send();
} catch (Throwable $exception) {
    Response::json(500, ['error' => 'The local emulator encountered an internal error.'])->send();
}
