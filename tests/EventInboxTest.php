<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Queue\Worker;
use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Migrator;
use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Support\Clock;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\Logger;

function inboxJobSpec(): array
{
    return [
        'type' => 'b24.entity.sync',
        'payload' => [
            'entity_type' => 'counterparty',
            'entity_id' => '1',
            'action' => 'update',
            'correlation_id' => 'inbox-test',
        ],
    ];
}

test('Inbox: событие и задача создаются атомарно, статус queued', static function (): void {
    $db = freshTestDb();
    $events = new EventRepository($db, new JobRepository($db));

    $result = $events->accept(
        'b24',
        'b24:event:1',
        'ONCRMCOMPANYUPDATE',
        'counterparty',
        '1',
        ['auth' => ['application_token' => 'x']],
        inboxJobSpec()
    );

    TestCase::assertSame('accepted', $result['status']);
    TestCase::assertNotNull($result['job_id']);

    $event = $db->fetch('SELECT * FROM events WHERE id = :id', ['id' => $result['event_id']]);
    TestCase::assertSame('queued', $event['status']);
    TestCase::assertNull($event['processed_at']);

    $jobs = $db->fetchAll('SELECT * FROM jobs');
    TestCase::assertCount(1, $jobs);
    TestCase::assertSame($result['job_id'], (int) $jobs[0]['id']);
    TestCase::assertSame((int) $result['event_id'], (int) $jobs[0]['event_id']);
});

test('Inbox: application_token не сохраняется в payload события', static function (): void {
    $db = freshTestDb();
    $events = new EventRepository($db, new JobRepository($db));

    $events->accept(
        'b24',
        'b24:secret:1',
        'ONCRMCOMPANYUPDATE',
        'counterparty',
        '1',
        [
            'auth' => [
                'application_token' => 'super-secret-token',
                'domain' => 'portal.bitrix24.ru',
                'member_id' => 'member-1',
            ],
            'data' => ['FIELDS' => ['ID' => '1']],
        ],
        inboxJobSpec()
    );

    $row = $db->fetch('SELECT payload FROM events WHERE event_key = :key', ['key' => 'b24:secret:1']);
    TestCase::assertNotNull($row);
    TestCase::assertFalse(str_contains((string) $row['payload'], 'super-secret-token'));
    TestCase::assertTrue(str_contains((string) $row['payload'], 'portal.bitrix24.ru'));
});

test('Inbox: повторная доставка не создаёт вторую задачу', static function (): void {
    $db = freshTestDb();
    $events = new EventRepository($db, new JobRepository($db));

    $first = $events->accept('b24', 'b24:event:2', 'ONCRMCOMPANYUPDATE', 'counterparty', '1', [], inboxJobSpec());
    $second = $events->accept('b24', 'b24:event:2', 'ONCRMCOMPANYUPDATE', 'counterparty', '1', [], inboxJobSpec());

    TestCase::assertSame('accepted', $first['status']);
    TestCase::assertSame('duplicate', $second['status']);
    TestCase::assertCount(1, $db->fetchAll('SELECT * FROM jobs'));
    TestCase::assertCount(1, $db->fetchAll('SELECT * FROM events'));
});

test('Inbox: потерянная задача восстанавливается при повторной доставке', static function (): void {
    $db = freshTestDb();
    $events = new EventRepository($db, new JobRepository($db));

    $first = $events->accept('b24', 'b24:event:3', 'ONCRMCOMPANYUPDATE', 'counterparty', '1', [], inboxJobSpec());

    // Имитируем потерю задачи (например, сбой старой неатомарной записи).
    $db->execute('DELETE FROM jobs WHERE id = :id', ['id' => $first['job_id']]);

    $second = $events->accept('b24', 'b24:event:3', 'ONCRMCOMPANYUPDATE', 'counterparty', '1', [], inboxJobSpec());

    TestCase::assertSame('recovered', $second['status']);
    TestCase::assertCount(1, $db->fetchAll('SELECT * FROM jobs'));

    $third = $events->accept('b24', 'b24:event:3', 'ONCRMCOMPANYUPDATE', 'counterparty', '1', [], inboxJobSpec());
    TestCase::assertSame('duplicate', $third['status']);
    TestCase::assertCount(1, $db->fetchAll('SELECT * FROM jobs'));
});

