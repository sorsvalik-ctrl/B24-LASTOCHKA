<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Queue\Worker;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Support\Clock;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\Logger;

test('Очередь: reserve ставит lease и worker_id', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);

    TestCase::assertNotNull($job);
    TestCase::assertSame($id, (int) $job['id']);
    TestCase::assertSame('worker-1', $job['locked_by']);
    TestCase::assertNotNull($job['locked_until']);
    TestCase::assertNotNull($job['heartbeat_at']);
    TestCase::assertNull($jobs->reserve('default', 'worker-2', 60));
});

test('Очередь: просроченный lease возвращает задачу в pending', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $jobs->reserve('default', 'worker-1', 60);

    $db->execute(
        'UPDATE jobs SET locked_until = :past WHERE id = :id',
        ['past' => Clock::plusSeconds(-10), 'id' => $id]
    );

    $result = $jobs->reclaimExpired();

    TestCase::assertSame(1, $result['requeued']);
    TestCase::assertSame(0, $result['dead']);

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('pending', $row['status']);
    TestCase::assertNull($row['locked_by']);
    TestCase::assertNull($row['locked_until']);
});

test('Очередь: просроченный lease при исчерпании попыток уходит в dead', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', [], null, 1);
    $jobs->reserve('default', 'worker-1', 60);

    $db->execute(
        'UPDATE jobs SET locked_until = :past WHERE id = :id',
        ['past' => Clock::plusSeconds(-10), 'id' => $id]
    );

    $result = $jobs->reclaimExpired();

    TestCase::assertSame(0, $result['requeued']);
    TestCase::assertSame(1, $result['dead']);

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('dead', $row['status']);
    TestCase::assertSame('lease expired', $row['last_error']);
});

test('Очередь: старый воркер не может завершить перехваченную задачу', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $db->execute(
        'UPDATE jobs SET locked_until = :past WHERE id = :id',
        ['past' => Clock::plusSeconds(-10), 'id' => $id]
    );

    $jobs->reclaimExpired();

    TestCase::assertFalse($jobs->complete($id, 'worker-1', (string) $job['lease_token']));
    TestCase::assertSame('stale', $jobs->fail($id, 'поздняя ошибка', null, 'worker-1', (string) $job['lease_token']));

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('pending', $row['status']);
});

test('Очередь: fail не меняет задачу после истечения lease до reclaim', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $db->execute(
        'UPDATE jobs SET locked_until = :past WHERE id = :id',
        ['past' => Clock::plusSeconds(-5), 'id' => $id]
    );

    // reclaimExpired() ещё не вызывался: задача всё ещё running, но lease
    // уже истёк. Старый воркер не должен её менять.
    $status = $jobs->fail($id, 'поздняя ошибка', null, 'worker-1', (string) $job['lease_token']);

    TestCase::assertSame('stale', $status);

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertSame('worker-1', $row['locked_by']);
    TestCase::assertSame((string) $job['lease_token'], $row['lease_token']);
    TestCase::assertNull($row['last_error']);
});

test('Очередь: kill не меняет задачу после истечения lease до reclaim', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $db->execute(
        'UPDATE jobs SET locked_until = :past WHERE id = :id',
        ['past' => Clock::plusSeconds(-5), 'id' => $id]
    );

    $killed = $jobs->kill($id, 'неоднозначный CREATE', 'worker-1', (string) $job['lease_token']);

    TestCase::assertFalse($killed);

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertSame('worker-1', $row['locked_by']);
    TestCase::assertSame((string) $job['lease_token'], $row['lease_token']);
    TestCase::assertNull($row['last_error']);
});

test('Очередь: NULL locked_until не продлевается heartbeat', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $db->execute('UPDATE jobs SET locked_until = NULL WHERE id = :id', ['id' => $id]);
    $before = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);

    TestCase::assertFalse($jobs->heartbeat($id, 'worker-1', 60, (string) $job['lease_token']));

    $after = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame($before['status'], $after['status']);
    TestCase::assertSame($before['heartbeat_at'], $after['heartbeat_at']);
    TestCase::assertNull($after['locked_until']);
});

