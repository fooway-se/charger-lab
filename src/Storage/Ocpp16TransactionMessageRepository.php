<?php

declare(strict_types=1);

namespace ChargerEmulator\Storage;

use PDO;
use RuntimeException;

/** Stores OCPP 1.6 transaction requests until the CSMS acknowledges them. */
final class Ocpp16TransactionMessageRepository
{
    public function __construct(private readonly PDO $database)
    {
    }

    public function queueStart(
        int $chargerId,
        int $evseId,
        int $connectorId,
        string $localTransactionId,
        array $payload,
    ): array {
        $existing = $this->find($chargerId, $localTransactionId);
        if ($existing !== null) {
            return $existing;
        }

        $statement = $this->database->prepare(<<<'SQL'
            INSERT INTO ocpp16_transaction_message (
                charger_id, evse_id, connector_id, local_transaction_id,
                start_message_id, start_payload, created_at
            ) VALUES (
                :charger_id, :evse_id, :connector_id, :local_transaction_id,
                :start_message_id, :start_payload, :created_at
            )
            SQL);
        $statement->execute([
            'charger_id' => $chargerId,
            'evse_id' => $evseId,
            'connector_id' => $connectorId,
            'local_transaction_id' => $localTransactionId,
            'start_message_id' => bin2hex(random_bytes(16)),
            'start_payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'created_at' => gmdate(DATE_ATOM),
        ]);

        return $this->find($chargerId, $localTransactionId)
            ?? throw new RuntimeException('The OCPP 1.6 StartTransaction message could not be queued.');
    }

