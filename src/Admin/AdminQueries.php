<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Admin;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;

/**
 * Только чтение для панели. Отдельно от боевых репозиториев, чтобы
 * изменение логики синхронизации никогда не «зацепило» интерфейс и
 * наоборот. Все выборки — с ограничением по LIMIT и параметрами.
 */
final class AdminQueries
{
    public const PAGE_SIZE = 50;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Очередь с фильтрами.
     *
     * @param array{status?: string, job_type?: string, q?: string, page?: int} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function jobs(array $filters): array
    {
        $where = [];
        $params = [];

        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, ['pending', 'running', 'done', 'dead'], true)) {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }

        $type = (string) ($filters['job_type'] ?? '');
        if ($type !== '') {
            $where[] = 'job_type = :job_type';
            $params['job_type'] = $type;
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            // Поиск по ID задачи, event_id или dedupe_key.
            if (ctype_digit($q)) {
                $where[] = '(id = :qid OR event_id = :qid)';
                $params['qid'] = (int) $q;
            } else {
                $where[] = 'dedupe_key LIKE :qlike';
                $params['qlike'] = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
            }
        }

        $sqlWhere = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $total = $this->count('jobs', $sqlWhere, $params);
        [$page, $pages, $offset] = $this->paging($total, (int) ($filters['page'] ?? 1));

        $rows = $this->db->fetchAll(
            'SELECT id, job_type, status, attempts, max_attempts, available_at, created_at, updated_at,
                    finished_at, locked_by, locked_until, heartbeat_at, last_error, event_id, dedupe_key
             FROM jobs' . $sqlWhere . ' ORDER BY id DESC LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset,
            $params
        );

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function jobTypes(): array
    {
        return $this->db->fetchAll('SELECT DISTINCT job_type FROM jobs ORDER BY job_type');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function job(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    }

    /**
     * События с фильтром по статусу.
     *
     * @param array{status?: string, page?: int} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function events(array $filters): array
    {
        $where = '';
        $params = [];

        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, ['new', 'queued', 'processed', 'skipped', 'failed'], true)) {
            $where = ' WHERE status = :status';
            $params['status'] = $status;
        }

        $total = $this->count('events', $where, $params);
        [$page, $pages, $offset] = $this->paging($total, (int) ($filters['page'] ?? 1));

        $rows = $this->db->fetchAll(
            'SELECT id, source, event_type, entity_type, entity_id, status, received_at, processed_at, queued_at, error
             FROM events' . $where . ' ORDER BY id DESC LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset,
            $params
        );

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function event(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM events WHERE id = :id', ['id' => $id]);
    }

    /**
     * Сводка ошибок за период: задачи в DLQ и повторяющиеся ошибки очереди,
     * плюс ошибки журнала синхронизации.
     *
     * @return array{dead: list<array<string, mixed>>, job_errors: list<array<string, mixed>>, sync_errors: list<array<string, mixed>>, counts: array<string, int>}
     */
    public function errors(int $hours = 24): array
    {
        $since = Clock::plusSeconds(-1 * max(1, $hours) * 3600);

        $dead = $this->db->fetchAll(
            'SELECT id, job_type, attempts, max_attempts, last_error, finished_at, updated_at
             FROM jobs WHERE status = :status AND updated_at >= :since
             ORDER BY id DESC LIMIT 200',
            ['status' => 'dead', 'since' => $since]
        );

        // Группировка повторяющихся ошибок среди pending/done-задач, чтобы
        // видеть «одна и та же ошибка в 40 задачах», а не 40 строк.
        $jobErrors = $this->db->fetchAll(
            'SELECT job_type, last_error, COUNT(*) AS cnt, MAX(updated_at) AS last_at
             FROM jobs
             WHERE last_error IS NOT NULL AND last_error <> \'\' AND updated_at >= :since
             GROUP BY job_type, last_error ORDER BY cnt DESC LIMIT 50',
            ['since' => $since]
        );

        $syncErrors = $this->db->fetchAll(
            'SELECT direction, action, message, COUNT(*) AS cnt, MAX(created_at) AS last_at
             FROM sync_log
             WHERE result = :result AND created_at >= :since
             GROUP BY direction, action, message ORDER BY cnt DESC LIMIT 50',
            ['result' => 'error', 'since' => $since]
        );

        $deadCount = (int) ($this->db->fetch(
            'SELECT COUNT(*) AS cnt FROM jobs WHERE status = :status',
            ['status' => 'dead']
        )['cnt'] ?? 0);

        $failedEvents = (int) ($this->db->fetch(
            'SELECT COUNT(*) AS cnt FROM events WHERE status = :status',
            ['status' => 'failed']
        )['cnt'] ?? 0);

        $syncErrorsTotal = (int) ($this->db->fetch(
            'SELECT COUNT(*) AS cnt FROM sync_log WHERE result = :result AND created_at >= :since',
            ['result' => 'error', 'since' => $since]
        )['cnt'] ?? 0);

        return [
            'dead' => $dead,
            'job_errors' => $jobErrors,
            'sync_errors' => $syncErrors,
            'counts' => [
                'dead' => $deadCount,
                'failed_events' => $failedEvents,
                'sync_errors' => $syncErrorsTotal,
                'window_hours' => $hours,
            ],
        ];
    }

    /**
     * Блокировки: активные и просроченные sync_locks и задачи в работе.
     *
     * @return array{locks: list<array<string, mixed>>, running: list<array<string, mixed>>}
     */
    public function locks(): array
    {
        $now = Clock::now();

        $locks = $this->db->fetchAll(
            'SELECT name, owner, expires_at, acquired_at, updated_at,
                    CASE WHEN expires_at >= :now THEN 1 ELSE 0 END AS active
             FROM sync_locks ORDER BY expires_at ASC',
            ['now' => $now]
        );

        $running = $this->db->fetchAll(
            'SELECT id, job_type, attempts, max_attempts, locked_by, locked_at, locked_until, heartbeat_at,
                    CASE WHEN locked_until IS NOT NULL AND locked_until >= :now THEN 1 ELSE 0 END AS active
             FROM jobs WHERE status = :status ORDER BY locked_until ASC',
            ['now' => $now, 'status' => 'running']
        );

        return ['locks' => $locks, 'running' => $running];
    }

    /**
     * Журнал успешных/пропущенных операций.
     *
     * @param array{result?: string, direction?: string, page?: int} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function syncLog(array $filters): array
    {
        $where = [];
        $params = [];

        $result = (string) ($filters['result'] ?? '');
        if (in_array($result, ['ok', 'skipped', 'error'], true)) {
            $where[] = 'result = :result';
            $params['result'] = $result;
        }

        $direction = (string) ($filters['direction'] ?? '');
        if (in_array($direction, ['b24_to_lastochka', 'lastochka_to_b24'], true)) {
            $where[] = 'direction = :direction';
            $params['direction'] = $direction;
        }

        $sqlWhere = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $total = $this->count('sync_log', $sqlWhere, $params);
        [$page, $pages, $offset] = $this->paging($total, (int) ($filters['page'] ?? 1));

        $rows = $this->db->fetchAll(
            'SELECT id, correlation_id, direction, entity_type, b24_id, lastochka_id, action, result, message, created_at
             FROM sync_log' . $sqlWhere . ' ORDER BY id DESC LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset,
            $params
        );

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function conflicts(int $limit = 100): array
    {
        return $this->db->fetchAll(
            'SELECT id, entity_type, b24_id, lastochka_id, field, winner, reason, source, created_at
             FROM conflict_log ORDER BY id DESC LIMIT ' . max(1, $limit)
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function entityMap(int $limit = 100): array
    {
        return $this->db->fetchAll(
            'SELECT id, entity_type, b24_id, lastochka_id, last_direction, last_source, last_synced_at, updated_at
             FROM entity_map ORDER BY updated_at DESC LIMIT ' . max(1, $limit)
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function cursors(): array
    {
        return $this->db->fetchAll('SELECT name, value, updated_at FROM cursors ORDER BY name');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rateLimits(): array
    {
        return $this->db->fetchAll('SELECT name, next_at_ms, updated_at FROM rate_limits ORDER BY name');
    }

    /**
     * @param array<string, scalar|null> $params
     */
    private function count(string $table, string $where, array $params): int
    {
        $row = $this->db->fetch('SELECT COUNT(*) AS cnt FROM ' . $table . $where, $params);

        return (int) ($row['cnt'] ?? 0);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function paging(int $total, int $page): array
    {
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $pages);

        return [$page, $pages, ($page - 1) * self::PAGE_SIZE];
    }
}
