<?php

declare(strict_types=1);

/**
 * Статика панели /admin/assets/*.css. Явный скрипт вместо «php -S» — чтобы
 * не зависеть от того, отдаёт ли веб-сервер файлы из этого каталога сам.
 */
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

if (preg_match('#^/admin/assets/([a-z0-9\-]+\.css)$#', $path, $m) === 1) {
    $file = __DIR__ . '/assets/' . $m[1];

    if (is_file($file)) {
        header('Content-Type: text/css; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        readfile($file);

        return;
    }
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Not Found\n";
