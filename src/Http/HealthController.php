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

        $dbOk = true;
        $dbError = null;

        try {
            $this->db->fetch('SELECT 1 AS ok');
        } catch (\Throwable $e) {
            $dbOk = false;
            $dbError = $e->getMessage();
            $this->logger->error('Healthcheck: база данных недоступна', ['error' => $e->getMessage()]);
        }

        $data = [
            'status' => $dbOk ? 'ok' : 'degraded',
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
            'app' => [
                'name' => $this->config->get('app.name', 'lastochka-b24'),
                'env' => $this->config->get('app.env', 'production'),
            ],
            'database' => [
                'ok' => $dbOk,
                'driver' => $this->db->driver(),
                'error' => $dbError,
            ],
            'queue' => $this->jobs->stats(),
            'events' => $this->events->stats(),
            'maps' => $this->maps->stats(),
            'cursors' => $this->cursors->all(),
            'last_sync' => $this->syncLog->recent(5),
        ];

        JsonResponse::send($dbOk ? 200 : 503, $data);
    }

    private function authorized(): bool
    {
        $token = (string) $this->config->get('app.health_token', '');

        if ($token === '') {
            return true;
        }

        $provided = (string) ($_GET['token'] ?? $_SERVER['HTTP_X_HEALTH_TOKEN'] ?? '');

        return $provided !== '' && hash_equals($token, $provided);
    }
}
