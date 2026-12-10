<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Queue;

use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Sync\AmbiguousCreateException;
use Firmova\LastochkaB24\Sync\LinkedCompanyMissingException;
use Firmova\LastochkaB24\Sync\SyncEngine;
use Firmova\LastochkaB24\Support\AlertNotifier;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\Logger;

final class Worker
{
    private readonly string $workerId;

    public function __construct(
        private readonly JobRepository $jobs,
        private readonly IdempotencyRepository $idempotency,
        private readonly SyncEngine $engine,
        private readonly Config $config,
        private readonly Logger $logger,
        ?string $workerId = null,
        private readonly ?EventRepository $events = null,
        private readonly ?AlertNotifier $alerts = null
    ) {
        $this->workerId = $workerId ?? ((gethostname() ?: 'host') . ':' . getmypid() . ':' . bin2hex(random_bytes(4)));
    }

    /**
     * @return array{processed: int, done: int, retried: int, dead: int}
     */
    public function runOnce(int $limit = 50, string $queue = 'default'): array
    {
        $stats = ['processed' => 0, 'done' => 0, 'retried' => 0, 'dead' => 0];
        $leaseSeconds = max(30, (int) $this->config->get('queue.lease_seconds', 900));
        $configuredHeartbeat = (int) $this->config->get('queue.heartbeat_interval_seconds', 0);
        $heartbeatInterval = $configuredHeartbeat > 0
            ? min(60, max(5, $configuredHeartbeat))
            : min(60, max(5, intdiv($leaseSeconds, 3)));

        $recovered = $this->jobs->reclaimExpired(200);
        if ($recovered['requeued'] > 0 || $recovered['dead'] > 0) {
            $this->logger->warning('Восстановлены задачи с истёкшим lease', [
                'worker_id' => $this->workerId,
                'requeued' => $recovered['requeued'],
                'dead' => $recovered['dead'],
            ]);

            if ($recovered['dead'] > 0) {
                $this->alerts?->dlq('lease_expired', [
                    'worker_id' => $this->workerId,
                    'requeued' => $recovered['requeued'],
                    'dead' => $recovered['dead'],
                ]);
            }
        }

        $this->reconcileEventStatuses();

        for ($i = 0; $i < $limit; $i++) {
            try {
                $job = $this->jobs->reserve($queue, $this->workerId, $leaseSeconds);
            } catch (\Throwable $e) {
                $this->logger->error('Не удалось захватить задачу очереди', [
                    'worker_id' => $this->workerId,
                    'queue' => $queue,
                    'error' => $e->getMessage(),
                ]);
                break;
            }

            if ($job === null) {
                break;
            }

            $stats['processed']++;
            $jobId = (int) $job['id'];
            $leaseToken = (string) ($job['lease_token'] ?? '');
            $eventId = $this->eventId($job);

            if ($leaseToken === '') {
                // reserve() всегда выдаёт токен. Пустой токен означает
                // повреждённую строку: менять её нельзя, иначе можно
                // перезаписать чужую задачу.
                $this->logger->error('Задача захвачена без lease_token; изменение состояния запрещено', [
                    'job_id' => $jobId,
                    'worker_id' => $this->workerId,
                ]);

                continue;
            }

            $heartbeat = new LeaseHeartbeat(
                $this->jobs,
                $jobId,
                $this->workerId,
                $leaseToken,
                $leaseSeconds,
                $heartbeatInterval,
                $this->logger
            );
            $heartbeat->start();

            try {
                $result = $this->dispatch($job);
                $heartbeat->stop();

                // Перед фиксацией результата обязательно убеждаемся, что
                // lease всё ещё наш. Если нет — результат устарел.
                if ($heartbeat->failed() || !$heartbeat->touch()) {
                    $this->logger->warning('Lease потерян до завершения задачи; результат не фиксируется', [
                        'job_id' => $jobId,
                        'worker_id' => $this->workerId,
                    ]);

                    continue;
                }

                $completed = $this->jobs->complete($jobId, $this->workerId, $leaseToken);

                if (!$completed) {
                    $this->logger->warning('Задача завершена, но lease уже был потерян', [
                        'job_id' => $jobId,
                        'worker_id' => $this->workerId,
                    ]);

                    continue;
                }

                $stats['done']++;

                $this->markEventProcessed($eventId);

                $this->logger->info('Задача очереди выполнена', [
                    'job_id' => $jobId,
                    'worker_id' => $this->workerId,
                    'job_type' => $job['job_type'],
                    'attempt' => $job['attempts'],
                    'result' => $result,
                ]);
            } catch (\Throwable $e) {
                $heartbeat->stop();

                // Неоднозначный CREATE нельзя повторять автоматически:
                // внешняя сущность могла уже создаться.
                if ($e instanceof AmbiguousCreateException && !$this->retryAmbiguousCreate()) {
                    $killed = $this->jobs->kill(
                        $jobId,
                        $e->getMessage(),
                        $this->workerId,
                        $leaseToken
                    );

                    if ($killed) {
                        $stats['dead']++;
                        $this->markEventFailed($eventId, $e->getMessage());
                        $this->logger->error('Задача переведена в DLQ: неоднозначный результат CREATE', [
                            'job_id' => $jobId,
                            'worker_id' => $this->workerId,
                            'job_type' => $job['job_type'],
                            'error' => $e->getMessage(),
                        ]);
                        $this->alerts?->dlq('ambiguous_create', $this->jobAlertContext($job, $jobId, $e));
                    } else {
                        $this->logger->warning('Не удалось перевести задачу в DLQ: lease потерян', [
                            'job_id' => $jobId,
                            'worker_id' => $this->workerId,
                        ]);
                    }

                    continue;
                }

                $status = $this->jobs->fail(
                    $jobId,
                    $e->getMessage(),
                    null,
                    $this->workerId,
                    $leaseToken
                );

                if ($status === 'stale') {
                    $this->logger->warning('Задача завершилась ошибкой, но lease уже был потерян', [
                        'job_id' => $jobId,
                        'worker_id' => $this->workerId,
                        'error' => $e->getMessage(),
                    ]);

                    continue;
                }

                $stats[$status === 'dead' ? 'dead' : 'retried']++;

                if ($status === 'dead') {
                    $this->markEventFailed($eventId, $e->getMessage());
                    $this->alerts?->dlq(
                        $e instanceof LinkedCompanyMissingException ? 'linked_company_missing' : 'job_dead',
                        $this->jobAlertContext($job, $jobId, $e)
                    );
                }

                $this->logger->error('Задача очереди завершилась ошибкой', [
                    'job_id' => $jobId,
                    'worker_id' => $this->workerId,
                    'job_type' => $job['job_type'],
                    'attempt' => $job['attempts'],
                    'max_attempts' => $job['max_attempts'],
                    'status' => $status,
                    'error' => $e->getMessage(),
                    'exception' => $e::class,
                ]);
            }
        }

        return $stats;
    }