test('Inbox: ошибка создания задачи откатывает запись события', static function (): void {
    $db = freshTestDb();
    $events = new EventRepository($db, new JobRepository($db));

    $db->pdo()->exec("CREATE TRIGGER fail_jobs BEFORE INSERT ON jobs BEGIN SELECT RAISE(ABORT, 'job insert failed'); END");

    try {
        $events->accept('b24', 'b24:event:4', 'ONCRMCOMPANYUPDATE', 'counterparty', '1', [], inboxJobSpec());
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (Throwable $e) {
        TestCase::assertStringContains('job insert failed', $e->getMessage());
    } finally {
        $db->pdo()->exec('DROP TRIGGER fail_jobs');
    }

    TestCase::assertCount(0, $db->fetchAll('SELECT * FROM events'));
    TestCase::assertCount(0, $db->fetchAll('SELECT * FROM jobs'));
});

test('Inbox: recovery находит событие без задачи и не дублирует при повторе', static function (): void {
    $db = freshTestDb();
    $events = new EventRepository($db, new JobRepository($db));

    $events->store('b24', 'b24:event:5', 'ONCRMCOMPANYUPDATE', 'counterparty', '1', []);
    TestCase::assertSame(1, $events->countWithoutJobs());

    $result = $events->accept('b24', 'b24:event:5', 'ONCRMCOMPANYUPDATE', 'counterparty', '1', [], inboxJobSpec());
    TestCase::assertSame('recovered', $result['status']);
    TestCase::assertSame(0, $events->countWithoutJobs());

    $again = $events->accept('b24', 'b24:event:5', 'ONCRMCOMPANYUPDATE', 'counterparty', '1', [], inboxJobSpec());
    TestCase::assertSame('duplicate', $again['status']);
    TestCase::assertCount(1, $db->fetchAll('SELECT * FROM jobs'));
});

test('Inbox: старая задача без event_id, но с dedupe_key не считается потерянной', static function (): void {
    $db = freshTestDb();
    $events = new EventRepository($db, new JobRepository($db));

    $eventId = $events->store('b24', 'b24:legacy:1', 'ONCRMCOMPANYUPDATE', 'counterparty', '1', []);
    TestCase::assertNotNull($eventId);

    $db->insert('jobs', [
        'queue' => 'default',
        'job_type' => 'b24.entity.sync',
        'payload' => '{}',
        'status' => 'pending',
        'attempts' => 0,
        'max_attempts' => 8,
        'available_at' => Clock::now(),
        'dedupe_key' => 'event:b24:legacy:1',
        'created_at' => Clock::now(),
        'updated_at' => Clock::now(),
    ]);

    TestCase::assertSame(0, $events->countWithoutJobs());
    TestCase::assertCount(0, $events->findWithoutJobs());
});

test('Inbox: worker отмечает событие processed только после успешной задачи', static function (): void {
    [$engine, $b24, , $db] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $jobs = new JobRepository($db);
    $events = new EventRepository($db, $jobs);
    $job = $engine->planB24Event([
        'entity_type' => 'counterparty',
        'entity_id' => '101',
        'action' => 'update',
    ]);
    TestCase::assertNotNull($job);

    $accepted = $events->accept(
        'b24',
        'b24:event:worker',
        'ONCRMCOMPANYUPDATE',
        'counterparty',
        '101',
        [],
        $job
    );

    $event = $db->fetch('SELECT * FROM events WHERE id = :id', ['id' => $accepted['event_id']]);
    TestCase::assertSame('queued', $event['status']);

    $worker = new Worker(
        $jobs,
        new IdempotencyRepository($db),
        $engine,
        new Config(['sync' => ['retention_days' => 14], 'queue' => ['lease_seconds' => 900]]),
        new Logger('test', null, 'error'),
        null,
        $events
    );

    $stats = $worker->runOnce(1);
    TestCase::assertSame(1, $stats['done']);

    $event = $db->fetch('SELECT * FROM events WHERE id = :id', ['id' => $accepted['event_id']]);
    TestCase::assertSame('processed', $event['status']);
    TestCase::assertNotNull($event['processed_at']);
});

test('Inbox: сбой между complete и markEventProcessed восстанавливается воркером', static function (): void {
    [$engine, $b24, , $db] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $jobs = new JobRepository($db);
    $events = new EventRepository($db, $jobs);
    $job = $engine->planB24Event([
        'entity_type' => 'counterparty',
        'entity_id' => '101',
        'action' => 'update',
    ]);
    TestCase::assertNotNull($job);

    $accepted = $events->accept(
        'b24',
        'b24:event:crash-after-complete',
        'ONCRMCOMPANYUPDATE',
        'counterparty',
        '101',
        [],
        $job
    );

    $reserved = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($reserved);
    TestCase::assertTrue($jobs->complete(
        (int) $reserved['id'],
        'worker-1',
        (string) $reserved['lease_token']
    ));

    // Имитируем аварийное завершение сразу после complete(), до
    // markEventProcessed(): задача done, событие всё ещё queued.
    $event = $db->fetch('SELECT * FROM events WHERE id = :id', ['id' => $accepted['event_id']]);
    TestCase::assertSame('queued', $event['status']);
    TestCase::assertSame('done', $db->fetch('SELECT status FROM jobs WHERE id = :id', ['id' => $accepted['job_id']])['status']);

    // Необработанное событие нельзя удалять даже при очистке.
    $db->execute(
        'UPDATE events SET received_at = :old WHERE id = :id',
        ['old' => Clock::plusSeconds(-90 * 86400), 'id' => $accepted['event_id']]
    );
    TestCase::assertSame(0, $events->purgeProcessed(30));

    $worker = new Worker(
        $jobs,
        new IdempotencyRepository($db),
        $engine,
        new Config(['sync' => ['retention_days' => 14], 'queue' => ['lease_seconds' => 900]]),
        new Logger('test', null, 'error'),
        null,
        $events
    );

    $worker->runOnce(1);

    $event = $db->fetch('SELECT * FROM events WHERE id = :id', ['id' => $accepted['event_id']]);
    TestCase::assertSame('processed', $event['status']);
    TestCase::assertNotNull($event['processed_at']);
    TestCase::assertCount(1, $db->fetchAll('SELECT * FROM jobs'));
});

test('Inbox: неоднозначный CREATE переводит задачу в DLQ, событие в failed', static function (): void {
    $mock = new \Firmova\LastochkaB24\Lastochka\MockApiClient();
    $client = new \Firmova\LastochkaB24\Tests\Support\AmbiguousCreateClient($mock, 1, false);
    [$engine, $b24, , $db] = makeSyncEngine('both', 'both', $client);
    $b24->seed('counterparty', '101', b24Company());

    $jobs = new JobRepository($db);
    $events = new EventRepository($db, $jobs);
    $job = $engine->planB24Event([
        'entity_type' => 'counterparty',
        'entity_id' => '101',
        'action' => 'update',
    ]);
    TestCase::assertNotNull($job);

    $accepted = $events->accept(
        'b24',
        'b24:event:ambiguous',
        'ONCRMCOMPANYUPDATE',
        'counterparty',
        '101',
        [],
        $job
    );

    $worker = new Worker(
        $jobs,
        new IdempotencyRepository($db),
        $engine,
        new Config([
            'sync' => ['retention_days' => 14, 'retry_ambiguous_create' => false],
            'queue' => ['lease_seconds' => 900],
        ]),
        new Logger('test', null, 'error'),
        null,
        $events
    );

    $stats = $worker->runOnce(1);
    TestCase::assertSame(1, $stats['dead']);

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $accepted['job_id']]);
    TestCase::assertSame('dead', $row['status']);
    TestCase::assertStringContains('ручная проверка', (string) $row['last_error']);

    $event = $db->fetch('SELECT * FROM events WHERE id = :id', ['id' => $accepted['event_id']]);
    TestCase::assertSame('failed', $event['status']);
});

