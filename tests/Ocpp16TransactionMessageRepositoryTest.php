<?php

declare(strict_types=1);

use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\Ocpp16TransactionMessageRepository;

it('keeps StartTransaction before StopTransaction and reuses the CSMS transaction ID on replay', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $messages = new Ocpp16TransactionMessageRepository($database);

    $transaction = $messages->queueStart($chargerId, 1, 1, 'offline-local-transaction', [
        'connectorId' => 1,
        'idTag' => 'TAG-OFFLINE',
        'meterStart' => 0,
        'timestamp' => '2026-12-03T08:00:00+00:00',
    ]);
    $messages->queueStop($chargerId, 'offline-local-transaction', [
        'timestamp' => '2026-12-03T08:05:00+00:00',
        'meterStop' => 1000,
        'reason' => 'EVDisconnected',
        'idTag' => 'TAG-OFFLINE',
    ]);
    $messages->markStartDelivered($transaction['id'], 4536);
    $pending = $messages->dueForCharger($chargerId);

    expect($pending)->toHaveCount(1)
        ->and($pending[0]['start_status'])->toBe('delivered')
        ->and($pending[0]['transaction_id'])->toBe(4536)
        ->and($pending[0]['stop_payload'])->toMatchArray([
            'timestamp' => '2026-12-03T08:05:00+00:00',
            'meterStop' => 1000,
            'reason' => 'EVDisconnected',
            'idTag' => 'TAG-OFFLINE',
        ]);

    $messages->markStopDelivered($transaction['id']);
    expect($messages->dueForCharger($chargerId))->toBe([]);
});

it('retries a transaction message with its original OCPP message ID after the retry interval', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $messages = new Ocpp16TransactionMessageRepository($database);
    $transaction = $messages->queueStart($chargerId, 1, 1, 'retry-local-transaction', [
        'connectorId' => 1,
        'idTag' => 'TAG-RETRY',
        'meterStart' => 0,
        'timestamp' => '2026-12-03T08:00:00+00:00',
    ]);

    $messages->recordFailure($transaction['id'], 'start', 1, 'CSMS did not acknowledge StartTransaction.');
    expect($messages->dueForCharger($chargerId))->toBe([]);

    $retry = $messages->dueForCharger($chargerId, time() + 2)[0];
    expect($retry['start_message_id'])->toBe($transaction['start_message_id'])
        ->and($retry['start_attempts'])->toBe(1)
        ->and($retry['last_error'])->toBe('CSMS did not acknowledge StartTransaction.');
});

it('finds a queued start by its CSMS transaction ID when queuing stop', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $messages = new Ocpp16TransactionMessageRepository($database);
    $start = $messages->queueStart($chargerId, 1, 1, 'local-16', ['connectorId' => 1]);
    $messages->markStartDelivered($start['id'], 4536);

    $stop = $messages->queueStop($chargerId, '4536', ['meterStop' => 1000]);

    expect($stop['id'])->toBe($start['id'])
        ->and($stop['transaction_id'])->toBe(4536)
        ->and($stop['stop_payload'])->toBe(['meterStop' => 1000]);
});

it('discards a start transaction rejected by the CSMS', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $messages = new Ocpp16TransactionMessageRepository($database);
    $start = $messages->queueStart($chargerId, 1, 1, 'local-17', ['connectorId' => 1]);

    $messages->discard($start['id']);

    expect($messages->find($chargerId, 'local-17'))->toBeNull();
});

it('retains a stop message for a transaction restored from before the outbox migration', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $messages = new Ocpp16TransactionMessageRepository($database);

    $messages->rememberStartedTransaction($chargerId, 1, 1, 4537);
    $stop = $messages->queueStop($chargerId, '4537', ['meterStop' => 1000]);

    expect($stop['start_status'])->toBe('delivered')
        ->and($stop['transaction_id'])->toBe(4537)
        ->and($stop['stop_status'])->toBe('pending');
});
