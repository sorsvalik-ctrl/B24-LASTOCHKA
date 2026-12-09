<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;

final class EventRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Сохраняет событие. Возвращает ID, если оно новое; null — если дубликат.
     *
     * @param array<string, mixed> $payload
     */
    public function store(
        string $source,
        string $eventKey,
        string $eventType,
        ?string $entityType,
        ?string $entityId,
        array $payload
    ): ?int {
        $sql = $this->db->insertIgnorePrefix() . ' INTO events
            (source, event_key, event_type, entity_type, entity_id, payload, status, received_at)
            VALUES
            (:source, :event_key, :event_type, :entity_type, :entity_id, :payload, :status, :received_at)';

        if ($this->db->driver() !== 'mysql') {
            $sql .= ' ON CONFLICT(event_key) DO NOTHING';
        }

        $statement = $this->db->execute($sql, [
            'source' => $source,
            'event_key' => $eventKey,
            'event_type' => $eventType,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => 'new',
            'received_at' => Clock::now(),
        ]);

        if ($statement->rowCount() === 0) {
            return null;
        }

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function markProcessed(int $id): void
    {
        $this->db->execute(
            'UPDATE events SET status = :status, processed_at = :processed_at WHERE id = :id',
            ['status' => 'processed', 'processed_at' => Clock::now(), 'id' => $id]
        );
    }

    public function markSkipped(int $id, ?string $reason = null): void
    {
        $this->db->execute(
            'UPDATE events SET status = :status, processed_at = :processed_at, error = :error WHERE id = :id',
            ['status' => 'skipped', 'processed_at' => Clock::now(), 'error' => $reason, 'id' => $id]
        );
    }

    public function markFailed(int $id, string $error): void
    {
        $this->db->execute(
            'UPDATE events SET status = :status, processed_at = :processed_at, error = :error WHERE id = :id',
            ['status' => 'failed', 'processed_at' => Clock::now(), 'error' => mb_substr($error, 0, 2000), 'id' => $id]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM events WHERE id = :id', ['id' => $id]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 50): array
    {
        return $this->db->fetchAll('SELECT * FROM events ORDER BY id DESC LIMIT ' . max(1, $limit));
    }

    /**
     * @return array<string, int>
     */
    public function stats(): array
    {
        $rows = $this->db->fetchAll('SELECT status, COUNT(*) AS cnt FROM events GROUP BY status');
        $stats = ['new' => 0, 'queued' => 0, 'processed' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($rows as $row) {
            $stats[(string) $row['status']] = (int) $row['cnt'];
        }

        return $stats;
    }
}
