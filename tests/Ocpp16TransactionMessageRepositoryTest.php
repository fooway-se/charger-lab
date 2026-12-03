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

    $messages->recordFailure($transaction['id'], 'start', 3, 1, 'CSMS did not acknowledge StartTransaction.');
    expect($messages->dueForCharger($chargerId))->toBe([]);

    $retry = $messages->dueForCharger($chargerId, time() + 2)[0];
    expect($retry['start_message_id'])->toBe($transaction['start_message_id'])
        ->and($retry['start_attempts'])->toBe(1)
        ->and($retry['last_error'])->toBe('CSMS did not acknowledge StartTransaction.');
});

it('stops retrying StartTransaction after the configured attempts', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $messages = new Ocpp16TransactionMessageRepository($database);
    $start = $messages->queueStart($chargerId, 1, 1, 'attempt-limited-start', ['connectorId' => 1]);
    $messages->queueStop($chargerId, 'attempt-limited-start', ['meterStop' => 1000]);

    $messages->recordFailure($start['id'], 'start', 2, 0, 'CSMS returned CALLERROR.');
    expect($messages->dueForCharger($chargerId))->toHaveCount(1);
    $messages->recordFailure($start['id'], 'start', 2, 0, 'CSMS returned CALLERROR.');

    $failed = $messages->find($chargerId, 'attempt-limited-start');
    expect($failed['start_status'])->toBe('discarded')
        ->and($failed['stop_status'])->toBe('discarded')
        ->and($failed['start_attempts'])->toBe(2)
        ->and($messages->dueForCharger($chargerId))->toBe([]);
});

it('stops retrying StopTransaction after the configured attempts', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $messages = new Ocpp16TransactionMessageRepository($database);
    $start = $messages->queueStart($chargerId, 1, 1, 'attempt-limited-stop', ['connectorId' => 1]);
    $messages->markStartDelivered($start['id'], 4538);
    $messages->queueStop($chargerId, '4538', ['meterStop' => 1000]);

    $messages->recordFailure($start['id'], 'stop', 2, 0, 'CSMS returned CALLERROR.');
    expect($messages->dueForCharger($chargerId))->toHaveCount(1);
    $messages->recordFailure($start['id'], 'stop', 2, 0, 'CSMS returned CALLERROR.');

    $failed = $messages->find($chargerId, 'attempt-limited-stop');
    expect($failed['stop_status'])->toBe('discarded')
        ->and($failed['stop_attempts'])->toBe(2)
        ->and($messages->dueForCharger($chargerId))->toBe([]);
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

it('migrates existing OCPP 1.6 transaction messages to support discarded attempts', function (): void {
    $directory = sys_get_temp_dir() . '/charger-ocpp16-message-migration-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $databasePath = $directory . '/emulator.sqlite';

    try {
        $database = Database::connect($databasePath);
        $chargerId = (new ChargerRepository($database))->createDefault();
        $database->exec('DROP TABLE ocpp16_transaction_message');
        $database->exec(<<<'SQL'
            CREATE TABLE ocpp16_transaction_message (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                charger_id INTEGER NOT NULL REFERENCES charger(id) ON DELETE CASCADE,
                evse_id INTEGER NOT NULL CHECK (evse_id > 0),
                connector_id INTEGER NOT NULL CHECK (connector_id > 0),
                local_transaction_id TEXT NOT NULL,
                start_message_id TEXT NOT NULL UNIQUE,
                start_payload TEXT NOT NULL,
                start_status TEXT NOT NULL DEFAULT 'pending' CHECK (start_status IN ('pending', 'delivered')),
                transaction_id INTEGER,
                start_attempts INTEGER NOT NULL DEFAULT 0 CHECK (start_attempts >= 0),
                start_next_attempt_at INTEGER,
                stop_message_id TEXT UNIQUE,
                stop_payload TEXT,
                stop_status TEXT CHECK (stop_status IS NULL OR stop_status IN ('pending', 'delivered')),
                stop_attempts INTEGER NOT NULL DEFAULT 0 CHECK (stop_attempts >= 0),
                stop_next_attempt_at INTEGER,
                last_error TEXT,
                created_at TEXT NOT NULL,
                UNIQUE (charger_id, local_transaction_id)
            )
            SQL);
        $insert = $database->prepare(<<<'SQL'
            INSERT INTO ocpp16_transaction_message (
                charger_id, evse_id, connector_id, local_transaction_id,
                start_message_id, start_payload, created_at
            ) VALUES (:charger_id, 1, 1, 'migration-pending', 'migration-message-id', '{}', '2026-12-03T08:00:00Z')
            SQL);
        $insert->execute(['charger_id' => $chargerId]);
        unset($database);

        $database = Database::connect($databasePath);
        $messages = new Ocpp16TransactionMessageRepository($database);
        $pending = $messages->find($chargerId, 'migration-pending');
        $database->exec("UPDATE ocpp16_transaction_message SET start_status = 'discarded' WHERE local_transaction_id = 'migration-pending'");

        expect($pending['start_status'])->toBe('pending')
            ->and($messages->find($chargerId, 'migration-pending')['start_status'])->toBe('discarded');
    } finally {
        foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
});
