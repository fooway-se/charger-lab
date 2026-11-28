<?php

declare(strict_types=1);

use ChargerEmulator\Domain\OutletMap;
use ChargerEmulator\Protocol\MeterValueReporter;
use ChargerEmulator\Protocol\OcppClient;
use ChargerEmulator\Protocol\OutletTransactionManager;
use ChargerEmulator\Protocol\TransactionEventDelivery;
use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;
use ChargerEmulator\Storage\OfflineStatusRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\ResetRepository;
use ChargerEmulator\Storage\TransactionEventOutboxRepository;

it('ends an outlet transaction and queues its final event while the station is offline', function (): void {
    $database = Database::connect(':memory:');
    $chargers = new ChargerRepository($database);
    $chargerId = $chargers->createDefault();
    $outlets = new OutletSessionRepository($database);
    $outlets->initialize($chargerId, (new OutletMap(1, 'independent'))->outlets());
    $outlets->markOccupied($chargerId, 1, 1, 'transaction-1');
    $deviceModelSettings = new DeviceModelSettingsRepository($database);
    $outbox = new TransactionEventOutboxRepository($database);
    $clientFactory = static fn (int $_): OcppClient => throw new RuntimeException('The offline transaction must not send a WebSocket request.');
    $transactionEvents = new TransactionEventDelivery(
        $outbox,
        $outlets,
        $deviceModelSettings,
        $clientFactory,
        new OfflineStatusRepository($database),
    );
    $meterValues = new MeterValueReporter($outlets, $deviceModelSettings, $transactionEvents, $clientFactory);
    $reportedStatuses = [];
    $transactions = new OutletTransactionManager(
        $chargers,
        $outlets,
        new AvailabilityRepository($database),
        new ResetRepository($database, $outlets),
        $deviceModelSettings,
        $transactionEvents,
        $meterValues,
        static fn (int $_): bool => false,
        static fn (int $_): bool => false,
        static function (int $charger, int $evse, int $connector, string $status) use (&$reportedStatuses): void {
            $reportedStatuses[] = [$charger, $evse, $connector, $status];
        },
    );

    $transactions->endTransaction(
        $chargerId,
        $outlets->find($chargerId, 1, 1),
        'EVDisconnected',
        'EVDisconnected',
    );

    $session = $outlets->find($chargerId, 1, 1);
    $queuedEvent = $outbox->nextPending($chargerId);

    expect($session['connector_status'])->toBe('Available')
        ->and($session['transaction_id'])->toBeNull()
        ->and($queuedEvent['payload']['eventType'])->toBe('Ended')
        ->and($queuedEvent['payload']['triggerReason'])->toBe('EVDisconnected')
        ->and($reportedStatuses)->toBe([[$chargerId, 1, 1, 'Available']]);
});

it('starts an offline plug-in transaction in the outlet transaction manager', function (): void {
    $database = Database::connect(':memory:');
    $chargers = new ChargerRepository($database);
    $chargerId = $chargers->createDefault();
    $outlets = new OutletSessionRepository($database);
    $outlets->initialize($chargerId, (new OutletMap(1, 'independent'))->outlets());
    $deviceModelSettings = new DeviceModelSettingsRepository($database);
    $outbox = new TransactionEventOutboxRepository($database);
    $clientFactory = static fn (int $_): OcppClient => throw new RuntimeException('The offline transaction must not send a WebSocket request.');
    $transactionEvents = new TransactionEventDelivery(
        $outbox,
        $outlets,
        $deviceModelSettings,
        $clientFactory,
        new OfflineStatusRepository($database),
    );
    $meterValues = new MeterValueReporter($outlets, $deviceModelSettings, $transactionEvents, $clientFactory);
    $reportedStatuses = [];
    $transactions = new OutletTransactionManager(
        $chargers,
        $outlets,
        new AvailabilityRepository($database),
        new ResetRepository($database, $outlets),
        $deviceModelSettings,
        $transactionEvents,
        $meterValues,
        static fn (int $_): bool => false,
        static fn (int $_): bool => false,
        static function (int $charger, int $evse, int $connector, string $status) use (&$reportedStatuses): void {
            $reportedStatuses[] = [$charger, $evse, $connector, $status];
        },
    );

    $result = $transactions->plugIn($chargerId, ['evseId' => 1, 'connectorId' => 1]);

    $session = $outlets->find($chargerId, 1, 1);
    $queuedEvent = $outbox->nextPending($chargerId);
    expect($result['status'])->toBe('PluggedIn')
        ->and($session['connector_status'])->toBe('Occupied')
        ->and($session['transaction_id'])->toBe($result['transactionId'])
        ->and($queuedEvent['payload']['eventType'])->toBe('Started')
        ->and($reportedStatuses)->toBe([[$chargerId, 1, 1, 'Occupied']]);
});
