<?php

declare(strict_types=1);

define('APP_ROOT', __DIR__);

require APP_ROOT . '/src/autoload.php';

use Firmova\LastochkaB24\Support\Env;
use Firmova\LastochkaB24\Support\RuntimePermissions;

Env::load(APP_ROOT . '/.env');

$timezone = Env::get('APP_TIMEZONE', 'Europe/Moscow');
date_default_timezone_set($timezone);

$varDir = APP_ROOT . '/var';

try {
    RuntimePermissions::ensureDirectory($varDir);
    RuntimePermissions::ensureDirectory($varDir . '/logs');
} catch (\Throwable $e) {
    fwrite(STDERR, "Не удалось подготовить runtime-каталоги: {$e->getMessage()}\n");
    exit(1);
}

// Исправляем права уже существующих runtime-файлов (БД, логи, бэкапы)
// в CLI-процессах. В web-запросах не сканируем дерево целиком: Database
// и Logger ограничивают свои файлы при открытии. Ошибка обхода не должна
// блокировать работу CLI.
if (PHP_SAPI === 'cli') {
    try {
        RuntimePermissions::restrictTree($varDir);
    } catch (\Throwable) {
        // Права отдельных файлов будут исправлены при их открытии.
    }
}