test('Inbox: очистка удаляет только завершённые события', static function (): void {
    $db = freshTestDb();
    $events = new EventRepository($db, new JobRepository($db));

    $old = Clock::plusSeconds(-90 * 86400);
    $db->insert('events', [
        'source' => 'b24',
        'event_key' => 'old-processed',
        'event_type' => 'ONCRMCOMPANYUPDATE',
        'entity_type' => 'counterparty',
        'entity_id' => '1',
        'payload' => '{}',
        'status' => 'processed',
        'received_at' => $old,
        'processed_at' => $old,
    ]);
    $db->insert('events', [
        'source' => 'b24',
        'event_key' => 'old-queued',
        'event_type' => 'ONCRMCOMPANYUPDATE',
        'entity_type' => 'counterparty',
        'entity_id' => '2',
        'payload' => '{}',
        'status' => 'queued',
        'received_at' => $old,
    ]);

    $purged = $events->purgeProcessed(30);
    TestCase::assertSame(1, $purged);

    $remaining = $db->fetchAll('SELECT event_key FROM events');
    TestCase::assertCount(1, $remaining);
    TestCase::assertSame('old-queued', $remaining[0]['event_key']);
});

test('Inbox: два одновременных одинаковых вебхука создают одну задачу', static function (): void {
    $path = sys_get_temp_dir() . '/lastochka-inbox-' . bin2hex(random_bytes(6)) . '.sqlite';
    $barrier = $path . '.barrier';

    $db = new Database('sqlite:' . $path);
    (new Migrator($db))->migrate(APP_ROOT . '/migrations/sqlite');

    $script = __DIR__ . '/scripts/accept_event.php';
    $first = startPhpProcess($script, ['sqlite:' . $path, 'b24:concurrent:1', $barrier]);
    $second = startPhpProcess($script, ['sqlite:' . $path, 'b24:concurrent:1', $barrier]);

    usleep(100_000);
    touch($barrier);

    $results = waitPhpProcesses([$first, $second]);
    @unlink($barrier);

    $statuses = [];

    foreach ($results as $result) {
        TestCase::assertSame(0, $result['code'], 'Процесс завершился ошибкой: ' . $result['stderr']);
        $decoded = json_decode(trim($result['stdout']), true);
        TestCase::assertTrue(is_array($decoded), 'Некорректный вывод процесса: ' . $result['stdout']);
        $statuses[] = $decoded['status'];
    }

    sort($statuses);
    TestCase::assertSame(['accepted', 'duplicate'], $statuses);

    $check = new Database('sqlite:' . $path);
    TestCase::assertCount(1, $check->fetchAll('SELECT * FROM events'));
    TestCase::assertCount(1, $check->fetchAll('SELECT * FROM jobs'));

    @unlink($path);
    @unlink($path . '-wal');
    @unlink($path . '-shm');
});