    /**
     * Восстанавливает события, у которых нет задачи. Безопасно запускать
     * повторно: уникальный dedupe_key не даст создать вторую задачу.
     *
     * @return array{recovered: int, skipped: int, duplicate: int}
     */
    public function recoverMissingEvents(int $limit = 100): array
    {
        $result = ['recovered' => 0, 'skipped' => 0, 'duplicate' => 0];

        if ($this->events === null) {
            return $result;
        }

        // Сначала закрываем «зависшие» queued-события, у которых задача уже
        // завершилась (сбой между complete() и markEventProcessed()).
        $this->reconcileEventStatuses();

        foreach ($this->events->findWithoutJobs($limit) as $event) {
            $payload = json_decode((string) $event['payload'], true);
            $payload = is_array($payload) ? $payload : [];
            $type = (string) $event['entity_type'];
            $id = (string) $event['entity_id'];
            $source = (string) $event['source'];
            $eventType = (string) $event['event_type'];

            if ($source === 'b24') {
                $action = str_ends_with($eventType, 'ADD')
                    ? 'add'
                    : (str_ends_with($eventType, 'DELETE') ? 'delete' : 'update');
                $job = $this->engine->planB24Event([
                    'entity_type' => $type,
                    'entity_id' => $id,
                    'action' => $action,
                ]);
            } else {
                $action = isset($payload['action']) && is_string($payload['action']) ? $payload['action'] : 'update';
                $version = isset($payload['version']) && is_numeric($payload['version']) ? (int) $payload['version'] : null;
                $eventAt = isset($payload['timestamp']) && is_string($payload['timestamp'])
                    ? $payload['timestamp']
                    : null;

                // Восстановление намеренно идёт через GET к API «Ласточки»,
                // а не через сохранённый payload: payload может быть
                // замаскирован (EVENT_PAYLOAD_MODE=masked).
                $job = $this->engine->planLastochkaEvent([
                    'entity_type' => $type,
                    'entity_id' => $id,
                    'action' => $action,
                    'version' => $version,
                    'event_at' => $eventAt,
                ]);
            }

            $accepted = $this->events->accept(
                $source,
                (string) $event['event_key'],
                $eventType,
                $type,
                $id,
                $payload,
                $job
            );

            match ($accepted['status']) {
                'recovered' => $result['recovered']++,
                'accepted' => $result['recovered']++,
                'ignored' => $result['skipped']++,
                default => $result['duplicate']++,
            };
        }

        return $result;
    }

