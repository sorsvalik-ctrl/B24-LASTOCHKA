<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Http;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Repository\CursorRepository;
use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\Logger;

/**
 * Публичный liveness и защищённая диагностика.
 *
 * /health           — только «жив ли процесс и БД», без деталей.
 * /health/detailed  — очереди, курсоры, карты ID; только с HEALTH_TOKEN.
 *
 * Пустой HEALTH_TOKEN означает запрет диагностики, а не разрешение.
 */
final class HealthController
{
    public function __construct(
        private readonly Database $db,
        private readonly EventRepository $events,
        private readonly JobRepository $jobs,
        private readonly MapRepository $maps,
        private readonly CursorRepository $cursors,
        private readonly SyncLogRepository $syncLog,
        private readonly Config $config,
        private readonly Logger $logger
    ) {
    }

    public function handle(): void
    {
        if (!$this->authorized()) {
            JsonResponse::send(403, ['status' => 'forbidden']);

            return;
        }

        $data = $this->detailedData();
        JsonResponse::send($data['database']['ok'] ? 200 : 503, $data);
    }

    public function liveness(): void
    {
        $data = $this->livenessData();
        JsonResponse::send($data['status'] === 'ok' ? 200 : 503, $data);
    }

    /**
     * @return array<string, mixed>
     */
    public function livenessData(): array
    {
        $dbOk = $this->databaseOk();

        return [
            'status' => $dbOk ? 'ok' : 'degraded',
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
            'database' => ['ok' => $dbOk],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detailedData(): array
    {
        $dbOk = $this->databaseOk();

        return [
            'status' => $dbOk ? 'ok' : 'degraded',
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
            'app' => [
                'name' => $this->config->get('app.name', 'lastochka-b24'),
                'env' => $this->config->get('app.env', 'production'),
            ],
            'database' => [
                'ok' => $dbOk,
                'driver' => $this->db->driver(),
                'error' => $dbOk ? null : 'database_unavailable',
            ],
            'queue' => $this->jobs->statsDetailed(),
            'events' => $this->events->stats() + [
                'without_jobs' => $this->events->countWithoutJobs(),
            ],
            'maps' => $this->maps->stats(),
            'cursors' => $this->cursors->all(),
            'last_sync' => $this->syncLog->recent(5),
        ];
    }

    public function authorized(): bool
    {
        $token = (string) $this->config->get('app.health_token', '');

        // Пустой токен — диагностика запрещена.
        if ($token === '') {
            return false;
        }

        $provided = (string) ($_SERVER['HTTP_X_HEALTH_TOKEN'] ?? '');

        // Токен в query string намеренно не поддерживается: он попадает
        // в access-логи и историю прокси.
        if ($provided === '' && (bool) $this->config->get('app.health_allow_query_token', false)) {
            $provided = (string) ($_GET['token'] ?? '');
        }

        return $provided !== '' && hash_equals($token, $provided);
    }

    private function databaseOk(): bool
    {
        try {
            $this->db->fetch('SELECT 1 AS ok');

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Healthcheck: база данных недоступна', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
