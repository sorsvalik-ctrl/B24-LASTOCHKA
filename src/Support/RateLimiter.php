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
 *
 * Ожидание ограничено абсолютным deadline общего retry budget. Если слот
 * не помещается в остаток бюджета, выбрасывается RateLimitTimeoutException
 * до отправки HTTP-запроса.
 */
final class RateLimiter
{
    /** @var callable(float): void */
    private $sleeper;

    /** @var callable(): float */
    private $clock;

    public function __construct(
        private readonly Database $db,
        ?callable $sleeper = null,
        ?callable $clock = null
    ) {
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int) round($seconds * 1_000_000));
            }
        };
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * @param float|null $deadline Абсолютный deadline (unix time с долями).
     *                            null — прежнее поведение без ограничения.
     */
    public function acquire(string $name, int $intervalMs, ?float $deadline = null): void
    {
        $waitMs = $this->reserve($name, $intervalMs);

        if ($waitMs <= 0) {
            return;
        }

        if ($deadline !== null) {
            $remainingMs = (int) floor(($deadline - $this->now()) * 1000);

            if ($remainingMs <= 0 || $waitMs > $remainingMs) {
                throw new RateLimitTimeoutException(
                    "Ожидание rate limiter ({$waitMs} мс) не помещается в оставшийся бюджет"
                );
            }
        }

        $this->sleep($waitMs / 1000);

        if ($deadline !== null && $this->now() >= $deadline) {
            throw new RateLimitTimeoutException('Deadline истёк во время ожидания rate limiter');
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

        $now = (int) floor($this->now() * 1000);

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

    private function sleep(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        ($this->sleeper)($seconds);
    }

    private function now(): float
    {
        return ($this->clock)();
    }
}
