<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;

final class JobRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function push(
        string $type,
        array $payload,
        ?string $availableAt = null,
        int $maxAttempts = 8,
        string $queue = 'default'
    ): int {
        $now = Clock::now();

        return $this->db->insert('jobs', [
            'queue' => $queue,
            'job_type' => $type,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => $maxAttempts,
            'available_at' => $availableAt ?? $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Атомарно забирает одну задачу в работу.
     *
     * @return array<string, mixed>|null
     */
    public function reserve(string $queue = 'default', ?string $workerId = null, int $leaseSeconds = 600): ?array
    {
        $now = Clock::now();
        $lockedUntil = Clock::plusSeconds(max(1, $leaseSeconds));
        $workerId ??= $this->defaultWorkerId();

        return $this->db->transaction(function () use ($queue, $workerId, $now, $lockedUntil): ?array {
            $row = $this->db->fetch(
                'SELECT * FROM jobs
                 WHERE queue = :queue AND status = :status AND available_at <= :now
                 ORDER BY id ASC LIMIT 1',
                ['queue' => $queue, 'status' => 'pending', 'now' => $now]
            );

            if ($row === null) {
                return null;
            }

            $statement = $this->db->execute(
                'UPDATE jobs
                 SET status = :new_status,
                     reserved_at = :reserved_at,
                     locked_by = :locked_by,
                     locked_at = :locked_at,
                     locked_until = :locked_until,
                     heartbeat_at = :heartbeat_at,
                     attempts = attempts + 1,
                     updated_at = :updated_at
                 WHERE id = :id AND status = :old_status',
                [
                    'new_status' => 'running',
                    'reserved_at' => $now,
                    'locked_by' => $workerId,
                    'locked_at' => $now,
                    'locked_until' => $lockedUntil,
                    'heartbeat_at' => $now,
                    'updated_at' => $now,
                    'id' => $row['id'],
                    'old_status' => 'pending',
                ]
            );

            if ($statement->rowCount() === 0) {
                return null;
            }

            $row['attempts'] = (int) $row['attempts'] + 1;
            $row['status'] = 'running';
            $row['locked_by'] = $workerId;
            $row['locked_at'] = $now;
            $row['locked_until'] = $lockedUntil;
            $row['heartbeat_at'] = $now;
            $row['payload_decoded'] = json_decode((string) $row['payload'], true) ?: [];

            return $row;
        });
    }

    public function heartbeat(int $id, string $workerId, int $leaseSeconds = 600): bool
    {
        $now = Clock::now();

        $statement = $this->db->execute(
            'UPDATE jobs
             SET heartbeat_at = :heartbeat_at, locked_until = :locked_until, updated_at = :updated_at
             WHERE id = :id AND status = :status AND locked_by = :locked_by',
            [
                'heartbeat_at' => $now,
                'locked_until' => Clock::plusSeconds(max(1, $leaseSeconds)),
                'updated_at' => $now,
                'id' => $id,
                'status' => 'running',
                'locked_by' => $workerId,
            ]
        );

        return $statement->rowCount() > 0;
    }

    /**
     * Возвращает в работу задачи, у которых истёк lease.
     *
     * @return array{requeued: int, dead: int}
     */
    public function reclaimExpired(int $limit = 100): array
    {
        $now = Clock::now();
        $limit = max(1, $limit);

        return $this->db->transaction(function () use ($now, $limit): array {
            $expired = $this->db->fetchAll(
                'SELECT * FROM jobs
                 WHERE status = :status
                   AND (locked_until IS NULL OR locked_until < :now)
                 ORDER BY id ASC LIMIT ' . $limit,
                ['status' => 'running', 'now' => $now]
            );

            $requeued = 0;
            $dead = 0;

            foreach ($expired as $job) {
                $attempts = (int) $job['attempts'];
                $maxAttempts = (int) $job['max_attempts'];

                if ($attempts >= $maxAttempts) {
                    $this->db->execute(
                        'UPDATE jobs
                         SET status = :status, finished_at = :finished_at, updated_at = :updated_at,
                             locked_until = NULL, heartbeat_at = NULL, last_error = :error
                         WHERE id = :id',
                        [
                            'status' => 'dead',
                            'finished_at' => $now,
                            'updated_at' => $now,
                            'error' => 'lease expired',
                            'id' => $job['id'],
                        ]
                    );
                    $dead++;
                    continue;
                }

                $this->db->execute(
                    'UPDATE jobs
                     SET status = :status, available_at = :available_at, updated_at = :updated_at,
                         locked_by = NULL, locked_at = NULL, locked_until = NULL, heartbeat_at = NULL,
                         last_error = :error
                     WHERE id = :id',
                    [
                        'status' => 'pending',
                        'available_at' => $now,
                        'updated_at' => $now,
                        'error' => 'lease expired, requeued',
                        'id' => $job['id'],
                    ]
                );
                $requeued++;
            }

            return ['requeued' => $requeued, 'dead' => $dead];
        });
    }

    public function complete(int $id, ?string $workerId = null): bool
    {
        $sql = 'UPDATE jobs SET status = :status, finished_at = :finished_at, updated_at = :updated_at,
                 locked_until = NULL, heartbeat_at = NULL, last_error = NULL
             WHERE id = :id';
        $params = ['status' => 'done', 'finished_at' => Clock::now(), 'updated_at' => Clock::now(), 'id' => $id];

        if ($workerId !== null) {
            $sql .= ' AND status = :running AND locked_by = :locked_by';
            $params['running'] = 'running';
            $params['locked_by'] = $workerId;
        }

        return $this->db->execute($sql, $params)->rowCount() > 0;
    }

    public function fail(int $id, string $error, ?int $delaySeconds = null, ?string $workerId = null): string
    {
        $row = $this->db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);

        if ($row === null) {
            return 'failed';
        }

        if ($workerId !== null && (string) ($row['locked_by'] ?? '') !== $workerId) {
            return 'stale';
        }

        $attempts = (int) $row['attempts'];
        $maxAttempts = (int) $row['max_attempts'];
        $error = mb_substr($error, 0, 4000);

        if ($attempts >= $maxAttempts) {
            $this->db->execute(
                'UPDATE jobs SET status = :status, finished_at = :finished_at, updated_at = :updated_at,
                     locked_until = NULL, heartbeat_at = NULL, last_error = :error WHERE id = :id',
                [
                    'status' => 'dead',
                    'finished_at' => Clock::now(),
                    'updated_at' => Clock::now(),
                    'error' => $error,
                    'id' => $id,
                ]
            );

            return 'dead';
        }

        $delay = $delaySeconds ?? $this->backoffSeconds($attempts);

        $this->db->execute(
            'UPDATE jobs
             SET status = :status, available_at = :available_at, updated_at = :updated_at,
                 locked_by = NULL, locked_at = NULL, locked_until = NULL, heartbeat_at = NULL,
                 last_error = :error
             WHERE id = :id',
            [
                'status' => 'pending',
                'available_at' => Clock::plusSeconds($delay),
                'updated_at' => Clock::now(),
                'error' => $error,
                'id' => $id,
            ]
        );

        return 'pending';
    }

    public function retry(int $id): void
    {
        $this->db->execute(
            'UPDATE jobs
             SET status = :status, attempts = 0, available_at = :now, updated_at = :now, finished_at = NULL,
                 locked_by = NULL, locked_at = NULL, locked_until = NULL, heartbeat_at = NULL
             WHERE id = :id',
            ['status' => 'pending', 'now' => Clock::now(), 'id' => $id]
        );
    }

    public function retryAllFailed(string $status = 'dead'): int
    {
        $statement = $this->db->execute(
            'UPDATE jobs
             SET status = :new_status, attempts = 0, available_at = :now, updated_at = :now, finished_at = NULL,
                 locked_by = NULL, locked_at = NULL, locked_until = NULL, heartbeat_at = NULL
             WHERE status = :status',
            ['new_status' => 'pending', 'now' => Clock::now(), 'status' => $status]
        );

        return $statement->rowCount();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(?string $status = null, int $limit = 50): array
    {
        if ($status !== null) {
            return $this->db->fetchAll(
                'SELECT * FROM jobs WHERE status = :status ORDER BY id DESC LIMIT ' . max(1, $limit),
                ['status' => $status]
            );
        }

        return $this->db->fetchAll('SELECT * FROM jobs ORDER BY id DESC LIMIT ' . max(1, $limit));
    }

    /**
     * @return array<string, int>
     */
    public function stats(): array
    {
        $rows = $this->db->fetchAll('SELECT status, COUNT(*) AS cnt FROM jobs GROUP BY status');
        $stats = ['pending' => 0, 'running' => 0, 'done' => 0, 'dead' => 0];

        foreach ($rows as $row) {
            $stats[(string) $row['status']] = (int) $row['cnt'];
        }

        return $stats;
    }

    public function purgeCompleted(int $olderThanDays = 14): int
    {
        $threshold = Clock::plusSeconds(-1 * $olderThanDays * 86400);
        $statement = $this->db->execute(
            'DELETE FROM jobs WHERE status IN (:done, :dead) AND updated_at < :threshold',
            ['done' => 'done', 'dead' => 'dead', 'threshold' => $threshold]
        );

        return $statement->rowCount();
    }

    private function defaultWorkerId(): string
    {
        return (gethostname() ?: 'host') . ':' . getmypid() . ':' . bin2hex(random_bytes(4));
    }

    private function backoffSeconds(int $attempts): int
    {
        $base = min(3600, 30 * (2 ** max(0, $attempts - 1)));
        $jitter = random_int(0, 15);

        return $base + $jitter;
    }
}
