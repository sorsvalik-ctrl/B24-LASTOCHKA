<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Support\Logger;

test('Логгер маскирует телефоны и email', static function (): void {
    $file = tempnam(sys_get_temp_dir(), 'lastochka-pii-');
    TestCase::assertNotNull($file);

    $logger = new Logger('test', $file, 'debug');
    $logger->info('Проверка PII', [
        'phone' => '+375291234567',
        'email' => 'ivanov@example.by',
        'body' => 'Клиент Иван, тел. +375291234567, email ivanov@example.by',
    ]);

    $content = (string) file_get_contents($file);
    @unlink($file);

    TestCase::assertStringContains('[redacted]', $content);
    TestCase::assertStringContains('[phone]', $content);
    TestCase::assertStringContains('[email]', $content);
    TestCase::assertFalse(str_contains($content, '+375291234567'));
    TestCase::assertFalse(str_contains($content, 'ivanov@example.by'));
});