    public function queueStop(int $chargerId, string $localTransactionId, array $payload): array
    {
        $transaction = $this->findForTransaction($chargerId, $localTransactionId);
        if ($transaction === null) {
            throw new RuntimeException('The OCPP 1.6 transaction has no queued StartTransaction message.');
        }
        if ($transaction['stop_status'] === null) {
            $statement = $this->database->prepare(<<<'SQL'
                UPDATE ocpp16_transaction_message
                SET stop_message_id = :stop_message_id, stop_payload = :stop_payload,
                    stop_status = 'pending', stop_next_attempt_at = NULL
                WHERE id = :id AND stop_status IS NULL
                SQL);
            $statement->execute([
                'id' => $transaction['id'],
                'stop_message_id' => bin2hex(random_bytes(16)),
                'stop_payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ]);
        }

        return $this->findForTransaction($chargerId, $localTransactionId)
            ?? throw new RuntimeException('The OCPP 1.6 StopTransaction message could not be queued.');
    }

    public function discard(int $id): void
    {
        $statement = $this->database->prepare('DELETE FROM ocpp16_transaction_message WHERE id = :id');
        $statement->execute(['id' => $id]);
    }

    public function rememberStartedTransaction(int $chargerId, int $evseId, int $connectorId, int $transactionId): void
    {
        if ($this->findForTransaction($chargerId, (string) $transactionId) !== null) {
            return;
        }

        $statement = $this->database->prepare(<<<'SQL'
            INSERT INTO ocpp16_transaction_message (
                charger_id, evse_id, connector_id, local_transaction_id,
                start_message_id, start_payload, start_status, transaction_id, created_at
            ) VALUES (
                :charger_id, :evse_id, :connector_id, :local_transaction_id,
                :start_message_id, '{}', 'delivered', :transaction_id, :created_at
            )
            SQL);
        $statement->execute([
            'charger_id' => $chargerId,
            'evse_id' => $evseId,
            'connector_id' => $connectorId,
            'local_transaction_id' => 'legacy-' . $transactionId,
            'start_message_id' => bin2hex(random_bytes(16)),
            'transaction_id' => $transactionId,
            'created_at' => gmdate(DATE_ATOM),
        ]);
    }

    public function find(int $chargerId, string $localTransactionId): ?array
    {
        $statement = $this->database->prepare(<<<'SQL'
            SELECT * FROM ocpp16_transaction_message
            WHERE charger_id = :charger_id AND local_transaction_id = :local_transaction_id
            SQL);
        $statement->execute(['charger_id' => $chargerId, 'local_transaction_id' => $localTransactionId]);
        $row = $statement->fetch();

        return $row === false ? null : $this->decode($row);
    }

    public function findById(int $id): ?array
    {
        $statement = $this->database->prepare('SELECT * FROM ocpp16_transaction_message WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();

        return $row === false ? null : $this->decode($row);
    }

    public function findForTransaction(int $chargerId, string $transactionId): ?array
    {
        $statement = $this->database->prepare(<<<'SQL'
            SELECT * FROM ocpp16_transaction_message
            WHERE charger_id = :charger_id
                AND (local_transaction_id = :local_transaction_id OR CAST(transaction_id AS TEXT) = :transaction_id)
            ORDER BY id DESC LIMIT 1
            SQL);
        $statement->execute([
            'charger_id' => $chargerId,
            'local_transaction_id' => $transactionId,
            'transaction_id' => $transactionId,
        ]);
        $row = $statement->fetch();

        return $row === false ? null : $this->decode($row);
    }

    public function dueForCharger(int $chargerId, ?int $now = null): array
    {
        $statement = $this->database->prepare(<<<'SQL'
            SELECT * FROM ocpp16_transaction_message
            WHERE charger_id = :charger_id AND (
                (start_status = 'pending' AND (start_next_attempt_at IS NULL OR start_next_attempt_at <= :now))
                OR (start_status = 'delivered' AND stop_status = 'pending'
                    AND (stop_next_attempt_at IS NULL OR stop_next_attempt_at <= :now))
            ) ORDER BY id
            SQL);
        $statement->execute(['charger_id' => $chargerId, 'now' => $now ?? time()]);

        return array_map(fn (array $row): array => $this->decode($row), $statement->fetchAll());
    }

    public function markStartDelivered(int $id, int $transactionId): void
    {
        $statement = $this->database->prepare(<<<'SQL'
            UPDATE ocpp16_transaction_message
            SET start_status = 'delivered', transaction_id = :transaction_id,
                start_next_attempt_at = NULL, last_error = NULL
            WHERE id = :id AND start_status = 'pending'
            SQL);
        $statement->execute(['id' => $id, 'transaction_id' => $transactionId]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('The queued OCPP 1.6 StartTransaction changed before acknowledgment.');
        }
    }

    public function markStopDelivered(int $id): void
    {
        $statement = $this->database->prepare(<<<'SQL'
            DELETE FROM ocpp16_transaction_message
            WHERE id = :id AND start_status = 'delivered' AND stop_status = 'pending'
            SQL);
        $statement->execute(['id' => $id]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('The queued OCPP 1.6 StopTransaction changed before acknowledgment.');
        }
    }

    public function recordFailure(
        int $id,
        string $stage,
        int $maxAttempts,
        int $retryInterval,
        string $error,
        ?int $now = null,
    ): bool
    {
        if (!in_array($stage, ['start', 'stop'], true)) {
            throw new RuntimeException('The queued OCPP 1.6 transaction message stage is invalid.');
        }

        $attemptsColumn = $stage . '_attempts';
        $nextAttemptColumn = $stage . '_next_attempt_at';
        $statusColumn = $stage . '_status';
        $select = $this->database->prepare("SELECT {$attemptsColumn} FROM ocpp16_transaction_message WHERE id = :id AND {$statusColumn} = 'pending'");
        $select->execute(['id' => $id]);
        $attemptCount = $select->fetchColumn();
        if ($attemptCount === false) {
            return false;
        }

        $nextAttempts = (int) $attemptCount + 1;
        $discarded = $nextAttempts >= max(1, $maxAttempts);
        $nextAttemptAt = $discarded ? null : ($now ?? time()) + max(0, $retryInterval);
        if ($discarded && $stage === 'start') {
            $statement = $this->database->prepare(<<<'SQL'
                UPDATE ocpp16_transaction_message
                SET start_attempts = :attempts, start_status = 'discarded', start_next_attempt_at = NULL,
                    stop_status = CASE WHEN stop_status = 'pending' THEN 'discarded' ELSE stop_status END,
                    stop_next_attempt_at = CASE WHEN stop_status = 'pending' THEN NULL ELSE stop_next_attempt_at END,
                    last_error = :last_error
                WHERE id = :id AND start_status = 'pending'
                SQL);
            $statement->execute(['id' => $id, 'attempts' => $nextAttempts, 'last_error' => $error]);

            return $statement->rowCount() === 1;
        }

        $statement = $this->database->prepare(<<<SQL
            UPDATE ocpp16_transaction_message
            SET {$attemptsColumn} = :attempts,
                {$nextAttemptColumn} = :next_attempt_at,
                {$statusColumn} = :status,
                last_error = :last_error
            WHERE id = :id AND {$statusColumn} = 'pending'
            SQL);
        $statement->execute([
            'id' => $id,
            'attempts' => $nextAttempts,
            'next_attempt_at' => $nextAttemptAt,
            'status' => $discarded ? 'discarded' : 'pending',
            'last_error' => $error,
        ]);

        return $discarded && $statement->rowCount() === 1;
    }

    private function decode(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['charger_id'] = (int) $row['charger_id'];
        $row['evse_id'] = (int) $row['evse_id'];
        $row['connector_id'] = (int) $row['connector_id'];
        $row['transaction_id'] = $row['transaction_id'] === null ? null : (int) $row['transaction_id'];
        $row['start_attempts'] = (int) $row['start_attempts'];
        $row['stop_attempts'] = (int) $row['stop_attempts'];
        $row['start_payload'] = json_decode($row['start_payload'], true, flags: JSON_THROW_ON_ERROR);
        $row['stop_payload'] = $row['stop_payload'] === null
            ? null
            : json_decode($row['stop_payload'], true, flags: JSON_THROW_ON_ERROR);

        return $row;
    }
}