test('Очередь: NULL locked_until не завершает задачу', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $db->execute('UPDATE jobs SET locked_until = NULL WHERE id = :id', ['id' => $id]);

    TestCase::assertFalse($jobs->complete($id, 'worker-1', (string) $job['lease_token']));

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertNull($row['locked_until']);
    TestCase::assertNull($row['finished_at']);
});

test('Очередь: NULL locked_until не переводит задачу в pending через fail', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $db->execute('UPDATE jobs SET locked_until = NULL WHERE id = :id', ['id' => $id]);

    TestCase::assertSame(
        'stale',
        $jobs->fail($id, 'поздняя ошибка', null, 'worker-1', (string) $job['lease_token'])
    );

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertNull($row['locked_until']);
    TestCase::assertNull($row['last_error']);
});

test('Очередь: NULL locked_until не переводит задачу в dead через kill', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $db->execute('UPDATE jobs SET locked_until = NULL WHERE id = :id', ['id' => $id]);

    TestCase::assertFalse(
        $jobs->kill($id, 'неоднозначный CREATE', 'worker-1', (string) $job['lease_token'])
    );

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertNull($row['locked_until']);
    TestCase::assertNull($row['last_error']);
});

test('Очередь: kill с действующим lease переводит задачу в dead', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    TestCase::assertTrue($jobs->kill($id, 'DLQ', 'worker-1', (string) $job['lease_token']));

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('dead', $row['status']);
    TestCase::assertSame('DLQ', $row['last_error']);
    TestCase::assertNull($row['locked_by']);
    TestCase::assertNull($row['lease_token']);
});

test('Очередь: kill отклоняется для чужого worker_id и lease_token', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    TestCase::assertFalse($jobs->kill($id, 'DLQ', 'worker-2', (string) $job['lease_token']));
    TestCase::assertFalse($jobs->kill($id, 'DLQ', 'worker-1', 'wrong-token'));

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertSame('worker-1', $row['locked_by']);
    TestCase::assertSame((string) $job['lease_token'], $row['lease_token']);
});

test('Очередь: complete отклоняется для чужого worker_id и lease_token', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    TestCase::assertFalse($jobs->complete($id, 'worker-2', (string) $job['lease_token']));
    TestCase::assertFalse($jobs->complete($id, 'worker-1', 'wrong-token'));

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertSame('worker-1', $row['locked_by']);
    TestCase::assertSame((string) $job['lease_token'], $row['lease_token']);
});

test('Очередь: fail отклоняется для чужого worker_id и lease_token', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    TestCase::assertSame(
        'stale',
        $jobs->fail($id, 'ошибка', null, 'worker-2', (string) $job['lease_token'])
    );
    TestCase::assertSame(
        'stale',
        $jobs->fail($id, 'ошибка', null, 'worker-1', 'wrong-token')
    );

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertSame('worker-1', $row['locked_by']);
    TestCase::assertSame((string) $job['lease_token'], $row['lease_token']);
});

test('Очередь: heartbeat отклоняется для чужого worker_id', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    TestCase::assertFalse($jobs->heartbeat($id, 'worker-2', 60, (string) $job['lease_token']));

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('worker-1', $row['locked_by']);
    TestCase::assertSame((string) $job['lease_token'], $row['lease_token']);
});

test('Воркер восстанавливает зависшую задачу с истёкшим lease', static function (): void {
    [$engine, $b24, , $db] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $jobs = new JobRepository($db);
    $id = $jobs->push('b24.entity.sync', [
        'entity_type' => 'counterparty',
        'entity_id' => '101',
        'action' => 'add',
        'correlation_id' => 'lease-test',
    ]);

    $jobs->reserve('default', 'dead-worker', 60);
    $db->execute(
        'UPDATE jobs SET locked_until = :past WHERE id = :id',
        ['past' => Clock::plusSeconds(-10), 'id' => $id]
    );

    $worker = new Worker(
        $jobs,
        new IdempotencyRepository($db),
        $engine,
        new Config(['sync' => ['retention_days' => 14], 'queue' => ['lease_seconds' => 900]]),
        new Logger('test', null, 'error')
    );

    $stats = $worker->runOnce(1);

    TestCase::assertSame(1, $stats['done']);
    TestCase::assertSame('done', $db->fetch('SELECT status FROM jobs WHERE id = :id', ['id' => $id])['status']);
});
