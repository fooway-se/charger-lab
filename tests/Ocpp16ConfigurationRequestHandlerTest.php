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

it('returns every required OCPP 1.6 Core configuration key', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $handler = new Ocpp16ConfigurationRequestHandler(
        new DeviceModelSettingsRepository($database),
        $chargerId,
        1,
    );

    $configuration = $handler->getConfiguration([])['configurationKey'];
    $keys = array_column($configuration, 'key');

    expect($keys)->toContain(
        'AuthorizeRemoteTxRequests',
        'ClockAlignedDataInterval',
        'ConnectionTimeOut',
        'ConnectorPhaseRotation',
        'GetConfigurationMaxKeys',
        'HeartbeatInterval',
        'LocalAuthorizeOffline',
        'LocalPreAuthorize',
        'MeterValuesAlignedData',
        'MeterValuesSampledData',
        'MeterValueSampleInterval',
        'NumberOfConnectors',
        'ResetRetries',
        'SecurityProfile',
        'StopTransactionOnEVSideDisconnect',
        'StopTransactionOnInvalidId',
        'StopTxnAlignedData',
        'StopTxnSampledData',
        'SupportedFeatureProfiles',
        'TransactionMessageAttempts',
        'TransactionMessageRetryInterval',
        'UnlockConnectorOnEVSideDisconnect',
    )->and($keys)->toHaveCount(22)
        ->and(count(array_unique($keys)))->toBe(22)
        ->and(array_column($configuration, 'readonly', 'key'))->toMatchArray([
        'GetConfigurationMaxKeys' => true,
        'NumberOfConnectors' => true,
        'SupportedFeatureProfiles' => true,
        'SecurityProfile' => false,
        'HeartbeatInterval' => false,
        'LocalAuthorizeOffline' => false,
        'UnlockConnectorOnEVSideDisconnect' => false,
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

it('maps every writable OCPP 1.6 Core key to a persisted station setting', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $settings = new DeviceModelSettingsRepository($database);
    $handler = new Ocpp16ConfigurationRequestHandler($settings, $chargerId, 1);
    $changes = [
        'AuthorizeRemoteTxRequests' => ['true', 'AuthorizeRemoteTxRequests'],
        'ClockAlignedDataInterval' => ['60', 'Interval'],
        'ConnectionTimeOut' => ['45', 'EVConnectionTimeOut'],
        'ConnectorPhaseRotation' => ['NotApplicable', 'ConnectorPhaseRotation'],
        'HeartbeatInterval' => ['45', 'HeartbeatInterval'],
        'LocalAuthorizeOffline' => ['true', 'LocalAuthorizeOffline'],
        'LocalPreAuthorize' => ['true', 'LocalPreAuthorize'],
        'MeterValuesAlignedData' => ['Power.Active.Import', 'Measurands'],
        'MeterValuesSampledData' => ['Energy.Active.Import.Register', 'TxUpdatedMeasurands'],
        'MeterValueSampleInterval' => ['10', 'TxUpdatedInterval'],
        'ResetRetries' => ['4', 'ResetRetries'],
        'SecurityProfile' => ['2', 'SecurityProfile'],
        'StopTransactionOnEVSideDisconnect' => ['false', 'StopTxOnEVSideDisconnect'],
        'StopTransactionOnInvalidId' => ['true', 'StopTxOnInvalidId'],
        'StopTxnAlignedData' => ['', 'AlignedTxEndedMeasurands'],
        'StopTxnSampledData' => ['Power.Active.Import', 'TxEndedMeasurands'],
        'TransactionMessageAttempts' => ['5', 'Ocpp16TransactionMessageAttempts'],
        'TransactionMessageRetryInterval' => ['15', 'Ocpp16TransactionMessageRetryInterval'],
        'UnlockConnectorOnEVSideDisconnect' => ['false', 'UnlockConnectorOnEVSideDisconnect'],
    ];

    foreach ($changes as $key => [$value, $setting]) {
        expect($handler->changeConfiguration(['key' => $key, 'value' => $value]))
            ->toBe(['status' => 'Accepted'])
            ->and($settings->get($chargerId, $setting))->toBe($value);
    }
});

it('rejects invalid core configuration values without changing saved settings', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $settings = new DeviceModelSettingsRepository($database);
    $handler = new Ocpp16ConfigurationRequestHandler($settings, $chargerId, 1);

    expect($handler->changeConfiguration(['key' => 'ClockAlignedDataInterval', 'value' => '-1']))
        ->toBe(['status' => 'Rejected'])
        ->and($handler->changeConfiguration(['key' => 'LocalPreAuthorize', 'value' => 'yes']))
        ->toBe(['status' => 'Rejected'])
        ->and($handler->changeConfiguration(['key' => 'ConnectorPhaseRotation', 'value' => 'sideways']))
        ->toBe(['status' => 'Rejected'])
        ->and($settings->get($chargerId, 'Interval'))->toBe('0')
        ->and($settings->get($chargerId, 'LocalPreAuthorize'))->toBe('false');
});

it('accepts a hex encoded OCPP 1.6 AuthorizationKey only for 16 to 20 byte passwords', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $handler = new Ocpp16ConfigurationRequestHandler(new DeviceModelSettingsRepository($database), $chargerId, 1);

    expect($handler->changeConfiguration(['key' => 'AuthorizationKey', 'value' => bin2hex('OCA_OCTT_admin_test')]))
        ->toBe(['status' => 'Accepted'])
        ->and($handler->changeConfiguration(['key' => 'AuthorizationKey', 'value' => str_repeat('a1', 16)]))
        ->toBe(['status' => 'Accepted'])
        ->and($handler->changeConfiguration(['key' => 'AuthorizationKey', 'value' => str_repeat('a1', 20)]))
        ->toBe(['status' => 'Accepted'])
        ->and($handler->changeConfiguration(['key' => 'AuthorizationKey', 'value' => str_repeat('a1', 15)]))
        ->toBe(['status' => 'Rejected'])
        ->and($handler->changeConfiguration(['key' => 'AuthorizationKey', 'value' => str_repeat('a1', 21)]))
        ->toBe(['status' => 'Rejected'])
        ->and($handler->changeConfiguration(['key' => 'AuthorizationKey', 'value' => str_repeat('zz', 16)]))
        ->toBe(['status' => 'Rejected']);
});

it('allows OCPP 1.6 SecurityProfile upgrades but rejects downgrades and unsupported levels', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $settings = new DeviceModelSettingsRepository($database);
    $handler = new Ocpp16ConfigurationRequestHandler($settings, $chargerId, 1);

    expect($handler->changeConfiguration(['key' => 'SecurityProfile', 'value' => '2']))
        ->toBe(['status' => 'Accepted'])
        ->and($settings->get($chargerId, 'SecurityProfile'))->toBe('2')
        ->and($handler->changeConfiguration(['key' => 'SecurityProfile', 'value' => '1']))
        ->toBe(['status' => 'Rejected'])
        ->and($handler->changeConfiguration(['key' => 'SecurityProfile', 'value' => '3']))
        ->toBe(['status' => 'Rejected'])
        ->and($handler->changeConfiguration(['key' => 'SecurityProfile', 'value' => '0']))
        ->toBe(['status' => 'Rejected'])
        ->and($settings->get($chargerId, 'SecurityProfile'))->toBe('2');
});
