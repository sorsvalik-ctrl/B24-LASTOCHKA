<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Storage\Repository\ConflictLogRepository;
use Firmova\LastochkaB24\Storage\Repository\LockRepository;
use Firmova\LastochkaB24\Sync\ConflictResolver;
use Firmova\LastochkaB24\Sync\SyncException;

test('Конфликты: владелец поля имеет приоритет над newest_wins', static function (): void {
    $resolver = new ConflictResolver([
        'counterparty' => [
            'strategy' => 'newest_wins',
            'field_owners' => ['inn' => 'b24'],
        ],
    ]);

    $result = $resolver->resolveWithReport(
        'counterparty',
        ['name' => 'Новое', 'inn' => '111', 'updatedAt' => '2026-12-09T10:00:10Z'],
        ['name' => 'Старое', 'inn' => '222', 'updatedAt' => '2026-12-09T10:00:00Z'],
        'b24'
    );

    TestCase::assertSame('111', $result['data']['inn']);
    TestCase::assertSame('Новое', $result['data']['name']);

    $reasons = array_column($result['conflicts'], 'reason', 'field');
    TestCase::assertSame('field_owner', $reasons['inn'] ?? null);
});

test('Конфликты: чужой владелец поля не перезаписывается', static function (): void {
    $resolver = new ConflictResolver([
        'shipment' => [
            'strategy' => 'newest_wins',
            'field_owners' => ['status' => 'lastochka'],
        ],
    ]);

    $result = $resolver->resolveWithReport(
        'shipment',
        ['status' => 'new', 'updatedAt' => '2026-12-09T10:00:10Z'],
        ['status' => 'in_transit', 'updatedAt' => '2026-12-09T10:00:00Z'],
        'b24'
    );

    TestCase::assertSame('in_transit', $result['data']['status']);
    TestCase::assertSame('existing', $result['conflicts'][0]['winner']);
    TestCase::assertSame('field_owner_other', $result['conflicts'][0]['reason']);
});

test('Конфликты: устаревшее событие не затирает более новое значение', static function (): void {
    $resolver = new ConflictResolver(['counterparty' => ['strategy' => 'newest_wins']]);

    $result = $resolver->resolveWithReport(
        'counterparty',
        ['name' => 'Устаревшее', 'updatedAt' => '2026-12-09T09:00:00Z'],
        ['name' => 'Актуальное', 'updatedAt' => '2026-12-09T10:00:00Z'],
        'lastochka'
    );

    TestCase::assertSame('Актуальное', $result['data']['name']);
    TestCase::assertSame('older', $result['conflicts'][0]['reason']);
});

test('Конфликты: при равных метках времени побеждает источник события', static function (): void {
    $resolver = new ConflictResolver(['counterparty' => ['strategy' => 'newest_wins']]);

    $result = $resolver->resolveWithReport(
        'counterparty',
        ['name' => 'Из события', 'updatedAt' => '2026-12-09T10:00:00Z'],
        ['name' => 'Из проекции', 'updatedAt' => '2026-12-09T10:00:00Z'],
        'b24'
    );

    TestCase::assertSame('Из события', $result['data']['name']);
    TestCase::assertSame('tie_source_wins', $result['conflicts'][0]['reason']);
});

test('Конфликты: журнал маскирует значения и сохраняет provenance', static function (): void {
    $db = freshTestDb();
    $log = new ConflictLogRepository($db);

    $log->add(
        'corr-1',
        'counterparty',
        '101',
        'LO-1',
        'inn',
        '7701234567',
        '7700000000',
        'incoming',
        'field_owner',
        'b24'
    );

    $rows = $log->recent(10);
    TestCase::assertCount(1, $rows);
    TestCase::assertSame('b24', $rows[0]['source']);
    TestCase::assertSame('incoming', $rows[0]['winner']);
    TestCase::assertSame('corr-1', $rows[0]['correlation_id']);
    TestCase::assertFalse(str_contains((string) $rows[0]['incoming_value'], '7701234567'));
});

test('Блокировка: повторный захват невозможен, release освобождает', static function (): void {
    $db = freshTestDb();
    $locks = new LockRepository($db);

    TestCase::assertTrue($locks->acquire('counterparty:101', 'owner-a', 60));
    TestCase::assertFalse($locks->acquire('counterparty:101', 'owner-b', 60));
    TestCase::assertTrue($locks->isLocked('counterparty:101'));

    $locks->release('counterparty:101', 'owner-a');
    TestCase::assertFalse($locks->isLocked('counterparty:101'));
    TestCase::assertTrue($locks->acquire('counterparty:101', 'owner-b', 60));
});

test('Блокировка: просроченную блокировку можно перехватить', static function (): void {
    $db = freshTestDb();
    $locks = new LockRepository($db);

    TestCase::assertTrue($locks->acquire('counterparty:101', 'owner-a', 60));
    $db->execute(
        'UPDATE sync_locks SET expires_at = :past WHERE name = :name',
        ['past' => \Firmova\LastochkaB24\Support\Clock::plusSeconds(-10), 'name' => 'counterparty:101']
    );

    TestCase::assertTrue($locks->acquire('counterparty:101', 'owner-b', 60));
});

test('Сериализация: занятая сущность не синхронизируется параллельно', static function (): void {
    $db = freshTestDb();
    $locks = new LockRepository($db);
    [$engine, $b24] = makeSyncEngine('both', 'both', null, $locks);
    $b24->seed('counterparty', '101', b24Company());

    TestCase::assertTrue($locks->acquire('b24:counterparty:101', 'other-process', 60));

    try {
        $engine->syncFromB24('counterparty', '101');
        TestCase::assertTrue(false, 'Ожидалось исключение блокировки');
    } catch (SyncException $e) {
        TestCase::assertStringContains('уже синхронизируется', $e->getMessage());
    }

    $locks->release('b24:counterparty:101', 'other-process');

    $result = $engine->syncFromB24('counterparty', '101');
    TestCase::assertSame('ok', $result['status']);
});

test('Сериализация: конфликт записывается в журнал при синхронизации', static function (): void {
    $db = freshTestDb();
    $conflictLog = new ConflictLogRepository($db);
    [$engine, $b24] = makeSyncEngine('both', 'both', null, null, $conflictLog);
    $b24->seed('counterparty', '101', b24Company());

    $engine->syncFromB24('counterparty', '101');

    $b24->update('counterparty', '101', ['UF_CRM_INN' => '7709999999']);
    $result = $engine->syncFromB24('counterparty', '101');

    TestCase::assertSame('updated', $result['action']);
    TestCase::assertSame(1, $conflictLog->count());
    $rows = $conflictLog->recent(1);
    TestCase::assertSame('inn', $rows[0]['field']);
    TestCase::assertSame('b24', $rows[0]['source']);
});
