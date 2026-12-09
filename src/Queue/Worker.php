<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Queue;

use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Sync\SyncEngine;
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
        ?string $workerId = null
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

        $recovered = $this->jobs->reclaimExpired(200);
        if ($recovered['requeued'] > 0 || $recovered['dead'] > 0) {
            $this->logger->warning('Восстановлены задачи с истёкшим lease', [
                'worker_id' => $this->workerId,
                'requeued' => $recovered['requeued'],
                'dead' => $recovered['dead'],
            ]);
        }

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

            try {
                $result = $this->dispatch($job);
                $completed = $this->jobs->complete($jobId, $this->workerId);
                $stats['done']++;

                if (!$completed) {
                    $this->logger->warning('Задача завершена, но lease уже был потерян', [
                        'job_id' => $jobId,
                        'worker_id' => $this->workerId,
                    ]);
                }

                $this->logger->info('Задача очереди выполнена', [
                    'job_id' => $jobId,
                    'worker_id' => $this->workerId,
                    'job_type' => $job['job_type'],
                    'attempt' => $job['attempts'],
                    'result' => $result,
                ]);
            } catch (\Throwable $e) {
                $status = $this->jobs->fail($jobId, $e->getMessage(), null, $this->workerId);

                if ($status === 'stale') {
                    $this->logger->warning('Задача завершилась ошибкой, но lease уже был потерян', [
                        'job_id' => $jobId,
                        'worker_id' => $this->workerId,
                        'error' => $e->getMessage(),
                    ]);

                    continue;
                }

                $stats[$status === 'dead' ? 'dead' : 'retried']++;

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
                isset($payload['version']) && is_numeric($payload['version']) ? (int) $payload['version'] : null
            ),
            'lastochka.payload.sync' => $this->engine->syncFromLastochkaPayload(
                $type,
                is_array($payload['payload'] ?? null) ? $payload['payload'] : [],
                isset($payload['correlation_id']) ? (string) $payload['correlation_id'] : null,
                isset($payload['action']) ? (string) $payload['action'] : null,
                isset($payload['version']) && is_numeric($payload['version']) ? (int) $payload['version'] : null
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
            ],
            default => throw new \RuntimeException('Неизвестный тип задачи: ' . $job['job_type']),
        };
    }
}
