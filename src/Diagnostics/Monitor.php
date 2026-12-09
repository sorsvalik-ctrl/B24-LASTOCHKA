<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Diagnostics;

use Firmova\LastochkaB24\Storage\Repository\ConflictLogRepository;
use Firmova\LastochkaB24\Storage\Repository\CursorRepository;
use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;

/**
 * Структурированные метрики состояния интеграции.
 * Не содержит payload, ПДн и секретов.
 */
final class Monitor
{
    public function __construct(
        private readonly EventRepository $events,
        private readonly JobRepository $jobs,
        private readonly CursorRepository $cursors,
        private readonly SyncLogRepository $syncLog,
        private readonly ConflictLogRepository $conflictLog
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $queue = $this->jobs->statsDetailed();
        $events = $this->events->stats();

        return [
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
            'queue' => $queue + [
                'dlq' => $queue['dead'] ?? 0,
            ],
            'events' => $events + [
                'without_jobs' => $this->events->countWithoutJobs(),
            ],
            'cursors' => $this->cursors->allWithUpdatedAt(),
            'last_successful_sync' => $this->syncLog->lastSuccessByDirection(),
            'recent_failures' => $this->syncLog->countByResult('error'),
            'conflicts' => $this->conflictLog->count(),
        ];
    }
}
