<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Support\Clock;

function reconEvent(Database $db, string $key): int
{
    return $db->insert('events', [
        'source' => 'b24',
        'event_key' => $key,
        'event_type' => 'ONCRMCOMPANYUPDATE',
        'entity_type' => 'counterparty',
        'entity_id' => '1',
        'payload' => '{}',
        'status' => 'queued',
        'received_at' => Clock::now(),
    ]);
}

function reconJob(
    Database $db,
    int $eventId,
    string $suffix,
    string $status,
    ?string $dedupeKey = null
): int {
    $now = Clock::now();
    $terminal = in_array($status, ['done', 'dead'], true);

    return $db->insert('jobs', [
        'queue' => 'default',
        'job_type' => 'test.job',
        'payload' => '{}',
        'status' => $status,
        'attempts' => 1,
        'max_attempts' => 8,
        'available_at' => $now,
        'finished_at' => $terminal ? $now : null,
        'dedupe_key' => $dedupeKey ?? ('recon:' . $eventId . ':' . $suffix),
        'event_id' => $eventId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
}

function reconRepository(Database $db): EventRepository
{
    return new EventRepository($db, new JobRepository($db));
}

test('Reconciliation: одна done-задача переводит событие в processed', static function (): void {
    $db = freshTestDb();
    $events = reconRepository($db);
    $eventId = reconEvent($db, 'recon:one-done');
    reconJob($db, $eventId, 'done', 'done');

    $result = $events->reconcileJobStatuses();

    TestCase::assertSame(1, $result['processed']);
    TestCase::assertSame(0, $result['failed']);

    $event = $db->fetch('SELECT * FROM events WHERE id = :id', ['id' => $eventId]);
    TestCase::assertSame('processed', $event['status']);
    TestCase::assertNotNull($event['processed_at']);
    TestCase::assertNull($event['error']);
});

test('Reconciliation: одна dead-задача переводит событие в failed', static function (): void {
    $db = freshTestDb();
    $events = reconRepository($db);
    $eventId = reconEvent($db, 'recon:one-dead');
    reconJob($db, $eventId, 'dead', 'dead');

    $result = $events->reconcileJobStatuses();

    TestCase::assertSame(0, $result['processed']);
    TestCase::assertSame(1, $result['failed']);

    $event = $db->fetch('SELECT * FROM events WHERE id = :id', ['id' => $eventId]);
    TestCase::assertSame('failed', $event['status']);
    TestCase::assertSame('job is dead', $event['error']);
});

test('Reconciliation: несколько done-задач дают processed', static function (): void {
    $db = freshTestDb();
    $events = reconRepository($db);
    $eventId = reconEvent($db, 'recon:many-done');
    reconJob($db, $eventId, 'done-1', 'done');
    reconJob($db, $eventId, 'done-2', 'done');

    $result = $events->reconcileJobStatuses();

    TestCase::assertSame(1, $result['processed']);
    TestCase::assertSame('processed', $db->fetch('SELECT status FROM events WHERE id = :id', ['id' => $eventId])['status']);
});

test('Reconciliation: done + dead без активных задач дают failed', static function (): void {
    $db = freshTestDb();
    $events = reconRepository($db);
    $eventId = reconEvent($db, 'recon:done-dead');
    reconJob($db, $eventId, 'done', 'done');
    reconJob($db, $eventId, 'dead', 'dead');

    $result = $events->reconcileJobStatuses();

    TestCase::assertSame(0, $result['processed']);
    TestCase::assertSame(1, $result['failed']);
    TestCase::assertSame('failed', $db->fetch('SELECT status FROM events WHERE id = :id', ['id' => $eventId])['status']);
});

test('Reconciliation: done + активная задача оставляют событие queued', static function (): void {
    $db = freshTestDb();
    $events = reconRepository($db);
    $eventId = reconEvent($db, 'recon:done-active');
    reconJob($db, $eventId, 'done', 'done');
    $activeJobId = reconJob($db, $eventId, 'active', 'pending');

    $result = $events->reconcileJobStatuses();

    TestCase::assertSame(0, $result['processed']);
    TestCase::assertSame(0, $result['failed']);
    TestCase::assertSame('queued', $db->fetch('SELECT status FROM events WHERE id = :id', ['id' => $eventId])['status']);

    // Смена статуса задачи между запусками: активная задача завершилась.
    $db->execute(
        'UPDATE jobs SET status = :status, finished_at = :finished_at WHERE id = :id',
        ['status' => 'done', 'finished_at' => Clock::now(), 'id' => $activeJobId]
    );

    $result = $events->reconcileJobStatuses();

    TestCase::assertSame(1, $result['processed']);
    TestCase::assertSame('processed', $db->fetch('SELECT status FROM events WHERE id = :id', ['id' => $eventId])['status']);
});

test('Reconciliation: несколько задач с разными статусами не дают случайный результат', static function (): void {
    $db = freshTestDb();
    $events = reconRepository($db);
    $eventId = reconEvent($db, 'recon:mixed');
    reconJob($db, $eventId, 'done', 'done');
    reconJob($db, $eventId, 'dead', 'dead');
    $runningId = reconJob($db, $eventId, 'running', 'running');

    $result = $events->reconcileJobStatuses();

    TestCase::assertSame(0, $result['processed']);
    TestCase::assertSame(0, $result['failed']);
    TestCase::assertSame('queued', $db->fetch('SELECT status FROM events WHERE id = :id', ['id' => $eventId])['status']);

    $db->execute(
        'UPDATE jobs SET status = :status, finished_at = :finished_at WHERE id = :id',
        ['status' => 'done', 'finished_at' => Clock::now(), 'id' => $runningId]
    );

    $result = $events->reconcileJobStatuses();

    TestCase::assertSame(0, $result['processed']);
    TestCase::assertSame(1, $result['failed']);
    TestCase::assertSame('failed', $db->fetch('SELECT status FROM events WHERE id = :id', ['id' => $eventId])['status']);
});

test('Reconciliation: событие без задачи не становится терминальным', static function (): void {
    $db = freshTestDb();
    $events = reconRepository($db);
    $eventId = reconEvent($db, 'recon:no-job');

    $result = $events->reconcileJobStatuses();

    TestCase::assertSame(0, $result['processed']);
    TestCase::assertSame(0, $result['failed']);
    TestCase::assertSame('queued', $db->fetch('SELECT status FROM events WHERE id = :id', ['id' => $eventId])['status']);
});

test('Reconciliation: задача, связанная только по dedupe_key, учитывается', static function (): void {
    $db = freshTestDb();
    $events = reconRepository($db);
    $eventId = reconEvent($db, 'recon:dedupe-only');
    $db->insert('jobs', [
        'queue' => 'default',
        'job_type' => 'test.job',
        'payload' => '{}',
        'status' => 'done',
        'attempts' => 1,
        'max_attempts' => 8,
        'available_at' => Clock::now(),
        'finished_at' => Clock::now(),
        'dedupe_key' => 'event:recon:dedupe-only',
        'created_at' => Clock::now(),
        'updated_at' => Clock::now(),
    ]);

    $result = $events->reconcileJobStatuses();

    TestCase::assertSame(1, $result['processed']);
    TestCase::assertSame('processed', $db->fetch('SELECT status FROM events WHERE id = :id', ['id' => $eventId])['status']);
});

test('Reconciliation: повторный запуск идемпотентен', static function (): void {
    $db = freshTestDb();
    $events = reconRepository($db);
    $eventId = reconEvent($db, 'recon:idempotent');
    reconJob($db, $eventId, 'done', 'done');

    TestCase::assertSame(1, $events->reconcileJobStatuses()['processed']);
    $first = $db->fetch('SELECT * FROM events WHERE id = :id', ['id' => $eventId]);

    $second = $events->reconcileJobStatuses();

    TestCase::assertSame(0, $second['processed']);
    TestCase::assertSame(0, $second['failed']);

    $after = $db->fetch('SELECT * FROM events WHERE id = :id', ['id' => $eventId]);
    TestCase::assertSame($first['status'], $after['status']);
    TestCase::assertSame($first['processed_at'], $after['processed_at']);
});
