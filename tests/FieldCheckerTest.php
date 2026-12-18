<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\FieldChecker;
use Firmova\LastochkaB24\Admin\MappingInspector;
use Firmova\LastochkaB24\Bitrix24\RestClient;
use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\HttpClient;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Support\RateLimiter;

/**
 * Подменяет crm.<entity>.fields, не трогая сеть: проверяем саму сверку.
 *
 * @return \Closure(string): array<string, mixed>
 */
function stubPortalFields(array $fields): \Closure
{
    return static function (string $entity) use ($fields): array {
        return is_array($fields[$entity] ?? null) ? $fields[$entity] : [];
    };
}

function fieldCheckerFor(array $portalFields): FieldChecker
{
    /** @var array<string, mixed> $mapping */
    $mapping = require APP_ROOT . '/config/mapping.php';

    return new FieldChecker(
        stubPortalFields($portalFields),
        new MappingInspector($mapping),
        static function (string $message, array $context = []): void {
        }
    );
}

TestCase::add('проверка полей: все UF-поля найдены', function (): void {
    $checker = fieldCheckerFor([
        'deal' => [
            'STAGE_ID' => [],
            'UF_CRM_SHIPMENT_ID' => [],
            'UF_CRM_SHIPMENT_NUMBER' => [],
            'UF_CRM_LASTOCHKA_CLIENT_ID' => [],
            'UF_CRM_BATCH_NUMBER' => [],
            'UF_CRM_CARRIER_ID' => [],
            'UF_CRM_WEIGHT_KG' => [],
            'UF_CRM_RELATED_SHIPMENT_ID' => [],
            'UF_CRM_LASTOCHKA_SHIPMENT_ID' => [],
            'UF_CRM_ROUTE' => [],
        ],
    ]);

    $result = $checker->check('shipment');

    TestCase::assertTrue($result['ok']);
    TestCase::assertSame(0, $result['missing']);
});

TestCase::add('проверка полей: отсутствующее UF-поле помечается', function (): void {
    $checker = fieldCheckerFor([
        'deal' => [
            'UF_CRM_SHIPMENT_ID' => [],
            'UF_CRM_SHIPMENT_NUMBER' => [],
        ],
    ]);

    $result = $checker->check('shipment');
    $missing = array_filter($result['fields'], static fn (array $r): bool => $r['status'] === 'missing');

    TestCase::assertTrue($result['ok']);
    TestCase::assertTrue($result['missing'] > 0);
    TestCase::assertSame(true, in_array('UF_CRM_WEIGHT_KG', array_column($missing, 'field'), true));
});

TestCase::add('проверка полей: синонимы проверяются по отдельности', function (): void {
    // carrierId имеет b24 => UF_CRM_CARRIER_ID (один), weightKg — один.
    // Проверяем, что каждая строка результата — отдельное имя.
    $checker = fieldCheckerFor(['deal' => ['UF_CRM_CARRIER_ID' => []]]);
    $result = $checker->check('shipment');

    $carrier = array_values(array_filter(
        $result['fields'],
        static fn (array $r): bool => $r['canonical'] === 'carrierId'
    ));

    TestCase::assertSame(1, count($carrier));
    TestCase::assertSame('ok', $carrier[0]['status']);
});

TestCase::add('проверка полей: системные поля не помечаются как отсутствующие', function (): void {
    $checker = fieldCheckerFor(['deal' => ['ID' => [], 'STAGE_ID' => []]]);
    $result = $checker->check('shipment');

    $ids = array_values(array_filter($result['fields'], static fn (array $r): bool => $r['field'] === 'ID'));

    // ID есть в ответе портала.
    TestCase::assertSame(1, count($ids));
    TestCase::assertSame('ok', $ids[0]['status']);
});

TestCase::add('проверка полей: поле без B24 помечается отдельно', function (): void {
    $checker = fieldCheckerFor(['deal' => []]);
    $result = $checker->check('shipment');

    $deleted = array_values(array_filter(
        $result['fields'],
        static fn (array $r): bool => $r['canonical'] === 'deleted'
    ));

    TestCase::assertSame(1, count($deleted));
    TestCase::assertSame('no-b24', $deleted[0]['status']);
    TestCase::assertSame('—', $deleted[0]['field']);
});

TestCase::add('проверка полей: ошибка REST возвращается без исключения', function (): void {
    /** @var array<string, mixed> $mapping */
    $mapping = require APP_ROOT . '/config/mapping.php';

    $checker = new FieldChecker(
        static function (string $entity): array {
            throw new RuntimeException('REST недоступен');
        },
        new MappingInspector($mapping),
        static function (string $message, array $context = []): void {}
    );

    $result = $checker->check('shipment');

    TestCase::assertSame(false, $result['ok']);
    TestCase::assertSame('REST недоступен', $result['error']);
});

TestCase::add('проверка полей: отсутствие метода объясняется понятно', function (): void {
    /** @var array<string, mixed> $mapping */
    $mapping = require APP_ROOT . '/config/mapping.php';

    $checker = new FieldChecker(
        static function (string $entity): array {
            throw new RuntimeException('HTTP-ошибка 404 при вызове crm.payment.fields');
        },
        new MappingInspector($mapping),
        static function (string $message, array $context = []): void {}
    );

    $result = $checker->check('payment');

    TestCase::assertStringContains('нет метода crm.payment.fields', (string) $result['error']);
});

TestCase::add('проверка полей: checkAll проходит по всем сущностям', function (): void {
    $checker = fieldCheckerFor([
        'company' => ['UF_CRM_INN' => []],
        'contact' => [],
        'deal' => [],
        'payment' => [],
    ]);

    $results = $checker->checkAll();

    TestCase::assertSame(4, count($results));
    TestCase::assertSame(
        ['counterparty', 'contact', 'shipment', 'payment'],
        array_column($results, 'entity')
    );
});
