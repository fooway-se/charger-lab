<?php

declare(strict_types=1);

use ChargerEmulator\Domain\OutletMap;
use ChargerEmulator\Protocol\Connection;
use ChargerEmulator\Protocol\MeterValueReporter;
use ChargerEmulator\Protocol\Ocpp16TransactionManager;
use ChargerEmulator\Protocol\OcppClient;
use ChargerEmulator\Protocol\OcppProtocolException;
use ChargerEmulator\Protocol\TransactionEventDelivery;
use ChargerEmulator\Storage\AvailabilityRepository;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;
use ChargerEmulator\Storage\OfflineStatusRepository;
use ChargerEmulator\Storage\Ocpp16AuthorizationCacheRepository;
use ChargerEmulator\Storage\Ocpp16TransactionMessageRepository;
use ChargerEmulator\Storage\OcppCommandRepository;
use ChargerEmulator\Storage\OutletSessionRepository;
use ChargerEmulator\Storage\ResetRepository;
use ChargerEmulator\Storage\TransactionEventOutboxRepository;

it('uses TransactionMessageAttempts to stop retrying StartTransaction with its same message ID', function (): void {
    $database = Database::connect(':memory:');
    $chargers = new ChargerRepository($database);
    $chargerId = $chargers->createDefault();
    $outlets = new OutletSessionRepository($database);
    $outlets->initialize($chargerId, (new OutletMap(1, 'independent'))->outlets());
    $outlets->markOccupied($chargerId, 1, 1, 'pending-start-id');
    $settings = new DeviceModelSettingsRepository($database);
    $settings->set($chargerId, 'Ocpp16TransactionMessageAttempts', '2');
    $settings->set($chargerId, 'Ocpp16TransactionMessageRetryInterval', '0');
    $clientFactory = static fn (int $_): OcppClient => new OcppClient(new class implements Connection {
        public function send(string $message): void
        {
        }

        public function receive(): string
        {
            throw new RuntimeException('The test does not send transaction events.');
        }
    });
    $transactionEvents = new TransactionEventDelivery(
        new TransactionEventOutboxRepository($database),
        $outlets,
        $settings,
        $clientFactory,
        new OfflineStatusRepository($database),
    );
    $messages = new Ocpp16TransactionMessageRepository($database);
    $requests = [];
    $request = static function (
        int $requestedChargerId,
        string $action,
        array $payload,
        ?string $messageId,
    ) use (&$requests): array {
        $requests[] = [$action, $messageId];
        if ($action === 'Authorize') {
            return ['idTagInfo' => ['status' => 'Accepted']];
        }

        throw new OcppProtocolException('CSMS returned OCPP-J CALLERROR InternalError: temporary failure');
    };
    $transactions = new Ocpp16TransactionManager(
        $chargers,
        new OcppCommandRepository($database),
        $outlets,
        new AvailabilityRepository($database),
        new ResetRepository($database, $outlets),
        $settings,
        new MeterValueReporter($outlets, $settings, $transactionEvents, $clientFactory),
        new Ocpp16AuthorizationCacheRepository($database),
        $messages,
        $request,
        static fn (int $_): bool => true,
        static function (int $chargerId, int $evseId, int $connectorId, string $status): void {
        },
        static fn (int $_): bool => false,
    );

    expect(fn () => $transactions->authorize(
        $chargerId,
        ['idToken' => ['idToken' => 'TAG-RETRY', 'type' => 'ISO14443']],
        ['evse_id' => 1, 'connector_id' => 1],
    ))->toThrow(OcppProtocolException::class);
    $queued = $messages->find($chargerId, 'pending-start-id');
    expect($queued['start_attempts'])->toBe(1)
        ->and($queued['start_status'])->toBe('pending');

    expect(fn () => $transactions->deliverPendingTransactionMessages($chargerId))
        ->toThrow(OcppProtocolException::class);
    $failed = $messages->find($chargerId, 'pending-start-id');

    expect(array_column($requests, 0))->toBe(['Authorize', 'StartTransaction', 'StartTransaction'])
        ->and($requests[1][1])->toBe($requests[2][1])
        ->and($failed['start_attempts'])->toBe(2)
        ->and($failed['start_status'])->toBe('discarded')
        ->and($outlets->find($chargerId, 1, 1)['id_token'])->toBeNull();
})->group('unit');
