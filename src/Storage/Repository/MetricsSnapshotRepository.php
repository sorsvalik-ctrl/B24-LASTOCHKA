<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;

/**
 * История агрегатов для будущих графиков. Пока только запись и чтение
 * последних снимков: интерфейс графиков появится позже, а история к тому
 * моменту уже будет собрана.
 */
final class MetricsSnapshotRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $snapshot результат Monitor::snapshot()
     */
    public function record(array $snapshot): int
    {
        $queue = is_array($snapshot['queue'] ?? null) ? $snapshot['queue'] : [];
        $events = is_array($snapshot['events'] ?? null) ? $snapshot['events'] : [];

        return $this->db->insert('metrics_snapshots', [
            'captured_at' => (string) ($snapshot['time'] ?? Clock::now()),
            'jobs_pending' => (int) ($queue['pending'] ?? 0),
            'jobs_running' => (int) ($queue['running'] ?? 0),
            'jobs_done' => (int) ($queue['done'] ?? 0),
            'jobs_dead' => (int) ($queue['dead'] ?? 0),
            'jobs_stuck_running' => (int) ($queue['stuck_running'] ?? 0),
            'oldest_pending_age_seconds' => isset($queue['oldest_pending_age_seconds'])
                ? (int) $queue['oldest_pending_age_seconds']
                : null,
            'events_new' => (int) ($events['new'] ?? 0),
            'events_queued' => (int) ($events['queued'] ?? 0),
            'events_processed' => (int) ($events['processed'] ?? 0),
            'events_skipped' => (int) ($events['skipped'] ?? 0),
            'events_failed' => (int) ($events['failed'] ?? 0),
            'events_without_jobs' => (int) ($events['without_jobs'] ?? 0),
            'conflicts' => (int) ($snapshot['conflicts'] ?? 0),
            'sync_errors' => (int) ($snapshot['recent_failures'] ?? 0),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 100): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM metrics_snapshots ORDER BY id DESC LIMIT ' . max(1, $limit)
        );
    }

    public function purgeOlderThan(int $days = 30): int
    {
        return $this->db->execute(
            'DELETE FROM metrics_snapshots WHERE captured_at < :threshold',
            ['threshold' => Clock::plusSeconds(-1 * max(1, $days) * 86400)]
        )->rowCount();
    }
}
