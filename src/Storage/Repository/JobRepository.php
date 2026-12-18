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
     * Копия репозитория с отдельным PDO-соединением (для дочернего процесса
     * после pcntl_fork).
     */
    public function withFreshConnection(): self
    {
        return new self($this->db->reconnect());
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function push(
        string $type,
        array $payload,
        ?string $availableAt = null,
        int $maxAttempts = 8,
        string $queue = 'default',
        ?string $dedupeKey = null,
        ?int $eventId = null
    ): int {
        $now = Clock::now();

        $row = [
            'queue' => $queue,
            'job_type' => $type,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => $maxAttempts,
            'available_at' => $availableAt ?? $now,
            'dedupe_key' => $dedupeKey,
            'event_id' => $eventId,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        return $this->db->insert('jobs', $row);
    }

    /**
     * Постановка задачи с защитой от дублей по dedupe_key.
     * Возвращает null, если такая задача уже существует.
     *
     * @param array<string, mixed> $payload
     */
    public function pushUnique(
        string $type,
        array $payload,
        string $dedupeKey,
        ?string $availableAt = null,
        int $maxAttempts = 8,
        string $queue = 'default',
        ?int $eventId = null
    ): ?int {
        $now = Clock::now();

        $sql = $this->db->insertIgnorePrefix() . ' INTO jobs
            (queue, job_type, payload, status, attempts, max_attempts, available_at,
             dedupe_key, event_id, created_at, updated_at)
            VALUES
            (:queue, :job_type, :payload, :status, 0, :max_attempts, :available_at,
             :dedupe_key, :event_id, :created_at, :updated_at)';

        if ($this->db->driver() !== 'mysql') {
            $sql .= ' ON CONFLICT(dedupe_key) DO NOTHING';
        }

        $statement = $this->db->execute($sql, [
            'queue' => $queue,
            'job_type' => $type,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => 'pending',
            'max_attempts' => $maxAttempts,
            'available_at' => $availableAt ?? $now,
            'dedupe_key' => $dedupeKey,
            'event_id' => $eventId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($statement->rowCount() === 0) {
            return null;
        }

        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * Атомарно забирает одну задачу в работу.
     *
     * @return array<string, mixed>|null
     */
    public function reserve(string $queue = 'default', ?string $workerId = null, int $leaseSeconds = 600): ?array
    {
        $workerId ??= $this->defaultWorkerId();

        // Несколько попыток нужны, если между SELECT и UPDATE задачу успел
        // забрать другой процесс: тогда просто берём следующую.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $now = Clock::now();
            $lockedUntil = Clock::plusSeconds(max(1, $leaseSeconds));
            $leaseToken = bin2hex(random_bytes(16));

            try {
                $job = $this->db->transaction(function () use ($queue, $workerId, $now, $lockedUntil, $leaseToken): ?array {
                $select = 'SELECT * FROM jobs
                     WHERE queue = :queue AND status = :status AND available_at <= :now
                     ORDER BY id ASC LIMIT 1';

                if ($this->db->driver() === 'mysql') {
                    // Блокируем строку и не ждём строки, которые уже
                    // захвачены другим воркером.
                    $select .= ' FOR UPDATE SKIP LOCKED';
                }

                $row = $this->db->fetch($select, ['queue' => $queue, 'status' => 'pending', 'now' => $now]);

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
                         lease_token = :lease_token,
                         attempts = attempts + 1,
                         updated_at = :updated_at
                     WHERE id = :id AND status = :old_status AND available_at <= :now',
                    [
                        'new_status' => 'running',
                        'reserved_at' => $now,
                        'locked_by' => $workerId,
                        'locked_at' => $now,
                        'locked_until' => $lockedUntil,
                        'heartbeat_at' => $now,
                        'lease_token' => $leaseToken,
                        'updated_at' => $now,
                        'id' => $row['id'],
                        'old_status' => 'pending',
                        'now' => $now,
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
                $row['lease_token'] = $leaseToken;
                $row['payload_decoded'] = json_decode((string) $row['payload'], true) ?: [];

                return $row;
                });
            } catch (\PDOException $e) {
                if ($attempt < 4 && $this->isLockError($e)) {
                    usleep(20_000);

                    continue;
                }

                throw $e;
            }

            if ($job !== null) {
                return $job;
            }

            // Проверяем, есть ли вообще готовая задача: если очередь пуста,
            // повторять SELECT бессмысленно.
            $hasPending = $this->db->fetch(
                'SELECT id FROM jobs
                 WHERE queue = :queue AND status = :status AND available_at <= :now
                 LIMIT 1',
                ['queue' => $queue, 'status' => 'pending', 'now' => Clock::now()]
            );

            if ($hasPending === null) {
                return null;
            }
        }

        return null;
    }

    /**
     * Продлевает lease. Возвращает false, если задача уже не принадлежит
     * этому воркеру/токену, lease истёк или locked_until отсутствует.
     *
     * Fencing token обязателен: NULL и пустая строка отклоняются
     * исключением. Проверка worker_id, токена, статуса и срока lease
     * выполняется в одном условном UPDATE.
     */
    public function heartbeat(
        int $id,
        string $workerId,
        int $leaseSeconds = 600,
        ?string $leaseToken = null
    ): bool {
        $workerId = $this->assertWorkerId($workerId);
        $leaseToken = $this->assertFencingToken($leaseToken);
        $now = Clock::now();

        return $this->db->execute(
            'UPDATE jobs
             SET heartbeat_at = :heartbeat_at, locked_until = :locked_until, updated_at = :updated_at
             WHERE id = :id AND status = :status AND locked_by = :locked_by
               AND lease_token = :lease_token
               AND locked_until IS NOT NULL AND locked_until >= :now',
            [
                'heartbeat_at' => $now,
                'locked_until' => Clock::plusSeconds(max(1, $leaseSeconds)),
                'updated_at' => $now,
                'id' => $id,
                'status' => 'running',
                'locked_by' => $workerId,
                'lease_token' => $leaseToken,
                'now' => $now,
            ]
        )->rowCount() > 0;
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

                // Повторно проверяем владельца/токен и срок прямо в UPDATE:
                // между SELECT и UPDATE lease мог быть продлён или задача
                // могла быть перехвачена другим воркером.
                $guard = 'id = :id AND status = :status AND (locked_until IS NULL OR locked_until < :now)';
                $guardParams = ['id' => $job['id'], 'status' => 'running', 'now' => $now];

                if (($job['lease_token'] ?? null) !== null && $job['lease_token'] !== '') {
                    $guard .= ' AND lease_token = :lease_token';
                    $guardParams['lease_token'] = $job['lease_token'];
                } else {
                    $guard .= ' AND lease_token IS NULL AND locked_by = :locked_by';
                    $guardParams['locked_by'] = $job['locked_by'];
                }

                if ($attempts >= $maxAttempts) {
                    $statement = $this->db->execute(
                        'UPDATE jobs
                         SET status = :new_status, finished_at = :finished_at, updated_at = :updated_at,
                             locked_by = NULL, locked_at = NULL, locked_until = NULL,
                             heartbeat_at = NULL, lease_token = NULL, last_error = :error
                         WHERE ' . $guard,
                        array_merge($guardParams, [
                            'new_status' => 'dead',
                            'finished_at' => $now,
                            'updated_at' => $now,
                            'error' => 'lease expired',
                        ])
                    );

                    if ($statement->rowCount() > 0) {
                        $dead++;
                    }

                    continue;
                }

                $statement = $this->db->execute(
                    'UPDATE jobs
                     SET status = :new_status, available_at = :available_at, updated_at = :updated_at,
                         locked_by = NULL, locked_at = NULL, locked_until = NULL,
                         heartbeat_at = NULL, lease_token = NULL, last_error = :error
                     WHERE ' . $guard,
                    array_merge($guardParams, [
                        'new_status' => 'pending',
                        'available_at' => $now,
                        'updated_at' => $now,
                        'error' => 'lease expired, requeued',
                    ])
                );

                if ($statement->rowCount() > 0) {
                    $requeued++;
                }
            }

            return ['requeued' => $requeued, 'dead' => $dead];
        });
    }

    /**
     * Завершает задачу. Fencing token и worker_id обязательны: без них
     * старый воркер мог бы записать результат после reclaim.
     */
    public function complete(int $id, ?string $workerId = null, ?string $leaseToken = null): bool
    {
        $workerId = $this->assertWorkerId($workerId);
        $leaseToken = $this->assertFencingToken($leaseToken);
        $now = Clock::now();

        return $this->db->execute(
            'UPDATE jobs SET status = :status, finished_at = :finished_at, updated_at = :updated_at,
                 locked_until = NULL, heartbeat_at = NULL, lease_token = NULL, last_error = NULL
             WHERE id = :id AND status = :running
               AND locked_by = :locked_by AND lease_token = :lease_token
               AND locked_until IS NOT NULL AND locked_until >= :now',
            [
                'status' => 'done',
                'finished_at' => $now,
                'updated_at' => $now,
                'id' => $id,
                'running' => 'running',
                'locked_by' => $workerId,
                'lease_token' => $leaseToken,
                'now' => $now,
            ]
        )->rowCount() > 0;
    }

    /**
     * @return 'pending'|'dead'|'stale'
     */
    public function fail(
        int $id,
        string $error,
        ?int $delaySeconds = null,
        ?string $workerId = null,
        ?string $leaseToken = null
    ): string {
        $workerId = $this->assertWorkerId($workerId);
        $leaseToken = $this->assertFencingToken($leaseToken);

        $row = $this->db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);

        if ($row === null) {
            return 'stale';
        }

        // Ранние проверки — только быстрый отказ. Окончательное решение
        // принимает условный UPDATE ниже: между SELECT и UPDATE lease мог
        // истечь или задача могла быть перехвачена.
        if ((string) ($row['locked_by'] ?? '') !== $workerId) {
            return 'stale';
        }

        if ((string) ($row['lease_token'] ?? '') !== $leaseToken) {
            return 'stale';
        }

        if ((string) $row['status'] !== 'running') {
            return 'stale';
        }

        $attempts = (int) $row['attempts'];
        $maxAttempts = (int) $row['max_attempts'];
        $error = mb_substr($error, 0, 4000);
        $now = Clock::now();

        // Условный UPDATE по attempts защищает от гонки: если задача уже
        // была перехвачена и её attempts изменился, мы не перезапишем её.
        // Проверка locked_until обязательна: между истечением lease и
        // reclaimExpired() задача ещё имеет status=running, но старый воркер
        // уже не вправе менять её состояние.
        $guard = 'id = :id AND status = :status AND attempts = :attempts
                  AND locked_by = :locked_by AND lease_token = :lease_token
                  AND locked_until IS NOT NULL AND locked_until >= :now';
        $guardParams = [
            'id' => $id,
            'status' => 'running',
            'attempts' => $attempts,
            'locked_by' => $workerId,
            'lease_token' => $leaseToken,
            'now' => $now,
        ];

        if ($attempts >= $maxAttempts) {
            $statement = $this->db->execute(
                'UPDATE jobs SET status = :new_status, finished_at = :finished_at, updated_at = :updated_at,
                     locked_by = NULL, locked_at = NULL, locked_until = NULL,
                     heartbeat_at = NULL, lease_token = NULL, last_error = :error
                 WHERE ' . $guard,
                array_merge($guardParams, [
                    'new_status' => 'dead',
                    'finished_at' => $now,
                    'updated_at' => $now,
                    'error' => $error,
                ])
            );

            return $statement->rowCount() > 0 ? 'dead' : 'stale';
        }

        $delay = $delaySeconds ?? $this->backoffSeconds($attempts);

        $statement = $this->db->execute(
            'UPDATE jobs
             SET status = :new_status, available_at = :available_at, updated_at = :updated_at,
                 locked_by = NULL, locked_at = NULL, locked_until = NULL,
                 heartbeat_at = NULL, lease_token = NULL, last_error = :error
             WHERE ' . $guard,
            array_merge($guardParams, [
                'new_status' => 'pending',
                'available_at' => Clock::plusSeconds($delay),
                'updated_at' => $now,
                'error' => $error,
            ])
        );

        return $statement->rowCount() > 0 ? 'pending' : 'stale';
    }

    /**
     * Немедленно переводит задачу в dead (DLQ), не расходуя попытки.
     * Используется для неоднозначных CREATE, где автоматический повтор
     * может создать дубль.
     */
    public function kill(int $id, string $error, ?string $workerId = null, ?string $leaseToken = null): bool
    {
        $workerId = $this->assertWorkerId($workerId);
        $leaseToken = $this->assertFencingToken($leaseToken);
        $now = Clock::now();

        // locked_until проверяется прямо в UPDATE: после истечения lease
        // старый воркер не должен перевести задачу в DLQ, даже если
        // reclaimExpired() ещё не успел вернуть её в pending.
        return $this->db->execute(
            'UPDATE jobs SET status = :status, finished_at = :finished_at, updated_at = :updated_at,
                 locked_by = NULL, locked_at = NULL, locked_until = NULL,
                 heartbeat_at = NULL, lease_token = NULL, last_error = :error
             WHERE id = :id AND status = :running
               AND locked_by = :locked_by AND lease_token = :lease_token
               AND locked_until IS NOT NULL AND locked_until >= :now',
            [
                'status' => 'dead',
                'finished_at' => $now,
                'updated_at' => $now,
                'error' => mb_substr($error, 0, 4000),
                'id' => $id,
                'running' => 'running',
                'locked_by' => $workerId,
                'lease_token' => $leaseToken,
                'now' => $now,
            ]
        )->rowCount() > 0;
    }

    /**
     * Ручной повтор задачи. Для неоднозначного CREATE требуется --force:
     * автоматический повтор мог бы создать дубль.
     */
    public function retry(int $id, bool $force = false): void
    {
        $row = $this->db->fetch('SELECT last_error FROM jobs WHERE id = :id', ['id' => $id]);

        if (!$force && $row !== null && $this->isAmbiguousCreateError((string) ($row['last_error'] ?? ''))) {
            throw new \RuntimeException(
                'Задача содержит неоднозначный CREATE. Проверьте внешнюю систему и повторите с --force.'
            );
        }

        $this->db->execute(
            'UPDATE jobs
             SET status = :status, attempts = 0, available_at = :now, updated_at = :now, finished_at = NULL,
                 locked_by = NULL, locked_at = NULL, locked_until = NULL, heartbeat_at = NULL, lease_token = NULL
             WHERE id = :id',
            ['status' => 'pending', 'now' => Clock::now(), 'id' => $id]
        );
    }

    public function retryAllFailed(string $status = 'dead', bool $force = false): int
    {
        $sql = 'UPDATE jobs
             SET status = :new_status, attempts = 0, available_at = :now, updated_at = :now, finished_at = NULL,
                 locked_by = NULL, locked_at = NULL, locked_until = NULL, heartbeat_at = NULL, lease_token = NULL
             WHERE status = :status';
        $params = ['new_status' => 'pending', 'now' => Clock::now(), 'status' => $status];

        if (!$force) {
            $sql .= ' AND (last_error IS NULL OR last_error NOT LIKE :ambiguous)';
            $params['ambiguous'] = '%Неоднозначный результат создания%';
        }

        $statement = $this->db->execute($sql, $params);

        return $statement->rowCount();
    }

    private function isAmbiguousCreateError(string $error): bool
    {
        return str_contains($error, 'Неоднозначный результат создания');
    }

    /**
     * Ручной перевод задачи в DLQ из панели администратора. В отличие от
     * kill(), не требует lease активного воркера, но сбрасывает lease,
     * чтобы «старый» воркер не записал результат после этого.
     */
    public function executeManualKill(int $id, string $reason): bool
    {
        $now = Clock::now();

        return $this->db->execute(
            'UPDATE jobs SET status = :status, finished_at = :finished_at, updated_at = :updated_at,
                 locked_by = NULL, locked_at = NULL, locked_until = NULL,
                 heartbeat_at = NULL, lease_token = NULL, last_error = :error
             WHERE id = :id AND status <> :done',
            [
                'status' => 'dead',
                'finished_at' => $now,
                'updated_at' => $now,
                'error' => mb_substr($reason, 0, 4000),
                'id' => $id,
                'done' => 'done',
            ]
        )->rowCount() > 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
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

    /**
     * @return array<string, mixed>
     */
    public function statsDetailed(): array
    {
        $stats = $this->stats();
        $now = Clock::now();

        $oldestPending = $this->db->fetch(
            'SELECT available_at FROM jobs WHERE status = :status ORDER BY available_at ASC LIMIT 1',
            ['status' => 'pending']
        );

        $stuck = $this->db->fetch(
            'SELECT COUNT(*) AS cnt FROM jobs
             WHERE status = :status AND (locked_until IS NULL OR locked_until < :now)',
            ['status' => 'running', 'now' => $now]
        );

        $retries = $this->db->fetch(
            'SELECT COUNT(*) AS cnt FROM jobs WHERE status = :status AND attempts > 1',
            ['status' => 'pending']
        );

        $oldestAge = null;

        if ($oldestPending !== null && isset($oldestPending['available_at'])) {
            $ts = strtotime((string) $oldestPending['available_at']);

            if ($ts !== false) {
                $oldestAge = max(0, time() - $ts);
            }
        }

        return $stats + [
            'oldest_pending_age_seconds' => $oldestAge,
            'stuck_running' => (int) ($stuck['cnt'] ?? 0),
            'pending_with_retries' => (int) ($retries['cnt'] ?? 0),
        ];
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

    private function assertWorkerId(?string $workerId): string
    {
        if ($workerId === null || trim($workerId) === '') {
            throw new InvalidLeaseTokenException('Для изменения задачи требуется непустой worker_id');
        }

        return $workerId;
    }

    /**
     * Fencing token обязателен для heartbeat/complete/fail/kill. NULL,
     * пустая строка и строка из пробелов не являются допустимым токеном.
     * Возвращается исходное значение (без trim), чтобы сравнение с БД было
     * точным.
     */
    private function assertFencingToken(?string $leaseToken): string
    {
        if ($leaseToken === null || trim($leaseToken) === '') {
            throw new InvalidLeaseTokenException(
                'Для изменения задачи требуется действительный lease_token'
            );
        }

        return $leaseToken;
    }

    private function isLockError(\PDOException $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'database is locked')
            || str_contains($message, 'database table is locked')
            || str_contains($message, 'deadlock')
            || str_contains($message, 'lock wait timeout');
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
