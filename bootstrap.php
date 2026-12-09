<?php

declare(strict_types=1);

define('APP_ROOT', __DIR__);

require APP_ROOT . '/src/autoload.php';

use Firmova\LastochkaB24\Support\Env;

Env::load(APP_ROOT . '/.env');

$timezone = Env::get('APP_TIMEZONE', 'Europe/Moscow');
date_default_timezone_set($timezone);

$varDir = APP_ROOT . '/var';
if (!is_dir($varDir) && !mkdir($varDir, 0775, true) && !is_dir($varDir)) {
    fwrite(STDERR, "Не удалось создать каталог var: {$varDir}\n");
    exit(1);
}

$logDir = $varDir . '/logs';
if (!is_dir($logDir) && !mkdir($logDir, 0775, true) && !is_dir($logDir)) {
    fwrite(STDERR, "Не удалось создать каталог логов: {$logDir}\n");
    exit(1);
}
