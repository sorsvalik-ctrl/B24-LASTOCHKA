<?php

declare(strict_types=1);

/**
 * Тестовый HTTP-сервер. Счётчик запросов хранится в temp-файле, ключ —
 * полный REQUEST_URI (включая query), чтобы тесты не мешали друг другу.
 */

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
$counterFile = sys_get_temp_dir() . '/lastochka-http-' . md5($uri);
$count = is_file($counterFile) ? (int) file_get_contents($counterFile) : 0;
$count++;
file_put_contents($counterFile, (string) $count);

header('Content-Type: application/json');

switch ($path) {
    case '/flaky-get':
        if ($count <= 2) {
            http_response_code(500);
            echo json_encode(['error' => 'temporary']);
            return;
        }

        echo json_encode(['ok' => true, 'count' => $count]);
        return;

    case '/always-500':
        http_response_code(500);
        echo json_encode(['error' => 'permanent']);
        return;

    case '/rate-limit':
        if ($count === 1) {
            header('Retry-After: 1');
            http_response_code(429);
            echo json_encode(['error' => 'rate_limited']);
            return;
        }

        echo json_encode(['ok' => true, 'count' => $count]);
        return;

    case '/rate-limit-long':
        if ($count === 1) {
            // Заведомо больше любого разумного бюджета повторов.
            header('Retry-After: 3600');
            http_response_code(429);
            echo json_encode(['error' => 'rate_limited_long']);
            return;
        }

        echo json_encode(['ok' => true, 'count' => $count]);
        return;

    case '/rate-limit-date':
        if ($count === 1) {
            header('Retry-After: ' . gmdate('D, d M Y H:i:s \G\M\T', time() + 1));
            http_response_code(429);
            echo json_encode(['error' => 'rate_limited']);
            return;
        }

        echo json_encode(['ok' => true, 'count' => $count]);
        return;

    case '/rate-limit-425':
        if ($count === 1) {
            header('Retry-After: 1');
            http_response_code(425);
            echo json_encode(['error' => 'too_early']);
            return;
        }

        echo json_encode(['ok' => true, 'count' => $count]);
        return;

    case '/slow':
        usleep(2_000_000);
        echo json_encode(['ok' => true]);
        return;

    case '/crm.deal.list.json':
        if ($count === 1) {
            header('Retry-After: 1');
            echo json_encode(['error' => 'QUERY_LIMIT_EXCEEDED', 'error_description' => 'too many']);
            return;
        }

        echo json_encode(['result' => [['ID' => '1']], 'next' => null]);
        return;

    case '/crm.long.rate.json':
        // Лимит Битрикс24 в теле ответа + длинный Retry-After.
        header('Retry-After: 3600');
        echo json_encode(['error' => 'QUERY_LIMIT_EXCEEDED', 'error_description' => 'long pause']);
        return;

    case '/batch.json':
        echo json_encode([
            'result' => [
                'result' => ['ok' => 1],
                'result_error' => ['bad' => ['error' => 'ERROR_BAD']],
            ],
        ]);
        return;

    case '/sensitive-error':
        http_response_code(500);
        echo json_encode([
            'error' => 'failed for ivanov@example.by, +375291234567',
            'token' => 'super-secret-token',
        ]);
        return;

    default:
        echo json_encode(['ok' => true, 'count' => $count]);
        return;
}
