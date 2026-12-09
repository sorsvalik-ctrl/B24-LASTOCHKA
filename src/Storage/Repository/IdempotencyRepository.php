<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;

final class IdempotencyRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $key): ?array
    {
        $row = $this->db->fetch('SELECT response FROM idempotency WHERE key = :key', ['key' => $key]);

        if ($row === null) {
            return null;
        }

        $decoded = json_decode((string) $row['response'], true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $response
     */
    public function put(string $key, array $response): void
    {
        $sql = $this->db->insertIgnorePrefix() . ' INTO idempotency (key, response, created_at)
            VALUES (:key, :response, :created_at)';

        if ($this->db->driver() !== 'mysql') {
            $sql .= ' ON CONFLICT(key) DO NOTHING';
        }

        $this->db->execute($sql, [
            'key' => $key,
            'response' => json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => Clock::now(),
        ]);
    }

    public function cleanup(int $olderThanDays = 30): int
    {
        $threshold = Clock::plusSeconds(-1 * $olderThanDays * 86400);
        $statement = $this->db->execute(
            'DELETE FROM idempotency WHERE created_at < :threshold',
            ['threshold' => $threshold]
        );

        return $statement->rowCount();
    }
}
