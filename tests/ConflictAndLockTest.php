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

test('Блокировка: renew продлевает TTL только для текущего владельца', static function (): void {
    $db = freshTestDb();
    $locks = new LockRepository($db);
    $name = LockRepository::entityName('counterparty', '101', null);

    TestCase::assertTrue($locks->acquire($name, 'owner-a', 5));
    $before = (string) $db->fetch('SELECT expires_at FROM sync_locks WHERE name = :name', ['name' => $name])['expires_at'];

    TestCase::assertTrue($locks->renew($name, 'owner-a', 120));
    $after = (string) $db->fetch('SELECT expires_at FROM sync_locks WHERE name = :name', ['name' => $name])['expires_at'];
    TestCase::assertTrue($after > $before, 'TTL должен увеличиться');

    TestCase::assertFalse($locks->renew($name, 'owner-b', 120), 'Чужой владелец не может продлить блокировку');

    $db->execute(
        'UPDATE sync_locks SET expires_at = :past WHERE name = :name',
        ['past' => \Firmova\LastochkaB24\Support\Clock::plusSeconds(-10), 'name' => $name]
    );
    TestCase::assertFalse($locks->renew($name, 'owner-a', 120), 'Просроченную блокировку не воскрешаем');
});

test('Блокировка: старый владелец не освобождает блокировку нового', static function (): void {
    $db = freshTestDb();
    $locks = new LockRepository($db);
    $name = LockRepository::entityName('counterparty', '101', null);

    TestCase::assertTrue($locks->acquire($name, 'owner-a', 5));
    $db->execute(
        'UPDATE sync_locks SET expires_at = :past WHERE name = :name',
        ['past' => \Firmova\LastochkaB24\Support\Clock::plusSeconds(-10), 'name' => $name]
    );

    TestCase::assertTrue($locks->acquire($name, 'owner-b', 60));
    $locks->release($name, 'owner-a');

    TestCase::assertTrue($locks->isLocked($name));
    $row = $db->fetch('SELECT owner FROM sync_locks WHERE name = :name', ['name' => $name]);
    TestCase::assertSame('owner-b', $row['owner']);

    $locks->release($name, 'owner-b');
    TestCase::assertFalse($locks->isLocked($name));
});

test('Блокировка: B24 и Ласточка используют одно имя для связанной сущности', static function (): void {
    $db = freshTestDb();
    $locks = new LockRepository($db);
    [$engine, $b24, $lastochka] = makeSyncEngine('both', 'both', null, $locks);

    $b24->seed('counterparty', '101', b24Company());
    $lastochka->seed('counterparty', [
        'id' => 'LO-1',
        'name' => 'ООО «Ромашка»',
        'external_id' => '101',
        'updated_at' => '2026-12-02T10:00:00Z',
    ]);

    (new \Firmova\LastochkaB24\Storage\Repository\MapRepository($db))->upsert(
        'counterparty',
        '101',
        'LO-1'
    );

    $name = LockRepository::entityName('counterparty', '101', 'LO-1');
    TestCase::assertSame('entity:counterparty:b24:101', $name);
    TestCase::assertTrue($locks->acquire($name, 'other-process', 60));

    try {
        $engine->syncFromB24('counterparty', '101');
        TestCase::assertTrue(false, 'B24-направление должно ждать единую блокировку');
    } catch (SyncException $e) {
        TestCase::assertStringContains('уже синхронизируется', $e->getMessage());
    }

    try {
        $engine->syncFromLastochka('counterparty', 'LO-1');
        TestCase::assertTrue(false, 'Lastochka-направление должно ждать ту же блокировку');
    } catch (SyncException $e) {
        TestCase::assertStringContains('уже синхронизируется', $e->getMessage());
    }

    $locks->release($name, 'other-process');
});

test('Сериализация: встречные B24→Lastochka и Lastochka→B24 не идут параллельно', static function (): void {
    $path = sys_get_temp_dir() . '/lastochka-lock-' . bin2hex(random_bytes(6)) . '.sqlite';
    $barrier = $path . '.barrier';

    $db = new \Firmova\LastochkaB24\Storage\Database('sqlite:' . $path);
    (new \Firmova\LastochkaB24\Storage\Migrator($db))->migrate(APP_ROOT . '/migrations/sqlite');
    (new \Firmova\LastochkaB24\Storage\Repository\MapRepository($db))->upsert(
        'counterparty',
        '101',
        'LO-1'
    );

    $script = __DIR__ . '/scripts/sync_entity.php';
    $first = startPhpProcess($script, ['sqlite:' . $path, 'b24', $barrier]);
    $second = startPhpProcess($script, ['sqlite:' . $path, 'lastochka', $barrier]);

    // Ждём готовности обоих процессов, затем отпускаем барьер.
    $deadline = microtime(true) + 10;

    while (microtime(true) < $deadline) {
        if (file_exists($barrier . '.b24.ready') && file_exists($barrier . '.lastochka.ready')) {
            break;
        }

        usleep(20_000);
    }

    touch($barrier);

    $results = waitPhpProcesses([$first, $second]);
    @unlink($barrier);
    @unlink($barrier . '.b24.ready');
    @unlink($barrier . '.lastochka.ready');

    $statuses = [];

    foreach ($results as $result) {
        TestCase::assertSame(0, $result['code'], 'Процесс завершился ошибкой: ' . $result['stderr']);
        $decoded = json_decode(trim($result['stdout']), true);
        TestCase::assertTrue(is_array($decoded), 'Некорректный вывод процесса: ' . $result['stdout']);
        $statuses[] = $decoded['status'];
    }

    sort($statuses);
    TestCase::assertSame(['locked', 'ok'], $statuses, 'Одна из встречных синхронизаций должна получить lock busy');

    $check = new \Firmova\LastochkaB24\Storage\Database('sqlite:' . $path);
    TestCase::assertCount(0, $check->fetchAll('SELECT * FROM sync_locks'));
    TestCase::assertCount(1, $check->fetchAll('SELECT * FROM entity_map'));

    @unlink($path);
    @unlink($path . '-wal');
    @unlink($path . '-shm');
});

test('Сериализация: занятая сущность не синхронизируется параллельно', static function (): void {
    $db = freshTestDb();
    $locks = new LockRepository($db);
    [$engine, $b24] = makeSyncEngine('both', 'both', null, $locks);
    $b24->seed('counterparty', '101', b24Company());

    $lockName = LockRepository::entityName('counterparty', '101', null);
    TestCase::assertTrue($locks->acquire($lockName, 'other-process', 60));

    try {
        $engine->syncFromB24('counterparty', '101');
        TestCase::assertTrue(false, 'Ожидалось исключение блокировки');
    } catch (SyncException $e) {
        TestCase::assertStringContains('уже синхронизируется', $e->getMessage());
    }

    $locks->release($lockName, 'other-process');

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
