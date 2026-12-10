<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;

final class MapRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByB24(string $entityType, string $b24Id): ?array
    {
        return $this->db->fetch(
            'SELECT * FROM entity_map WHERE entity_type = :entity_type AND b24_id = :b24_id',
            ['entity_type' => $entityType, 'b24_id' => $b24Id]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByLastochka(string $entityType, string $lastochkaId): ?array
    {
        return $this->db->fetch(
            'SELECT * FROM entity_map WHERE entity_type = :entity_type AND lastochka_id = :lastochka_id',
            ['entity_type' => $entityType, 'lastochka_id' => $lastochkaId]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM entity_map WHERE id = :id', ['id' => $id]);
    }

    public function upsert(
        string $entityType,
        ?string $b24Id,
        ?string $lastochkaId,
        ?string $b24Hash = null,
        ?string $lastochkaHash = null,
        ?string $direction = null,
        ?int $lastochkaVersion = null,
        ?string $lastochkaEventAt = null
    ): int {
        $existing = null;

        if ($b24Id !== null) {
            $existing = $this->findByB24($entityType, $b24Id);
        }

        if ($existing === null && $lastochkaId !== null) {
            $existing = $this->findByLastochka($entityType, $lastochkaId);
        }

        $now = Clock::now();

        if ($existing === null) {
            return $this->db->insert('entity_map', [
                'entity_type' => $entityType,
                'b24_id' => $b24Id,
                'lastochka_id' => $lastochkaId,
                'b24_hash' => $b24Hash,
                'lastochka_hash' => $lastochkaHash,
                'last_direction' => $direction,
                'last_source' => $direction,
                'lastochka_version' => $lastochkaVersion,
                'lastochka_event_at' => $lastochkaEventAt,
                'last_synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $fields = [
            'updated_at' => $now,
            'last_synced_at' => $now,
        ];

        if ($b24Id !== null) {
            $fields['b24_id'] = $b24Id;
        }

        if ($lastochkaId !== null) {
            $fields['lastochka_id'] = $lastochkaId;
        }

        if ($b24Hash !== null) {
            $fields['b24_hash'] = $b24Hash;
        }

        if ($lastochkaHash !== null) {
            $fields['lastochka_hash'] = $lastochkaHash;
        }

        if ($direction !== null) {
            $fields['last_direction'] = $direction;
            $fields['last_source'] = $direction;
        }

        if ($lastochkaVersion !== null) {
            $fields['lastochka_version'] = $lastochkaVersion;
        }

        if ($lastochkaEventAt !== null) {
            $fields['lastochka_event_at'] = $lastochkaEventAt;
        }

        $assignments = implode(', ', array_map(static fn (string $column): string => "{$column} = :{$column}", array_keys($fields)));
        $fields['id'] = (int) $existing['id'];

        $this->db->execute("UPDATE entity_map SET {$assignments} WHERE id = :id", $fields);

        return (int) $existing['id'];
    }

    public function saveLastochkaVersion(int $id, int $version): void
    {
        $this->db->execute(
            'UPDATE entity_map SET lastochka_version = :version, updated_at = :updated_at WHERE id = :id',
            ['version' => $version, 'updated_at' => Clock::now(), 'id' => $id]
        );
    }

    public function saveLastochkaEventAt(int $id, string $eventAt): void
    {
        $this->db->execute(
            'UPDATE entity_map SET lastochka_event_at = :event_at, updated_at = :updated_at WHERE id = :id',
            ['event_at' => $eventAt, 'updated_at' => Clock::now(), 'id' => $id]
        );
    }

    public function saveHashes(
        int $id,
        ?string $b24Hash = null,
        ?string $lastochkaHash = null,
        ?string $direction = null
    ): void {
        $fields = ['updated_at' => Clock::now(), 'last_synced_at' => Clock::now()];

        if ($b24Hash !== null) {
            $fields['b24_hash'] = $b24Hash;
        }

        if ($lastochkaHash !== null) {
            $fields['lastochka_hash'] = $lastochkaHash;
        }

        if ($direction !== null) {
            $fields['last_direction'] = $direction;
        }

        $assignments = implode(', ', array_map(static fn (string $column): string => "{$column} = :{$column}", array_keys($fields)));
        $fields['id'] = $id;

        $this->db->execute("UPDATE entity_map SET {$assignments} WHERE id = :id", $fields);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(int $limit = 100): array
    {
        return $this->db->fetchAll('SELECT * FROM entity_map ORDER BY id DESC LIMIT ' . max(1, $limit));
    }

    /**
     * @return array<string, int>
     */
    public function stats(): array
    {
        $rows = $this->db->fetchAll('SELECT entity_type, COUNT(*) AS cnt FROM entity_map GROUP BY entity_type');
        $stats = [];

        foreach ($rows as $row) {
            $stats[(string) $row['entity_type']] = (int) $row['cnt'];
        }

        return $stats;
    }
}
