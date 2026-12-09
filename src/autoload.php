<?php

declare(strict_types=1);

/**
 * Простой PSR-4-совместимый автозагрузчик без Composer.
 * Проект намеренно не тянет runtime-зависимостей: только PHP 8.2+, PDO и cURL.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Firmova\\LastochkaB24\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($file)) {
        require $file;
    }
});
