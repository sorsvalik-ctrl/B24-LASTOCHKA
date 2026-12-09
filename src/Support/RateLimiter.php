<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

use Firmova\LastochkaB24\Storage\Database;

/**
 * Межпроцессный rate limiter.
 *
 * Хранит «следующий разрешённый слот» в БД, поэтому несколько воркеров
 * делят один общий лимит. Для SQLite используется BEGIN IMMEDIATE, для
 * MySQL — SELECT ... FOR UPDATE.
 */
final class RateLimiter
{
    public function __construct(private readonly Database $db)
    {
    }

    public function acquire(string $name, int $intervalMs): void
    {
        $waitMs = $this->reserve($name, $intervalMs);

        if ($waitMs > 0) {
            usleep($waitMs * 1000);
        }
    }

    /**
     * Резервирует слот и возвращает, сколько миллисекунд нужно подождать.
     */
    public function reserve(string $name, int $intervalMs): int
    {
        $intervalMs = max(0, $intervalMs);

        if ($intervalMs === 0) {
            return 0;
        }

        $now = (int) floor(microtime(true) * 1000);

        if ($this->db->driver() === 'sqlite') {
            $pdo = $this->db->pdo();
            $pdo->exec('BEGIN IMMEDIATE');

            try {
                $slot = $this->nextSlot($name, $intervalMs, $now);
                $pdo->exec('COMMIT');
            } catch (\Throwable $e) {
                $pdo->exec('ROLLBACK');
                throw $e;
            }

            return max(0, $slot - $now);
        }

        $slot = $this->db->transaction(fn (): int => $this->nextSlot($name, $intervalMs, $now, true));

        return max(0, $slot - $now);
    }

    private function nextSlot(string $name, int $intervalMs, int $now, bool $forUpdate = false): int
    {
        $sql = 'SELECT next_at_ms FROM rate_limits WHERE name = :name';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->db->fetch($sql, ['name' => $name]);

        if ($row === null) {
            $this->db->insert('rate_limits', [
                'name' => $name,
                'next_at_ms' => $now + $intervalMs,
                'updated_at' => Clock::now(),
            ]);

            return $now;
        }

        $slot = max($now, (int) $row['next_at_ms']);

        $this->db->execute(
            'UPDATE rate_limits SET next_at_ms = :next_at_ms, updated_at = :updated_at WHERE name = :name',
            [
                'next_at_ms' => $slot + $intervalMs,
                'updated_at' => Clock::now(),
                'name' => $name,
            ]
        );

        return $slot;
    }
}
