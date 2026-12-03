<?php

declare(strict_types=1);

use ChargerEmulator\Domain\Ocpp16ConfigurationRequestHandler;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;

it('returns requested OCPP 1.6 configuration and reports unsupported keys', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $handler = new Ocpp16ConfigurationRequestHandler(
        new DeviceModelSettingsRepository($database),
        $chargerId,
        2,
    );

    expect($handler->getConfiguration([
        'key' => ['HeartbeatInterval', 'ConnectionTimeOut', 'NumberOfConnectors', 'SupportedFeatureProfiles', 'UnsupportedKey'],
    ]))->toBe([
        'configurationKey' => [
            ['key' => 'HeartbeatInterval', 'value' => '300', 'readonly' => false],
            ['key' => 'ConnectionTimeOut', 'value' => '30', 'readonly' => false],
            ['key' => 'NumberOfConnectors', 'value' => '2', 'readonly' => true],
            ['key' => 'SupportedFeatureProfiles', 'value' => 'Core', 'readonly' => true],
        ],
        'unknownKey' => ['UnsupportedKey'],
    ]);
});

it('changes supported OCPP 1.6 settings and rejects read-only, invalid and unsupported keys', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $settings = new DeviceModelSettingsRepository($database);
    $handler = new Ocpp16ConfigurationRequestHandler($settings, $chargerId, 1);

    expect($handler->changeConfiguration(['key' => 'HeartbeatInterval', 'value' => '45']))
        ->toBe(['status' => 'Accepted'])
        ->and($settings->get($chargerId, 'HeartbeatInterval'))->toBe('45')
        ->and($handler->changeConfiguration(['key' => 'MeterValueSampleInterval', 'value' => '60']))
        ->toBe(['status' => 'Accepted'])
        ->and($settings->get($chargerId, 'TxUpdatedInterval'))->toBe('60')
        ->and($handler->changeConfiguration(['key' => 'HeartbeatInterval', 'value' => '0']))
        ->toBe(['status' => 'Rejected'])
        ->and($handler->changeConfiguration(['key' => 'NumberOfConnectors', 'value' => '3']))
        ->toBe(['status' => 'Rejected'])
        ->and($handler->changeConfiguration(['key' => 'UnsupportedKey', 'value' => '1']))
        ->toBe(['status' => 'NotSupported']);
});
