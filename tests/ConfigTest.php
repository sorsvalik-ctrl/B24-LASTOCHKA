<?php

declare(strict_types=1);

test('Конфигурация: поля отправки принадлежат «Ласточке»', static function (): void {
    /** @var array<string, mixed> $config */
    $config = require APP_ROOT . '/config/config.php';
    $owners = $config['sync']['conflict']['shipment']['field_owners'] ?? [];

    TestCase::assertSame('lastochka', $owners['route'] ?? null);
    TestCase::assertSame('lastochka', $owners['amount'] ?? null);
    TestCase::assertSame('lastochka', $owners['currency'] ?? null);
    TestCase::assertSame('lastochka', $owners['status'] ?? null);
});
