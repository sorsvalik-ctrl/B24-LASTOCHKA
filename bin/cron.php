#!/usr/bin/env php
<?php

declare(strict_types=1);

use Firmova\LastochkaB24\App;

require dirname(__DIR__) . '/bootstrap.php';

$app = new App();

try {
    $stats = $app->worker()->runOnce(200);

    fwrite(STDOUT, json_encode($stats, JSON_UNESCAPED_UNICODE) . PHP_EOL);
} catch (Throwable $e) {
    $app->logger()->error('Ошибка cron-запуска', [
        'error' => $e->getMessage(),
        'exception' => $e::class,
    ]);

    fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
