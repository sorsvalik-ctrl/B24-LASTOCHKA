<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Queue\LeaseHeartbeat;
use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Migrator;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Support\Clock;
use Firmova\LastochkaB24\Support\Logger;

/**
 * @return array{0: Database, 1: JobRepository, 2: string}
 */
function fileTestDb(): array
{
    $path = sys_get_temp_dir() . '/lastochka-lease-' . bin2hex(random_bytes(6)) . '.sqlite';
    $db = new Database('sqlite:' . $path);
    (new Migrator($db))->migrate(APP_ROOT . '/migrations/sqlite');

    return [$db, new JobRepository($db), $path];
}

test('Lease: heartbeat продлевает lease во время длительной обработки', static function (): void {
    [$db, $jobs, $path] = fileTestDb();
    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 2);
    TestCase::assertNotNull($job);

    $initialUntil = (string) $job['locked_until'];
    $initialHeartbeat = (string) $job['heartbeat_at'];

    $heartbeat = new LeaseHeartbeat(
        $jobs,
        $id,
        'worker-1',
        (string) $job['lease_token'],
        2,
        1,
        new Logger('test', null, 'error')
    );
    $heartbeat->start();

    usleep(2_400_000);
    $heartbeat->stop();

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertTrue(
        (string) $row['locked_until'] > $initialUntil,
        'lease должен быть продлён: ' . $row['locked_until'] . ' > ' . $initialUntil
    );
    TestCase::assertTrue((string) $row['heartbeat_at'] >= $initialHeartbeat);

    TestCase::assertTrue($jobs->complete($id, 'worker-1', (string) $job['lease_token']));

    @unlink($path);
    @unlink($path . '-wal');
    @unlink($path . '-shm');
});

test('Lease: heartbeat не продлевает уже истёкший lease', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $db->execute(
        'UPDATE jobs SET locked_until = :past WHERE id = :id',
        ['past' => Clock::plusSeconds(-5), 'id' => $id]
    );

    TestCase::assertFalse(
        $jobs->heartbeat($id, 'worker-1', 60, (string) $job['lease_token']),
        'Истёкший lease нельзя продлить'
    );
});

test('Lease: старый токен не может завершить или провалить перехваченную задачу', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $first = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($first);

    $db->execute(
        'UPDATE jobs SET locked_until = :past WHERE id = :id',
        ['past' => Clock::plusSeconds(-10), 'id' => $id]
    );

    TestCase::assertSame(1, $jobs->reclaimExpired()['requeued']);

    $second = $jobs->reserve('default', 'worker-2', 60);
    TestCase::assertNotNull($second);
    TestCase::assertTrue((string) $second['lease_token'] !== (string) $first['lease_token']);

    TestCase::assertFalse($jobs->complete($id, 'worker-1', (string) $first['lease_token']));
    TestCase::assertSame(
        'stale',
        $jobs->fail($id, 'поздняя ошибка', null, 'worker-1', (string) $first['lease_token'])
    );

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertSame('worker-2', $row['locked_by']);
    TestCase::assertSame((string) $second['lease_token'], $row['lease_token']);
});

test('Lease: reclaim не трогает задачу, если lease продлили до UPDATE', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    // Имитируем гонку: кандидат выглядел просроченным на момент SELECT,
    // но к моменту UPDATE lease уже продлён.
    $db->execute(
        'UPDATE jobs SET locked_until = :past WHERE id = :id',
        ['past' => Clock::plusSeconds(-10), 'id' => $id]
    );

    $expired = $db->fetchAll('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertCount(1, $expired);

    $db->execute(
        'UPDATE jobs SET locked_until = :future WHERE id = :id',
        ['future' => Clock::plusSeconds(60), 'id' => $id]
    );

    $result = $jobs->reclaimExpired();
    TestCase::assertSame(0, $result['requeued']);
    TestCase::assertSame(0, $result['dead']);

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
});

test('Lease: ошибка heartbeat помечает владение потерянным', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $heartbeat = new LeaseHeartbeat(
        $jobs,
        $id,
        'worker-1',
        'wrong-token',
        60,
        60,
        new Logger('test', null, 'error')
    );

    TestCase::assertFalse($heartbeat->touch());
    TestCase::assertTrue($heartbeat->failed());
});

test('Lease: heartbeat возвращает false после смены токена владельца', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $db->execute('UPDATE jobs SET lease_token = :token WHERE id = :id', ['token' => 'other-token', 'id' => $id]);

    TestCase::assertFalse($jobs->heartbeat($id, 'worker-1', 60, (string) $job['lease_token']));
});

test('Lease: без pcntl_fork дочерний процесс не запускается и stop не зависает', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);
    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $heartbeat = new LeaseHeartbeat(
        $jobs,
        $id,
        'worker-1',
        (string) $job['lease_token'],
        60,
        60,
        new Logger('test', null, 'error'),
        ['pcntl_fork' => false, 'pcntl_waitpid' => true, 'posix_kill' => true, 'posix_getppid' => true]
    );

    $heartbeat->start();
    TestCase::assertNull($heartbeat->childPid());

    $started = microtime(true);
    $heartbeat->stop();
    TestCase::assertTrue(microtime(true) - $started < 1.0, 'stop без ребёнка должен быть мгновенным');
});

test('Lease: при доступном pcntl_fork, но недоступном posix_kill ребёнок не создаётся', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);
    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $heartbeat = new LeaseHeartbeat(
        $jobs,
        $id,
        'worker-1',
        (string) $job['lease_token'],
        60,
        60,
        new Logger('test', null, 'error'),
        ['pcntl_fork' => true, 'pcntl_waitpid' => true, 'posix_kill' => false, 'posix_getppid' => true]
    );

    $heartbeat->start();
    TestCase::assertNull($heartbeat->childPid(), 'Без kill нельзя гарантированно завершить ребёнка');

    $started = microtime(true);
    $heartbeat->stop();
    TestCase::assertTrue(microtime(true) - $started < 1.0, 'stop не должен ждать несуществующего ребёнка');
});

test('Lease: при доступном pcntl_fork, но недоступном posix_getppid используется kill(0)', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);
    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    $heartbeat = new LeaseHeartbeat(
        $jobs,
        $id,
        'worker-1',
        (string) $job['lease_token'],
        60,
        60,
        new Logger('test', null, 'error'),
        ['pcntl_fork' => true, 'pcntl_waitpid' => true, 'posix_kill' => true, 'posix_getppid' => false]
    );

    $heartbeat->start();
    TestCase::assertNotNull($heartbeat->childPid());

    $started = microtime(true);
    $heartbeat->stop();
    TestCase::assertTrue(microtime(true) - $started < 3.5, 'stop должен завершить ребёнка без блокировки');
    TestCase::assertNull($heartbeat->childPid());
});