test('Inbox: два процесса не захватывают одну задачу одновременно', static function (): void {
    $path = sys_get_temp_dir() . '/lastochka-reserve-' . bin2hex(random_bytes(6)) . '.sqlite';
    $barrier = $path . '.barrier';

    $db = new Database('sqlite:' . $path);
    (new Migrator($db))->migrate(APP_ROOT . '/migrations/sqlite');
    (new JobRepository($db))->push('b24.entity.sync', ['entity_type' => 'counterparty', 'entity_id' => '1']);

    $script = __DIR__ . '/scripts/reserve_job.php';
    $first = startPhpProcess($script, ['sqlite:' . $path, 'worker-a', $barrier]);
    $second = startPhpProcess($script, ['sqlite:' . $path, 'worker-b', $barrier]);

    usleep(100_000);
    touch($barrier);

    $results = waitPhpProcesses([$first, $second]);
    @unlink($barrier);

    $jobIds = [];

    foreach ($results as $result) {
        TestCase::assertSame(0, $result['code'], 'Процесс завершился ошибкой: ' . $result['stderr']);
        $decoded = json_decode(trim($result['stdout']), true);
        TestCase::assertTrue(is_array($decoded), 'Некорректный вывод процесса: ' . $result['stdout']);
        $jobIds[] = $decoded['job_id'];
    }

    $acquired = array_values(array_filter($jobIds, static fn ($id): bool => $id !== null));
    TestCase::assertCount(1, $acquired, 'Задачу должен захватить ровно один процесс');

    $check = new Database('sqlite:' . $path);
    $row = $check->fetch('SELECT * FROM jobs');
    TestCase::assertSame('running', $row['status']);
    TestCase::assertSame(1, (int) $row['attempts']);

    @unlink($path);
    @unlink($path . '-wal');
    @unlink($path . '-shm');
});
