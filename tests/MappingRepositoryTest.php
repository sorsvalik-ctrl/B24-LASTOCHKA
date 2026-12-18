<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Storage\Repository\MappingRepository;
use Firmova\LastochkaB24\Sync\Mapper;

/**
 * Перенос маппинга в БД не должен менять поведение: конфиг из файла,
 * сохранённый в БД и загруженный обратно, обязан совпасть байт-в-байт
 * по всем полям и картам статусов.
 */

/**
 * @return array{0: MappingRepository, 1: array<string, mixed>, 2: array<string, mixed>}
 */
function mappingFixture(): array
{
    $db = freshTestDb();
    /** @var array<string, mixed> $file */
    $file = require APP_ROOT . '/config/mapping.php';
    /** @var array<string, mixed> $stages */
    $stages = require APP_ROOT . '/config/stages.php';

    return [new MappingRepository($db), $file, $stages];
}

TestCase::add('маппинг в БД: пустая база не выдаёт конфиг', function (): void {
    $db = freshTestDb();

    TestCase::assertSame(false, (new MappingRepository($db))->isPopulated());
    TestCase::assertSame([], (new MappingRepository($db))->load());
});

TestCase::add('маппинг в БД: после импорта база помечена заполненной', function (): void {
    [$repo, $file, $stages] = mappingFixture();
    $repo->save($file, $stages);

    TestCase::assertSame(true, $repo->isPopulated());
});

TestCase::add('маппинг в БД: все поля перенесены без расхождений', function (): void {
    [$repo, $file, $stages] = mappingFixture();
    $repo->save($file, $stages);
    $restored = $repo->load();

    foreach ($file as $entity => $config) {
        foreach (($config['b24']['fields'] ?? []) as $name => $spec) {
            $got = $restored[$entity]['b24']['fields'][$name] ?? null;

            TestCase::assertTrue($got !== null, "поле {$entity}.{$name} потеряно");

            TestCase::assertSame(
                json_encode($spec, JSON_UNESCAPED_UNICODE),
                json_encode($got, JSON_UNESCAPED_UNICODE),
                "поле {$entity}.{$name} изменилось"
            );
        }
    }
});

TestCase::add('маппинг в БД: карты статусов совпадают', function (): void {
    [$repo, $file, $stages] = mappingFixture();
    $repo->save($file, $stages);
    $restored = $repo->loadStages();

    foreach (['b24', 'lastochka', 'lastochka_write'] as $kind) {
        TestCase::assertSame(
            json_encode($stages[$kind], JSON_UNESCAPED_UNICODE),
            json_encode($restored[$kind], JSON_UNESCAPED_UNICODE),
            "карта {$kind} изменилась"
        );
    }
});

TestCase::add('маппинг в БД: Mapper работает как с файлом', function (): void {
    [$repo, $file, $stages] = mappingFixture();
    $repo->save($file, $stages);

    $fromDb = new Mapper($repo->load());
    $fromFile = new Mapper($file);

    $readB24 = ['STAGE_ID' => 'C2:WON', 'UF_CRM_WEIGHT_KG' => '12.5', 'OPPORTUNITY' => '1000'];
    $readLc = ['status' => 'Принят', 'weight' => '3', 'amount' => '500'];

    TestCase::assertSame(
        $fromFile->toCanonical('shipment', $readB24, 'b24'),
        $fromDb->toCanonical('shipment', $readB24, 'b24')
    );

    TestCase::assertSame(
        $fromFile->toCanonical('shipment', $readLc, 'lastochka'),
        $fromDb->toCanonical('shipment', $readLc, 'lastochka')
    );

    foreach (['new', 'in_transit', 'completed'] as $status) {
        TestCase::assertSame(
            $fromFile->fromCanonical('shipment', ['status' => $status], 'lastochka'),
            $fromDb->fromCanonical('shipment', ['status' => $status], 'lastochka'),
            "запись статуса {$status} в «Ласточку»"
        );

        TestCase::assertSame(
            $fromFile->fromCanonical('shipment', ['status' => $status], 'b24'),
            $fromDb->fromCanonical('shipment', ['status' => $status], 'b24'),
            "запись статуса {$status} в B24"
        );
    }
});

TestCase::add('маппинг в БД: payment.status не получает карту статусов', function (): void {
    [$repo, $file, $stages] = mappingFixture();
    $repo->save($file, $stages);
    $restored = $repo->load();

    TestCase::assertSame('trim', $restored['payment']['b24']['fields']['status']['transform']);
});

TestCase::add('маппинг в БД: изменение поля сохраняется', function (): void {
    [$repo, $file, $stages] = mappingFixture();
    $repo->save($file, $stages);

    TestCase::assertTrue($repo->updateField('shipment', 'route', ['b24' => json_encode(['UF_CRM_NEW_ROUTE'])]));

    $restored = $repo->load();
    TestCase::assertSame('UF_CRM_NEW_ROUTE', $restored['shipment']['b24']['fields']['route']['b24']);
});

TestCase::add('маппинг в БД: изменение несуществующего поля отклоняется', function (): void {
    [$repo, $file, $stages] = mappingFixture();
    $repo->save($file, $stages);

    TestCase::assertSame(false, $repo->updateField('shipment', 'nope', ['b24' => json_encode(['X'])]));
});

TestCase::add('маппинг в БД: повторный импорт заменяет конфигурацию', function (): void {
    [$repo, $file, $stages] = mappingFixture();
    $repo->save($file, $stages);
    $repo->updateField('shipment', 'route', ['b24' => json_encode(['UF_CRM_NEW_ROUTE'])]);

    // Повторный импорт возвращает значение из файла.
    $repo->save($file, $stages);
    $restored = $repo->load();

    TestCase::assertSame('UF_CRM_ROUTE', $restored['shipment']['b24']['fields']['route']['b24']);
});

TestCase::add('маппинг в БД: статус добавляется и удаляется', function (): void {
    [$repo, $file, $stages] = mappingFixture();
    $repo->save($file, $stages);

    TestCase::assertTrue($repo->addStatus(['kind' => 'b24', 'source' => 'C2:CUSTOM', 'canonical' => 'new']));
    TestCase::assertSame(false, $repo->addStatus(['kind' => 'b24', 'source' => 'C2:CUSTOM', 'canonical' => 'new']));

    $rows = $repo->statuses('b24');
    TestCase::assertSame(true, in_array('C2:CUSTOM', array_column($rows, 'source'), true));

    $id = (int) $rows[array_search('C2:CUSTOM', array_column($rows, 'source'), true)]['id'];
    TestCase::assertTrue($repo->deleteStatus($id));
    TestCase::assertSame(false, in_array('C2:CUSTOM', array_column($repo->statuses('b24'), 'source'), true));
});
