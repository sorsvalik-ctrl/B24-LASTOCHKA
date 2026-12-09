<?php

declare(strict_types=1);

use Firmova\LastochkaB24\App;
use Firmova\LastochkaB24\Http\JsonResponse;

require dirname(__DIR__) . '/bootstrap.php';

$app = new App();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$path = rtrim($path, '/') ?: '/';

try {
    if ($method === 'POST' && $path === '/webhook/b24') {
        $app->b24WebhookController()->handle();
        return;
    }

    if ($method === 'POST' && $path === '/webhook/lastochka') {
        $app->lastochkaWebhookController()->handle();
        return;
    }

    if (in_array($method, ['GET', 'HEAD'], true) && $path === '/health') {
        $app->healthController()->handle();
        return;
    }

    if (in_array($method, ['GET', 'HEAD'], true) && $path === '/') {
        JsonResponse::send(200, [
            'name' => 'lastochka-b24',
            'status' => 'ok',
            'endpoints' => [
                'POST /webhook/b24' => 'события Битрикс24 (исходящий вебхук)',
                'POST /webhook/lastochka' => 'события «Ласточки»',
                'GET /health' => 'состояние очереди и синхронизации',
            ],
        ]);
        return;
    }

    JsonResponse::send(404, ['status' => 'not_found']);
} catch (\Throwable $e) {
    $app->logger()->error('Необработанная ошибка HTTP-запроса', [
        'method' => $method,
        'path' => $path,
        'error' => $e->getMessage(),
        'exception' => $e::class,
    ]);

    JsonResponse::send(500, ['status' => 'error', 'message' => 'internal_error']);
}