    /**
     * @return array{processed: int, done: int, retried: int, dead: int}
     */
    public function runForever(int $sleepSeconds = 5, int $limit = 200, string $queue = 'default'): array
    {
        $total = ['processed' => 0, 'done' => 0, 'retried' => 0, 'dead' => 0];

        while (true) {
            $stats = $this->runOnce($limit, $queue);

            foreach ($total as $key => $value) {
                $total[$key] = $value + $stats[$key];
            }

            if ($stats['processed'] === 0) {
                sleep(max(1, $sleepSeconds));
            }
        }
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function dispatch(array $job): array
    {
        $payload = $job['payload_decoded'] ?? [];
        if (!is_array($payload)) {
            $payload = [];
        }

        $type = (string) ($payload['entity_type'] ?? '');

        return match ((string) $job['job_type']) {
            'b24.entity.sync' => $this->engine->syncFromB24(
                $type,
                (string) ($payload['entity_id'] ?? ''),
                isset($payload['correlation_id']) ? (string) $payload['correlation_id'] : null
            ),
            'lastochka.entity.sync' => $this->engine->syncFromLastochka(
                $type,
                (string) ($payload['entity_id'] ?? ''),
                isset($payload['correlation_id']) ? (string) $payload['correlation_id'] : null,
                isset($payload['action']) ? (string) $payload['action'] : null,
                isset($payload['version']) && is_numeric($payload['version']) ? (int) $payload['version'] : null,
                isset($payload['event_at']) && is_string($payload['event_at']) ? $payload['event_at'] : null
            ),
            'lastochka.payload.sync' => $this->engine->syncFromLastochkaPayload(
                $type,
                is_array($payload['payload'] ?? null) ? $payload['payload'] : [],
                isset($payload['correlation_id']) ? (string) $payload['correlation_id'] : null,
                isset($payload['action']) ? (string) $payload['action'] : null,
                isset($payload['version']) && is_numeric($payload['version']) ? (int) $payload['version'] : null,
                isset($payload['event_at']) && is_string($payload['event_at']) ? $payload['event_at'] : null
            ),
            'b24.pull' => [
                'pulled' => $this->engine->pullB24(
                    $type,
                    isset($payload['since']) ? (string) $payload['since'] : null,
                    isset($payload['limit']) ? (int) $payload['limit'] : null
                ),
            ],
            'lastochka.pull' => [
                'pulled' => $this->engine->pullLastochka(
                    $type,
                    isset($payload['cursor']) ? (string) $payload['cursor'] : null,
                    isset($payload['limit']) ? (int) $payload['limit'] : null
                ),
            ],
            'maintenance.cleanup' => [
                'jobs_purged' => $this->jobs->purgeCompleted((int) $this->config->get('sync.retention_days', 14)),
                'idempotency_purged' => $this->idempotency->cleanup((int) $this->config->get('sync.retention_days', 14)),
                'events_purged' => $this->events?->purgeProcessed(
                    (int) $this->config->get('storage.event_retention_days', 30)
                ) ?? 0,
            ],
            default => throw new \RuntimeException('Неизвестный тип задачи: ' . $job['job_type']),
        };
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function jobAlertContext(array $job, int $jobId, \Throwable $e): array
    {
        $payload = is_array($job['payload_decoded'] ?? null) ? $job['payload_decoded'] : [];

        return [
            'job_id' => $jobId,
            'job_type' => $job['job_type'] ?? null,
            'entity_type' => $payload['entity_type'] ?? null,
            'entity_id' => $payload['entity_id'] ?? null,
            'attempts' => $job['attempts'] ?? null,
            'max_attempts' => $job['max_attempts'] ?? null,
            'error' => $e->getMessage(),
        ];
    }

    /**
     * @param array<string, mixed> $job
     */
    private function eventId(array $job): ?int
    {
        if (isset($job['event_id']) && $job['event_id'] !== null && $job['event_id'] !== '') {
            return (int) $job['event_id'];
        }

        $payload = $job['payload_decoded'] ?? [];

        return is_array($payload) && isset($payload['event_id']) ? (int) $payload['event_id'] : null;
    }

    private function markEventProcessed(?int $eventId): void
    {
        if ($eventId === null || $this->events === null) {
            return;
        }

        try {
            $this->events->markProcessed($eventId);
        } catch (\Throwable $e) {
            $this->logger->warning('Не удалось отметить событие обработанным', [
                'event_id' => $eventId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Чинит события, оставшиеся queued после того, как связанная задача уже
     * стала done/dead. Не удаляет необработанные события.
     */
    private function reconcileEventStatuses(): void
    {
        if ($this->events === null) {
            return;
        }

        try {
            $result = $this->events->reconcileJobStatuses(200);

            if ($result['processed'] > 0 || $result['failed'] > 0) {
                $this->logger->warning('Восстановлены статусы событий по завершённым задачам', [
                    'worker_id' => $this->workerId,
                    'processed' => $result['processed'],
                    'failed' => $result['failed'],
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Не удалось восстановить статусы событий', [
                'worker_id' => $this->workerId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function markEventFailed(?int $eventId, string $error): void
    {
        if ($eventId === null || $this->events === null) {
            return;
        }

        try {
            $this->events->markFailed($eventId, $error);
        } catch (\Throwable $e) {
            $this->logger->warning('Не удалось отметить событие ошибочным', [
                'event_id' => $eventId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function retryAmbiguousCreate(): bool
    {
        return (bool) $this->config->get('sync.retry_ambiguous_create', false);
    }
}
