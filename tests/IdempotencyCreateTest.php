<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Lastochka\MockApiClient;
use Firmova\LastochkaB24\Sync\AmbiguousCreateException;
use Firmova\LastochkaB24\Tests\Support\AmbiguousCreateClient;

test('Идемпотентность: CREATE в «Ласточке» выполнен, но ответ потерян — дубля нет', static function (): void {
    $mock = new MockApiClient();
    $client = new AmbiguousCreateClient($mock, 1, true);
    [$engine, $b24] = makeSyncEngine('both', 'both', $client);
    $b24->seed('counterparty', '101', b24Company());

    $result = $engine->syncFromB24('counterparty', '101');

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('created', $result['action']);
    TestCase::assertCount(1, $mock->dump()['counterparty']);

    $second = $engine->syncFromB24('counterparty', '101');
    TestCase::assertSame('skipped', $second['status']);
    TestCase::assertSame('no_changes', $second['reason']);
    TestCase::assertCount(1, $mock->dump()['counterparty']);
});

test('Идемпотентность: неоднозначный CREATE без найденной сущности уходит в ручную проверку', static function (): void {
    $mock = new MockApiClient();
    $client = new AmbiguousCreateClient($mock, 1, false);
    [$engine, $b24] = makeSyncEngine('both', 'both', $client);
    $b24->seed('counterparty', '101', b24Company());

    try {
        $engine->syncFromB24('counterparty', '101');
        TestCase::assertTrue(false, 'Ожидалось AmbiguousCreateException');
    } catch (AmbiguousCreateException $e) {
        TestCase::assertStringContains('ручная проверка', $e->getMessage());
    }

    TestCase::assertCount(0, $mock->dump()['counterparty'] ?? []);
});

test('Идемпотентность: сбой записи карты ID после CREATE не создаёт дубль при повторе', static function (): void {
    $mock = new MockApiClient();
    [$engine, $b24, , $db] = makeSyncEngine('both', 'both', $mock);
    $b24->seed('counterparty', '101', b24Company());

    $db->pdo()->exec("CREATE TRIGGER fail_map BEFORE INSERT ON entity_map BEGIN SELECT RAISE(ABORT, 'map write failed'); END");

    try {
        $engine->syncFromB24('counterparty', '101');
        TestCase::assertTrue(false, 'Ожидалось исключение записи карты');
    } catch (Throwable $e) {
        TestCase::assertStringContains('map write failed', $e->getMessage());
    } finally {
        $db->pdo()->exec('DROP TRIGGER fail_map');
    }

    TestCase::assertCount(1, $mock->dump()['counterparty']);

    // Повторная обработка: карта пуста, но сущность уже есть в «Ласточке».
    $result = $engine->syncFromB24('counterparty', '101');
    TestCase::assertSame('ok', $result['status']);
    TestCase::assertCount(1, $mock->dump()['counterparty']);
});

test('Идемпотентность: удалённая карта ID не приводит к повторному CREATE', static function (): void {
    $mock = new MockApiClient();
    [$engine, $b24, , $db] = makeSyncEngine('both', 'both', $mock);
    $b24->seed('counterparty', '101', b24Company());

    $engine->syncFromB24('counterparty', '101');
    $db->execute('DELETE FROM entity_map');

    $result = $engine->syncFromB24('counterparty', '101');

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('updated', $result['action']);
    TestCase::assertCount(1, $mock->dump()['counterparty']);
});

test('Идемпотентность: CREATE в Битрикс24 выполнен, но ответ потерян — дубля нет', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $lastochka->seed('shipment', [
        'id' => 'LO-SHP-AMB',
        'shipment_id' => 'SH-AMB',
        'number' => 'AMB/1',
        'client_id' => 'LO-COU-1',
        'client_external_id' => '101',
        'route' => 'Минск → Москва',
        'status' => 'Новый',
        'updated_at' => '2026-12-03T10:00:00Z',
    ]);

    $b24->ambiguousCreateOnce = true;

    $result = $engine->syncFromLastochka('shipment', 'LO-SHP-AMB');

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('created', $result['action']);
    TestCase::assertCount(1, $b24->dump()['shipment']);

    $second = $engine->syncFromLastochka('shipment', 'LO-SHP-AMB');
    TestCase::assertSame('skipped', $second['status']);
    TestCase::assertSame('no_changes', $second['reason']);
    TestCase::assertCount(1, $b24->dump()['shipment']);
});

test('Идемпотентность: неоднозначный CREATE в Битрикс24 без найденной сущности уходит в ручную проверку', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $lastochka->seed('shipment', [
        'id' => 'LO-SHP-AMB2',
        'shipment_id' => 'SH-AMB2',
        'number' => 'AMB2/1',
        'client_id' => 'LO-COU-1',
        'client_external_id' => '101',
        'route' => 'Минск → Москва',
        'status' => 'Новый',
    ]);

    $b24->dropAmbiguousCreate = true;

    try {
        $engine->syncFromLastochka('shipment', 'LO-SHP-AMB2');
        TestCase::assertTrue(false, 'Ожидалось AmbiguousCreateException');
    } catch (AmbiguousCreateException $e) {
        TestCase::assertStringContains('ручная проверка', $e->getMessage());
    }

    TestCase::assertCount(0, $b24->dump()['shipment'] ?? []);
});
