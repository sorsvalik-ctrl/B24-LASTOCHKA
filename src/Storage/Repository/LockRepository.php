<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;

/**
 * Кооперативная блокировка синхронизации одной сущности.
 * Нужна, чтобы два процесса не применяли изменения к одной записи
 * одновременно. Блокировка имеет TTL и не является вечной.
 */
final class LockRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Копия репозитория с отдельным PDO-соединением (для дочернего процесса
     * независимого продления блокировки после pcntl_fork).
     */
    public function withFreshConnection(): self
    {
        return new self($this->db->reconnect());
    }

    /**
     * Единое имя блокировки для одной и той же связанной сущности независимо
     * от того, с какой стороны пришла синхронизация. B24 ID — канонический
     * ключ, потому что он стабилен и присутствует в карте ID.
     */
    public static function entityName(string $entityType, ?string $b24Id, ?string $lastochkaId): string
    {
        if ($b24Id !== null && $b24Id !== '') {
            return 'entity:' . $entityType . ':b24:' . $b24Id;
        }

        if ($lastochkaId !== null && $lastochkaId !== '') {
            return 'entity:' . $entityType . ':lastochka:' . $lastochkaId;
        }

        return 'entity:' . $entityType;
    }

    public function acquire(string $name, string $owner, int $ttlSeconds = 120): bool
    {
        $now = Clock::now();
        $expiresAt = Clock::plusSeconds(max(5, $ttlSeconds));

        return $this->db->transaction(function () use ($name, $owner, $now, $expiresAt): bool {
            $row = $this->db->fetch('SELECT * FROM sync_locks WHERE name = :name', ['name' => $name]);

            if ($row === null) {
                try {
                    $this->db->insert('sync_locks', [
                        'name' => $name,
                        'owner' => $owner,
                        'expires_at' => $expiresAt,
                        'acquired_at' => $now,
                        'updated_at' => $now,
                    ]);

                    return true;
                } catch (\PDOException $e) {
                    // Гонка на вставке: блокировку уже взял другой процесс.
                    if (str_contains(strtolower($e->getMessage()), 'unique')
                        || str_contains(strtolower($e->getMessage()), 'duplicate')
                    ) {
                        return false;
                    }

                    throw $e;
                }
            }

            if ((string) $row['expires_at'] >= $now) {
                return false;
            }

            $statement = $this->db->execute(
                'UPDATE sync_locks
                 SET owner = :owner, expires_at = :expires_at, acquired_at = :acquired_at, updated_at = :updated_at
                 WHERE name = :name AND expires_at < :now',
                [
                    'owner' => $owner,
                    'expires_at' => $expiresAt,
                    'acquired_at' => $now,
                    'updated_at' => $now,
                    'name' => $name,
                    'now' => $now,
                ]
            );

            return $statement->rowCount() > 0;
        });
    }

    /**
     * Продлевает TTL блокировки, только если владелец не изменился.
     * Просроченную блокировку не «воскрешаем»: её мог уже перехватить
     * другой процесс.
     */
    public function renew(string $name, string $owner, int $ttlSeconds = 120): bool
    {
        $now = Clock::now();
        $expiresAt = Clock::plusSeconds(max(5, $ttlSeconds));

        return $this->db->execute(
            'UPDATE sync_locks
             SET expires_at = :expires_at, updated_at = :updated_at
             WHERE name = :name AND owner = :owner AND expires_at >= :now',
            [
                'expires_at' => $expiresAt,
                'updated_at' => $now,
                'name' => $name,
                'owner' => $owner,
                'now' => $now,
            ]
        )->rowCount() > 0;
    }

    public function release(string $name, string $owner): void
    {
        // Освобождать можно только свою блокировку. Старый владелец не должен
        // удалить блокировку, которую уже перехватил новый процесс.
        $this->db->execute(
            'DELETE FROM sync_locks WHERE name = :name AND owner = :owner',
            ['name' => $name, 'owner' => $owner]
        );
    }

    public function isLocked(string $name): bool
    {
        $row = $this->db->fetch('SELECT expires_at FROM sync_locks WHERE name = :name', ['name' => $name]);

        return $row !== null && (string) $row['expires_at'] >= Clock::now();
    }

    public function purgeExpired(): int
    {
        return $this->db->execute(
            'DELETE FROM sync_locks WHERE expires_at < :now',
            ['now' => Clock::now()]
        )->rowCount();
    }
}
