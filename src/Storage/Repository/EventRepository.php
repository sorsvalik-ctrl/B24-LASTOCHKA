<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;
use Firmova\LastochkaB24\Support\PiiMasker;

final class EventRepository
{
    private readonly JobRepository $jobs;

    public function __construct(
        private readonly Database $db,
        ?JobRepository $jobs = null,
        private readonly string $payloadMode = 'full'
    ) {
        $this->jobs = $jobs ?? new JobRepository($db);
    }

    /**
     * Сохраняет событие. Возвращает ID, если оно новое; null — если дубликат.
     * Метод оставлен для обратной совместимости. Для вебхуков используйте
     * accept(), который атомарно создаёт событие и задачу.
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
            'payload' => $this->encodePayload($payload),
            'status' => 'new',
            'received_at' => Clock::now(),
        ]);

        if ($statement->rowCount() === 0) {
            return null;
        }

        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * Транзакционный inbox/outbox: событие и задача создаются атомарно.
     * Повторная доставка возвращает duplicate, а если задача потерялась —
     * восстанавливает её (recovered), не создавая вторую.
     *
     * @param array<string, mixed> $payload
     * @param array{type: string, payload: array<string, mixed>, max_attempts?: int, queue?: string}|null $job
     * @return array{event_id: int|null, status: 'accepted'|'recovered'|'duplicate'|'ignored', job_id: int|null}
     */
    public function accept(
        string $source,
        string $eventKey,
        string $eventType,
        ?string $entityType,
        ?string $entityId,
        array $payload,
        ?array $job = null
    ): array {
        return $this->db->transaction(function () use (
            $source,
            $eventKey,
            $eventType,
            $entityType,
            $entityId,
            $payload,
            $job
        ): array {
            $now = Clock::now();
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
                'payload' => $this->encodePayload($payload),
                'status' => 'new',
                'received_at' => $now,
            ]);

            if ($statement->rowCount() > 0) {
                $eventId = (int) $this->db->pdo()->lastInsertId();

                if ($job === null) {
                    $this->markSkipped($eventId, 'direction_off');

                    return ['event_id' => $eventId, 'status' => 'ignored', 'job_id' => null];
                }

                $jobId = $this->createJob($eventId, $eventKey, $job, $now);

                if ($jobId === null) {
                    // Уникальный индекс уже содержит задачу (например, после
                    // ручного удаления события). Не оставляем событие без
                    // задачи: связываем его с существующей.
                    $existingJob = $this->db->fetch(
                        'SELECT id, status FROM jobs WHERE dedupe_key = :dedupe_key LIMIT 1',
                        ['dedupe_key' => $this->dedupeKey($eventKey)]
                    );

                    if ($existingJob === null) {
                        throw new \RuntimeException('Не удалось создать задачу для события');
                    }

                    if ((string) $existingJob['status'] === 'done') {
                        $this->markProcessed($eventId);
                    } else {
                        $this->db->execute(
                            'UPDATE events SET status = :status, queued_at = :queued_at WHERE id = :id',
                            ['status' => 'queued', 'queued_at' => $now, 'id' => $eventId]
                        );
                    }

                    return ['event_id' => $eventId, 'status' => 'duplicate', 'job_id' => (int) $existingJob['id']];
                }

                $this->db->execute(
                    'UPDATE events SET status = :status, queued_at = :queued_at WHERE id = :id',
                    ['status' => 'queued', 'queued_at' => $now, 'id' => $eventId]
                );

                return ['event_id' => $eventId, 'status' => 'accepted', 'job_id' => $jobId];
            }

            $select = 'SELECT * FROM events WHERE event_key = :event_key';

            if ($this->db->driver() === 'mysql') {
                // В REPEATABLE READ обычный SELECT может не увидеть строку,
                // вставленную параллельной транзакцией. FOR UPDATE читает
                // актуальную зафиксированную версию.
                $select .= ' FOR UPDATE';
            }

            $existing = $this->db->fetch($select, ['event_key' => $eventKey]);

            if ($existing === null) {
                // Крайне редкий случай: строка исчезла между INSERT и SELECT.
                throw new \RuntimeException('Не удалось прочитать существующее событие по event_key');
            }

            $eventId = (int) $existing['id'];

            if ($job === null) {
                if (in_array((string) $existing['status'], ['new', 'queued'], true)) {
                    $this->markSkipped($eventId, 'direction_off');
                }

                return ['event_id' => $eventId, 'status' => 'duplicate', 'job_id' => null];
            }

            if (!in_array((string) $existing['status'], ['new', 'queued'], true)) {
                return ['event_id' => $eventId, 'status' => 'duplicate', 'job_id' => null];
            }

            $existingJob = $this->db->fetch(
                'SELECT id, status FROM jobs WHERE dedupe_key = :dedupe_key OR event_id = :event_id LIMIT 1',
                ['dedupe_key' => $this->dedupeKey($eventKey), 'event_id' => $eventId]
            );

            if ($existingJob !== null) {
                // Согласованность статусов: задача уже завершилась, а событие
                // осталось queued из-за сбоя после complete.
                if ((string) $existing['status'] === 'queued') {
                    if ((string) $existingJob['status'] === 'done') {
                        $this->markProcessed($eventId);
                    } elseif ((string) $existingJob['status'] === 'dead') {
                        $this->markFailed($eventId, 'job is dead');
                    }
                }

                return ['event_id' => $eventId, 'status' => 'duplicate', 'job_id' => (int) $existingJob['id']];
            }

            // Задача потерялась (например, сбой после старой неатомарной
            // записи). Восстанавливаем ровно одну задачу.
            $jobId = $this->createJob($eventId, $eventKey, $job, $now);

            if ($jobId === null) {
                return ['event_id' => $eventId, 'status' => 'duplicate', 'job_id' => null];
            }

            $this->db->execute(
                'UPDATE events SET status = :status, queued_at = COALESCE(queued_at, :queued_at) WHERE id = :id',
                ['status' => 'queued', 'queued_at' => $now, 'id' => $eventId]
            );

            return ['event_id' => $eventId, 'status' => 'recovered', 'job_id' => $jobId];
        });
    }

    /**
     * @param array{type: string, payload: array<string, mixed>, max_attempts?: int, queue?: string} $job
     */
    private function createJob(int $eventId, string $eventKey, array $job, string $now): ?int
    {
        $payload = $job['payload'];
        $payload['event_id'] = $eventId;

        return $this->jobs->pushUnique(
            $job['type'],
            $payload,
            $this->dedupeKey($eventKey),
            $now,
            $job['max_attempts'] ?? 8,
            $job['queue'] ?? 'default',
            $eventId
        );
    }

    private function dedupeKey(string $eventKey): string
    {
        return 'event:' . $eventKey;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encodePayload(array $payload): string
    {
        // Секреты не должны попадать в БД даже в «полном» режиме.
        $payload = $this->stripSecrets($payload);

        if ($this->payloadMode === 'masked') {
            $payload = PiiMasker::mask($payload);
        } elseif ($this->payloadMode === 'hash') {
            $payload = ['_sha256' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '')];
        }

        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function stripSecrets(array $data): array
    {
        $secretKeys = [
            'application_token', 'access_token', 'refresh_token', 'password', 'passwd',
            'secret', 'authorization', 'api_key', 'apikey', 'private_key', 'client_secret',
        ];

        foreach ($data as $key => $value) {
            if (in_array(strtolower((string) $key), $secretKeys, true)) {
                unset($data[$key]);
                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->stripSecrets($value);
            }
        }

        return $data;
    }

    public function markQueued(int $id): void
    {
        $this->db->execute(
            'UPDATE events SET status = :status, queued_at = COALESCE(queued_at, :queued_at) WHERE id = :id',
            ['status' => 'queued', 'queued_at' => Clock::now(), 'id' => $id]
        );
    }

    public function markProcessed(int $id): void
    {
        $this->db->execute(
            'UPDATE events SET status = :status, processed_at = :processed_at, error = NULL WHERE id = :id',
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
     * @return array<string, mixed>|null
     */
    public function findByKey(string $eventKey): ?array
    {
        return $this->db->fetch('SELECT * FROM events WHERE event_key = :event_key', ['event_key' => $eventKey]);
    }

    /**
     * События, для которых задача так и не была создана.
     *
     * @return list<array<string, mixed>>
     */
    public function findWithoutJobs(int $limit = 100): array
    {
        $dedupe = $this->dedupeConcatSql();

        return $this->db->fetchAll(
            'SELECT e.* FROM events e
             WHERE e.status IN (:new, :queued)
               AND NOT EXISTS (
                   SELECT 1 FROM jobs j
                   WHERE j.event_id = e.id OR j.dedupe_key = ' . $dedupe . '
               )
             ORDER BY e.id ASC LIMIT ' . max(1, $limit),
            ['new' => 'new', 'queued' => 'queued']
        );
    }

    public function countWithoutJobs(): int
    {
        $dedupe = $this->dedupeConcatSql();

        $row = $this->db->fetch(
            'SELECT COUNT(*) AS cnt FROM events e
             WHERE e.status IN (:new, :queued)
               AND NOT EXISTS (
                   SELECT 1 FROM jobs j
                   WHERE j.event_id = e.id OR j.dedupe_key = ' . $dedupe . '
               )',
            ['new' => 'new', 'queued' => 'queued']
        );

        return (int) ($row['cnt'] ?? 0);
    }

    /**
     * Восстанавливает согласованность статусов событий и задач после сбоя
     * между complete()/fail() и markProcessed()/markFailed().
     *
     * Событие остаётся queued, хотя задача уже done/dead. Возвращает число
     * исправленных событий; необработанные события не удаляются.
     *
     * @return array{processed: int, failed: int}
     */
    public function reconcileJobStatuses(int $limit = 100): array
    {
        $limit = max(1, $limit);
        $dedupe = $this->dedupeConcatSql();

        // Агрегируем все задачи события. JOIN по event_id OR dedupe_key может
        // дать несколько строк на событие, поэтому статус определяется не
        // порядком JOIN, а явными правилами ниже.
        $rows = $this->db->fetchAll(
            'SELECT e.id, e.event_key,
                    COUNT(j.id) AS job_count,
                    SUM(CASE WHEN j.status = \'done\' THEN 1 ELSE 0 END) AS done_count,
                    SUM(CASE WHEN j.status = \'dead\' THEN 1 ELSE 0 END) AS dead_count,
                    SUM(CASE WHEN j.status NOT IN (\'done\', \'dead\') THEN 1 ELSE 0 END) AS active_count
             FROM events e
             JOIN jobs j ON j.event_id = e.id OR j.dedupe_key = ' . $dedupe . '
             WHERE e.status IN (:new_status, :queued_status)
             GROUP BY e.id, e.event_key
             ORDER BY e.id ASC LIMIT ' . $limit,
            [
                'new_status' => 'new',
                'queued_status' => 'queued',
            ]
        );

        $processed = 0;
        $failed = 0;

        foreach ($rows as $row) {
            $eventId = (int) $row['id'];
            $eventKey = (string) $row['event_key'];
            $dedupeKey = 'event:' . $eventKey;
            $doneCount = (int) $row['done_count'];
            $deadCount = (int) $row['dead_count'];
            $activeCount = (int) $row['active_count'];

            // Пока есть pending/running задача, событие не терминально.
            if ($activeCount > 0) {
                continue;
            }

            if ($deadCount > 0) {
                $statement = $this->db->execute(
                    'UPDATE events
                     SET status = :status, processed_at = :processed_at, error = :error
                     WHERE id = :id AND status IN (:new_status, :queued_status)
                       AND NOT EXISTS (
                           SELECT 1 FROM jobs j
                           WHERE (j.event_id = :active_event_id OR j.dedupe_key = :active_dedupe_key)
                             AND j.status NOT IN (:done_status_active, :dead_status_active)
                       )
                       AND EXISTS (
                           SELECT 1 FROM jobs j
                           WHERE (j.event_id = :dead_event_id OR j.dedupe_key = :dead_dedupe_key)
                             AND j.status = :dead_status_exists
                       )',
                    [
                        'status' => 'failed',
                        'processed_at' => Clock::now(),
                        'error' => 'job is dead',
                        'id' => $eventId,
                        'new_status' => 'new',
                        'queued_status' => 'queued',
                        'active_event_id' => $eventId,
                        'active_dedupe_key' => $dedupeKey,
                        'done_status_active' => 'done',
                        'dead_status_active' => 'dead',
                        'dead_event_id' => $eventId,
                        'dead_dedupe_key' => $dedupeKey,
                        'dead_status_exists' => 'dead',
                    ]
                );

                if ($statement->rowCount() > 0) {
                    $failed++;
                }

                continue;
            }

            if ($doneCount > 0) {
                $statement = $this->db->execute(
                    'UPDATE events
                     SET status = :status, processed_at = :processed_at, error = NULL
                     WHERE id = :id AND status IN (:new_status, :queued_status)
                       AND NOT EXISTS (
                           SELECT 1 FROM jobs j
                           WHERE (j.event_id = :active_event_id OR j.dedupe_key = :active_dedupe_key)
                             AND j.status NOT IN (:done_status_active, :dead_status_active)
                       )
                       AND NOT EXISTS (
                           SELECT 1 FROM jobs j
                           WHERE (j.event_id = :dead_event_id OR j.dedupe_key = :dead_dedupe_key)
                             AND j.status = :dead_status_exists
                       )
                       AND EXISTS (
                           SELECT 1 FROM jobs j
                           WHERE (j.event_id = :done_event_id OR j.dedupe_key = :done_dedupe_key)
                             AND j.status = :done_status_exists
                       )',
                    [
                        'status' => 'processed',
                        'processed_at' => Clock::now(),
                        'id' => $eventId,
                        'new_status' => 'new',
                        'queued_status' => 'queued',
                        'active_event_id' => $eventId,
                        'active_dedupe_key' => $dedupeKey,
                        'done_status_active' => 'done',
                        'dead_status_active' => 'dead',
                        'dead_event_id' => $eventId,
                        'dead_dedupe_key' => $dedupeKey,
                        'dead_status_exists' => 'dead',
                        'done_event_id' => $eventId,
                        'done_dedupe_key' => $dedupeKey,
                        'done_status_exists' => 'done',
                    ]
                );

                if ($statement->rowCount() > 0) {
                    $processed++;
                }
            }
        }

        return ['processed' => $processed, 'failed' => $failed];
    }

    private function dedupeConcatSql(): string
    {
        return $this->db->driver() === 'mysql'
            ? "CONCAT('event:', e.event_key)"
            : "'event:' || e.event_key";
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

    /**
     * Удаляет только завершённые события. Необработанные (new/queued)
     * не удаляются никогда, даже если они старые.
     */
    public function purgeProcessed(int $olderThanDays = 30): int
    {
        $threshold = Clock::plusSeconds(-1 * max(1, $olderThanDays) * 86400);

        $statement = $this->db->execute(
            'DELETE FROM events
             WHERE status IN (:processed, :skipped, :failed)
               AND COALESCE(processed_at, received_at) < :threshold',
            [
                'processed' => 'processed',
                'skipped' => 'skipped',
                'failed' => 'failed',
                'threshold' => $threshold,
            ]
        );

        return $statement->rowCount();
    }
}
