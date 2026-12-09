<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Support\CompositeCursor;

/**
 * @return array<string, mixed>
 */
function paginationShipment(string $id, string $date): array
{
    return [
        'TITLE' => 'Отправка ' . $id,
        'STAGE_ID' => 'C2:NEW',
        'DATE_MODIFY' => $date,
        'UF_CRM_SHIPMENT_ID' => 'SH-' . $id,
        'UF_CRM_SHIPMENT_NUMBER' => $id . '/26',
        'UF_CRM_ROUTE' => 'Минск → Москва',
    ];
}

function cursorValue($db, string $name): ?string
{
    $row = $db->fetch('SELECT value FROM cursors WHERE name = :name', ['name' => $name]);

    return $row !== null ? (string) $row['value'] : null;
}

test('Пагинация: записей больше, чем размер пачки — читаются все', static function (): void {
    [$engine, $b24, , $db] = makeSyncEngine('both', 'both');
    $date = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);

    for ($i = 1; $i <= 5; $i++) {
        $b24->seed('shipment', (string) $i, paginationShipment((string) $i, $date));
    }

    $total = 0;

    for ($i = 0; $i < 5; $i++) {
        $pulled = $engine->pullB24('shipment', null, 2);
        $total += $pulled;

        if ($pulled === 0) {
            break;
        }
    }

    TestCase::assertSame(5, $total);
    TestCase::assertCount(5, $db->fetchAll('SELECT * FROM jobs'));

    $cursor = CompositeCursor::parse(cursorValue($db, 'b24:shipment'));
    TestCase::assertSame('5', $cursor['id']);
});

test('Пагинация: одинаковый DATE_MODIFY у множества записей не теряется', static function (): void {
    [$engine, $b24, , $db] = makeSyncEngine('both', 'both');
    $date = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);

    for ($i = 10; $i <= 14; $i++) {
        $b24->seed('shipment', (string) $i, paginationShipment((string) $i, $date));
    }

    $engine->pullB24('shipment', null, 2);
    $engine->pullB24('shipment', null, 2);
    $engine->pullB24('shipment', null, 2);

    $ids = array_map(
        static fn (array $job): string => (string) (json_decode((string) $job['payload'], true)['entity_id'] ?? ''),
        $db->fetchAll('SELECT * FROM jobs ORDER BY id')
    );

    sort($ids);
    TestCase::assertSame(['10', '11', '12', '13', '14'], $ids);
});

test('Пагинация: сбой на второй странице не сдвигает cursor, повтор догоняет', static function (): void {
    [$engine, $b24, , $db] = makeSyncEngine('both', 'both');
    $date = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);

    for ($i = 1; $i <= 4; $i++) {
        $b24->seed('shipment', (string) $i, paginationShipment((string) $i, $date));
    }

    TestCase::assertSame(2, $engine->pullB24('shipment', null, 2));
    $cursorAfterFirst = cursorValue($db, 'b24:shipment');
    TestCase::assertNotNull($cursorAfterFirst);

    $b24->failListChangedAtCall = 2;

    try {
        $engine->pullB24('shipment', null, 2);
        TestCase::assertTrue(false, 'Ожидалась ошибка второй страницы');
    } catch (Throwable $e) {
        TestCase::assertStringContains('Временная ошибка', $e->getMessage());
    }

    TestCase::assertSame($cursorAfterFirst, cursorValue($db, 'b24:shipment'), 'cursor не должен сдвигаться при сбое');

    $b24->failListChangedAtCall = 0;
    $pulled = 0;

    for ($i = 0; $i < 4; $i++) {
        $next = $engine->pullB24('shipment', null, 2);
        $pulled += $next;

        if ($next === 0) {
            break;
        }
    }

    TestCase::assertSame(2, $pulled);
    TestCase::assertCount(4, $db->fetchAll('SELECT * FROM jobs'));
});

test('Пагинация: изменение записи во время обхода попадает в следующую пачку', static function (): void {
    [$engine, $b24, , $db] = makeSyncEngine('both', 'both');
    $date = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);

    for ($i = 1; $i <= 3; $i++) {
        $b24->seed('shipment', (string) $i, paginationShipment((string) $i, $date));
    }

    TestCase::assertSame(2, $engine->pullB24('shipment', null, 2));

    $b24->update('shipment', '1', ['UF_CRM_ROUTE' => 'Минск → Гомель']);
    $pulled = $engine->pullB24('shipment', null, 2);
    TestCase::assertSame(2, $pulled);

    $jobsForOne = $db->fetchAll(
        "SELECT * FROM jobs WHERE payload LIKE '%\"entity_id\":\"1\"%'"
    );
    TestCase::assertCount(2, $jobsForOne, 'изменённая запись должна получить новую задачу');
});

test('Пагинация: пустая страница и последняя страница не двигают cursor назад', static function (): void {
    [$engine, $b24, , $db] = makeSyncEngine('both', 'both');
    $date = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
    $b24->seed('shipment', '1', paginationShipment('1', $date));

    TestCase::assertSame(1, $engine->pullB24('shipment', null, 10));
    $cursor = cursorValue($db, 'b24:shipment');
    TestCase::assertSame(0, $engine->pullB24('shipment', null, 10));
    TestCase::assertSame($cursor, cursorValue($db, 'b24:shipment'));
});

test('Пагинация: повторное чтение перекрывающегося интервала не создаёт дубли задач', static function (): void {
    [$engine, $b24, , $db] = makeSyncEngine('both', 'both');
    $date = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
    $b24->seed('shipment', '1', paginationShipment('1', $date));

    $since = gmdate('Y-m-d\TH:i:s\Z', time() - 7200);
    TestCase::assertSame(1, $engine->pullB24('shipment', $since, 10));
    TestCase::assertSame(1, $engine->pullB24('shipment', $since, 10));

    TestCase::assertCount(1, $db->fetchAll('SELECT * FROM jobs'));
});

test('Пагинация: старый cursor без ID читается и обновляется в составной', static function (): void {
    [$engine, $b24, , $db] = makeSyncEngine('both', 'both');
    $date = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
    $b24->seed('shipment', '7', paginationShipment('7', $date));

    $db->insert('cursors', [
        'name' => 'b24:shipment',
        'value' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200),
        'updated_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200),
    ]);

    TestCase::assertSame(1, $engine->pullB24('shipment', null, 10));

    $cursor = CompositeCursor::parse(cursorValue($db, 'b24:shipment'));
    TestCase::assertSame('7', $cursor['id']);
});
