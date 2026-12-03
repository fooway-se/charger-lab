<?php

declare(strict_types=1);

use ChargerEmulator\Domain\OutletMap;
use ChargerEmulator\Protocol\Connection;
use ChargerEmulator\Protocol\MeterValueReporter;
use ChargerEmulator\Protocol\Ocpp16TransactionManager;
use ChargerEmulator\Protocol\OcppClient;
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

/** @return array{transactions:Ocpp16TransactionManager,chargerId:int,outlets:OutletSessionRepository,messages:Ocpp16TransactionMessageRepository,state:stdClass} */
function makeInvalidStartTransactionFixture(bool $connected, bool $stopTxOnInvalidId): array
{
    $database = Database::connect(':memory:');
    $chargers = new ChargerRepository($database);
    $chargerId = $chargers->createDefault();
    $outlets = new OutletSessionRepository($database);
    $outlets->initialize($chargerId, (new OutletMap(1, 'independent'))->outlets());
    $outlets->markOccupied($chargerId, 1, 1, 'invalid-start-local-id');
    $settings = new DeviceModelSettingsRepository($database);
    $settings->set($chargerId, 'StopTxOnInvalidId', $stopTxOnInvalidId ? 'true' : 'false');
    $settings->set($chargerId, 'LocalAuthorizeOffline', 'true');
    $authorizationCache = new Ocpp16AuthorizationCacheRepository($database);
    $authorizationCache->remember($chargerId, 'TAG-INVALID-AFTER-START', ['status' => 'Accepted']);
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
    $state = (object) ['connected' => $connected, 'requests' => [], 'reportedStatuses' => []];
    $request = static function (
        int $requestedChargerId,
        string $action,
        array $payload,
        ?string $messageId,
    ) use ($state): array {
        $state->requests[] = [$action, $payload, $messageId];
        return match ($action) {
            'Authorize' => ['idTagInfo' => ['status' => 'Accepted']],
            'StartTransaction' => ['transactionId' => 764, 'idTagInfo' => ['status' => 'Invalid']],
            'StopTransaction', 'MeterValues' => [],
            default => throw new RuntimeException('Unexpected OCPP action: ' . $action),
        };
    };
    $transactions = new Ocpp16TransactionManager(
        $chargers,
        new OcppCommandRepository($database),
        $outlets,
        new AvailabilityRepository($database),
        new ResetRepository($database, $outlets),
        $settings,
        new MeterValueReporter($outlets, $settings, $transactionEvents, $clientFactory),
        $authorizationCache,
        $messages,
        $request,
        static fn (int $_): bool => $state->connected,
        static function (int $chargerId, int $evseId, int $connectorId, string $status) use ($state): void {
            $state->reportedStatuses[] = $status;
        },
        static fn (int $_): bool => false,
    );

    return compact('transactions', 'chargerId', 'outlets', 'messages', 'state');
}

it('stops an invalid OCPP 1.6 start transaction when StopTransactionOnInvalidId is enabled', function (): void {
    ['transactions' => $transactions, 'chargerId' => $chargerId, 'outlets' => $outlets, 'messages' => $messages, 'state' => $state]
        = makeInvalidStartTransactionFixture(true, true);

    $result = $transactions->authorize(
        $chargerId,
        ['idToken' => ['idToken' => 'TAG-INVALID-AFTER-START', 'type' => 'ISO14443']],
        ['evse_id' => 1, 'connector_id' => 1],
    );

    expect($result['idTagInfo']['status'] ?? null)->toBe('Accepted')
        ->and(array_column($state->requests, 0))->toBe(['Authorize', 'StartTransaction', 'StopTransaction'])
        ->and($state->requests[2][1])->toMatchArray(['transactionId' => 764, 'reason' => 'DeAuthorized'])
        ->and($state->reportedStatuses)->toBe(['Occupied', 'Finishing'])
        ->and($outlets->find($chargerId, 1, 1)['connector_status'])->toBe('Available')
        ->and($messages->findForTransaction($chargerId, '764'))->toBeNull();
})->group('unit');

it('keeps an invalid OCPP 1.6 start transaction active when StopTransactionOnInvalidId is disabled', function (): void {
    ['transactions' => $transactions, 'chargerId' => $chargerId, 'outlets' => $outlets, 'state' => $state]
        = makeInvalidStartTransactionFixture(true, false);

    $transactions->authorize(
        $chargerId,
        ['idToken' => ['idToken' => 'TAG-INVALID-AFTER-START', 'type' => 'ISO14443']],
        ['evse_id' => 1, 'connector_id' => 1],
    );

    expect(array_column($state->requests, 0))->toBe(['Authorize', 'StartTransaction', 'MeterValues'])
        ->and($state->reportedStatuses)->toBe(['Occupied'])
        ->and($outlets->find($chargerId, 1, 1)['transaction_id'])->toBe('764')
        ->and($outlets->find($chargerId, 1, 1)['id_token'])->toBe('TAG-INVALID-AFTER-START');
})->group('unit');

it('applies StopTransactionOnInvalidId when an offline start receives its response during replay', function (): void {
    ['transactions' => $transactions, 'chargerId' => $chargerId, 'outlets' => $outlets, 'messages' => $messages, 'state' => $state]
        = makeInvalidStartTransactionFixture(false, true);

    $queued = $transactions->authorize(
        $chargerId,
        ['idToken' => ['idToken' => 'TAG-INVALID-AFTER-START', 'type' => 'ISO14443']],
        ['evse_id' => 1, 'connector_id' => 1],
    );
    $state->connected = true;
    $transactions->deliverPendingTransactionMessages($chargerId);

    expect($queued['idTagInfo']['status'] ?? null)->toBe('Accepted')
        ->and(array_column($state->requests, 0))->toBe(['StartTransaction', 'StopTransaction'])
        ->and($state->requests[1][1])->toMatchArray(['transactionId' => 764, 'reason' => 'DeAuthorized'])
        ->and($state->reportedStatuses)->toBe(['Occupied', 'Finishing'])
        ->and($outlets->find($chargerId, 1, 1)['connector_status'])->toBe('Available')
        ->and($messages->findForTransaction($chargerId, '764'))->toBeNull();
})->group('unit');
