<?php

declare(strict_types=1);

namespace ChargerEmulator\Storage;

use PDO;

/** Persists OCPP 1.6 Authorize results for local offline authorization. */
final class Ocpp16AuthorizationCacheRepository
{
    public function __construct(private readonly PDO $database)
    {
    }

    public function remember(int $chargerId, string $idTag, array $idTagInfo): void
    {
        if (!is_string($idTagInfo['status'] ?? null)) {
            return;
        }

        $statement = $this->database->prepare(<<<'SQL'
            INSERT INTO ocpp16_authorization_cache (charger_id, id_tag, id_tag_info, expires_at, updated_at)
            VALUES (:charger_id, :id_tag, :id_tag_info, :expires_at, :updated_at)
            ON CONFLICT (charger_id, id_tag) DO UPDATE SET
                id_tag_info = excluded.id_tag_info,
                expires_at = excluded.expires_at,
                updated_at = excluded.updated_at
            SQL);
        $statement->execute([
            'charger_id' => $chargerId,
            'id_tag' => $idTag,
            'id_tag_info' => json_encode($idTagInfo, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'expires_at' => $idTagInfo['expiryDate'] ?? null,
            'updated_at' => gmdate(DATE_ATOM),
        ]);
    }

    public function clearForCharger(int $chargerId): void
    {
        $statement = $this->database->prepare('DELETE FROM ocpp16_authorization_cache WHERE charger_id = :charger_id');
        $statement->execute(['charger_id' => $chargerId]);
    }

    public function find(int $chargerId, string $idTag): ?array
    {
        $statement = $this->database->prepare(<<<'SQL'
            SELECT id_tag_info, expires_at FROM ocpp16_authorization_cache
            WHERE charger_id = :charger_id AND id_tag = :id_tag
            SQL);
        $statement->execute(['charger_id' => $chargerId, 'id_tag' => $idTag]);
        $record = $statement->fetch();
        if ($record === false) {
            return null;
        }

        $expiresAt = $record['expires_at'] === null ? false : strtotime($record['expires_at']);
        if ($expiresAt !== false && $expiresAt <= time()) {
            return null;
        }

        return json_decode($record['id_tag_info'], true, flags: JSON_THROW_ON_ERROR);
    }
}
