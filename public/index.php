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
    if ($path === '/admin' || str_starts_with($path, '/admin/')) {
        // Панель и её статика. При пустом ADMIN_USERS отдаёт 404.
        if (preg_match('#^/admin/assets/([a-z0-9\-]+\.css)$#', $path, $m) === 1) {
            $css = __DIR__ . '/admin/assets/' . $m[1];

            if (is_file($css)) {
                header('Content-Type: text/css; charset=utf-8');
                header('Cache-Control: public, max-age=3600');
                readfile($css);

                return;
            }
        }

        $app->adminController()->handle();

        return;
    }

    if ($method === 'POST' && $path === '/webhook/b24') {
        $app->b24WebhookController()->handle();
        return;
    }

    if ($method === 'POST' && $path === '/webhook/lastochka') {
        $app->lastochkaWebhookController()->handle();
        return;
    }

    if (in_array($method, ['GET', 'HEAD'], true) && $path === '/health') {
        try {
            $app->healthController()->liveness();
        } catch (\Throwable $e) {
            // Даже при недоступной БД liveness должен ответить, а не 500.
            $app->logger()->error('Liveness: база данных недоступна', ['error' => $e->getMessage()]);
            JsonResponse::send(503, ['status' => 'degraded', 'database' => ['ok' => false]]);
        }

        return;
    }

    if (in_array($method, ['GET', 'HEAD'], true) && $path === '/health/detailed') {
        try {
            $app->healthController()->handle();
        } catch (\Throwable $e) {
            $app->logger()->error('Healthcheck: ошибка диагностики', ['error' => $e->getMessage()]);
            JsonResponse::send(503, ['status' => 'degraded']);
        }

        return;
    }

    if (in_array($method, ['GET', 'HEAD'], true) && $path === '/') {
        JsonResponse::send(200, [
            'name' => 'lastochka-b24',
            'status' => 'ok',
            'endpoints' => [
                'POST /webhook/b24' => 'события Битрикс24 (исходящий вебхук)',
                'POST /webhook/lastochka' => 'события «Ласточки»',
                'GET /health' => 'публичный liveness',
                'GET /health/detailed' => 'диагностика (X-Health-Token)',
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
