<?php

declare(strict_types=1);

/**
 * Builds HTTP routes for the local charger emulator API.
 */
use ChargerEmulator\Controller\StationController;
use ChargerEmulator\Controller\OutletActionController;
use ChargerEmulator\Controller\OcppActionController;
use ChargerEmulator\Controller\BulkChargerImportController;
use ChargerEmulator\Controller\ChargerInput;
use ChargerEmulator\Controller\CsmsConnectionController;
use ChargerEmulator\Controller\OcppCommandStatusController;
use ChargerEmulator\Controller\StationStatePresenter;
use ChargerEmulator\Controller\WorkspaceSettingsController;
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
    $commandStatus = new OcppCommandStatusController($commands);
    $availability = new AvailabilityRepository($database);
    $resets = new ResetRepository($database, $outletSessions);
    $chargerInput = new ChargerInput($chargers, $settings);
    $controller = new StationController(
        $chargers,
        $logs,
        $commands,
        $outletSessions,
        $chargerInput,
    );
    $chargerImportController = new BulkChargerImportController($chargers, $chargerInput);
    $statePresenter = new StationStatePresenter(
        $chargers,
        $logs,
        $settings,
        $outletSessions,
        $availability,
        $resets,
    );
    $settingsController = new WorkspaceSettingsController($settings, $chargerInput);
    $connectionController = new CsmsConnectionController($chargers, $settings, $chargerInput);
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
    $router->add('GET', '/api/state', static fn (Request $request): Response => Response::json(200, $statePresenter->build()));
    $router->add('POST', '/api/settings/csms', [$settingsController, 'saveCsmsUrl']);
    $router->add('POST', '/api/settings/tls', [$settingsController, 'saveTlsSettings']);
    $router->add('POST', '/api/connection/test', [$connectionController, 'testConnection']);
    $router->add('POST', '/api/charger/create', [$controller, 'create']);
    $router->add('POST', '/api/charger/import/preview', [$chargerImportController, 'preview']);
    $router->add('POST', '/api/charger/import', [$chargerImportController, 'import']);
    $router->add('POST', '/api/charger', [$controller, 'save']);
    $router->add('POST', '/api/charger/delete', [$controller, 'delete']);
    $router->add('GET', '/api/command/status', [$commandStatus, 'get']);
    $router->add('POST', '/api/command/cancel', [$commandStatus, 'cancel']);
    $router->add('POST', '/api/boot', static fn (Request $request): Response => $ocppActions->execute($request, 'BootNotification'));
    $router->add('POST', '/api/authorize', static fn (Request $request): Response => $ocppActions->execute($request, 'Authorize'));
    $router->add('POST', '/api/outlet/plug-in', static fn (Request $request): Response => $outletActions->execute($request, 'PlugIn'));
    $router->add('POST', '/api/outlet/unplug', static fn (Request $request): Response => $outletActions->execute($request, 'Unplug'));
    $router->add('POST', '/api/outlet/charging-state', static fn (Request $request): Response => $outletActions->execute($request, 'SetChargingState'));
    $router->add('POST', '/api/cold-boot', [$ocppActions, 'coldBoot']);
    $router->add('POST', '/api/log/clear', [$controller, 'clearLog']);

    $router->dispatch($request)->send();
} catch (Throwable $exception) {
    Response::json(500, ['error' => 'The local emulator encountered an internal error.'])->send();
}
