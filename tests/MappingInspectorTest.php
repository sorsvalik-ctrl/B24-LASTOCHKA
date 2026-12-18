<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\MappingInspector;

/**
 * Экран «Поля» читает тот же config/mapping.php, что и Mapper:
 * проверяем, что данные извлекаются без искажений.
 */
function mappingInspector(): MappingInspector
{
    /** @var array<string, mixed> $mapping */
    $mapping = require APP_ROOT . '/config/mapping.php';

    return new MappingInspector($mapping);
}

TestCase::add('поля: все сущности присутствуют', function (): void {
    $i = mappingInspector();

    TestCase::assertSame(['counterparty', 'contact', 'shipment', 'payment'], $i->entities());
});

TestCase::add('поля: у каждой сущности есть поля и ресурсы', function (): void {
    $i = mappingInspector();

    foreach ($i->entities() as $entity) {
        $summary = $i->summary($entity);
        $fields = $i->fields($entity);

        TestCase::assertTrue($fields !== [], "{$entity}: нет полей");
        TestCase::assertTrue($summary['b24_entity'] !== '', "{$entity}: нет сущности B24");
        TestCase::assertTrue($summary['lastochka_resource'] !== '', "{$entity}: нет ресурса Ласточки");
        TestCase::assertSame(count($fields), $summary['fields'], "{$entity}: число полей не совпадает");
    }
});

TestCase::add('поля: канонические имена уникальны внутри сущности', function (): void {
    $i = mappingInspector();

    foreach ($i->entities() as $entity) {
        $names = array_map(static fn (array $r): string => (string) $r['canonical'], $i->fields($entity));
        TestCase::assertSame(count($names), count(array_unique($names)), "{$entity}: дубликаты полей");
    }
});

TestCase::add('поля: синонимы Ласточки отображаются через разделитель', function (): void {
    $i = mappingInspector();
    $carrier = null;

    foreach ($i->fields('shipment') as $row) {
        if ($row['canonical'] === 'carrierId') {
            $carrier = $row;
        }
    }

    TestCase::assertTrue($carrier !== null);
    TestCase::assertSame('transport_company | carrier_id', $carrier['lastochka']);
});

TestCase::add('поля: поле только для чтения помечено для обеих систем', function (): void {
    $i = mappingInspector();
    $deleted = null;

    foreach ($i->fields('shipment') as $row) {
        if ($row['canonical'] === 'deleted') {
            $deleted = $row;
        }
    }

    TestCase::assertTrue($deleted !== null);
    TestCase::assertSame(false, $deleted['write_b24']);
    TestCase::assertSame(false, $deleted['write_lastochka']);
});

TestCase::add('поля: карта статусов отправки разворачивается', function (): void {
    $i = mappingInspector();
    $status = null;

    foreach ($i->fields('shipment') as $row) {
        if ($row['canonical'] === 'status') {
            $status = $row;
        }
    }

    TestCase::assertTrue($status !== null);
    TestCase::assertTrue($status['enum'] !== null);

    $map = [];
    foreach ($status['enum'] as $entry) {
        $map[$entry['b24']] = $entry['canonical'];
    }

    TestCase::assertSame('new', $map['C2:NEW'] ?? null);
    TestCase::assertSame('in_transit', $map['C2:EXECUTING'] ?? null);
    TestCase::assertSame('completed', $map['C2:WON'] ?? null);
});

TestCase::add('поля: обратная запись статусов известна', function (): void {
    $stages = require APP_ROOT . '/config/stages.php';
    $map = MappingInspector::stages((array) $stages);

    TestCase::assertSame('Принят', $map['lastochka_write']['new'] ?? null);
    TestCase::assertSame('В Пути', $map['lastochka_write']['in_transit'] ?? null);
});

TestCase::add('поля: неизвестная сущность не роняет экран', function (): void {
    $i = mappingInspector();

    TestCase::assertSame([], $i->fields('nope'));
    TestCase::assertSame('', $i->summary('nope')['b24_entity']);
});
