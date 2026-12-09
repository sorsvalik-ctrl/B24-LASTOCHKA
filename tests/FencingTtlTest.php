<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Bitrix24\GatewayInterface;
use Firmova\LastochkaB24\Bitrix24\RestClient;
use Firmova\LastochkaB24\Lastochka\ClientInterface;
use Firmova\LastochkaB24\Lastochka\MockApiClient;
use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Migrator;
use Firmova\LastochkaB24\Storage\Repository\CursorRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\InvalidLeaseTokenException;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\LockRepository;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;
use Firmova\LastochkaB24\Support\Clock;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\HttpClient;
use Firmova\LastochkaB24\Support\HttpException;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Support\RetryBudget;
use Firmova\LastochkaB24\Sync\ConflictResolver;
use Firmova\LastochkaB24\Sync\EntityLockGuard;
use Firmova\LastochkaB24\Sync\LockLostException;
use Firmova\LastochkaB24\Sync\Mapper;
use Firmova\LastochkaB24\Sync\SyncEngine;
use Firmova\LastochkaB24\Tests\Support\FakeB24Gateway;
use Firmova\LastochkaB24\Tests\Support\LockStealingB24Gateway;
use Firmova\LastochkaB24\Tests\Support\LockStealingLastochkaClient;

/**
 * @return array{0: Database, 1: string}
 */
function fencingFileDb(): array
{
    $path = sys_get_temp_dir() . '/lastochka-fencing-' . bin2hex(random_bytes(6)) . '.sqlite';
    $db = new Database('sqlite:' . $path);
    (new Migrator($db))->migrate(APP_ROOT . '/migrations/sqlite');

    return [$db, $path];
}

function fencingRemoveDb(string $path): void
{
    @unlink($path);
    @unlink($path . '-wal');
    @unlink($path . '-shm');
}

function fencingConfig(int $lockTtl = 600): Config
{
    return new Config([
        'sync' => [
            'entities' => ['counterparty'],
            'direction' => ['counterparty' => 'both'],
            'create_from' => ['counterparty' => 'both'],
            'conflict' => ['counterparty' => ['strategy' => 'newest_wins', 'field_owners' => []]],
            'batch_size' => 50,
            'retention_days' => 14,
            'lock_ttl_seconds' => $lockTtl,
        ],
        'http' => [
            'timeout' => 20,
            'connect_timeout' => 10,
            'max_retry_seconds' => 60,
            'max_retry_after_seconds' => 60,
            'retries' => 3,
        ],
        'lastochka' => ['timeout' => 20],
        'b24' => [
            'timeout' => 30,
            'max_retry_seconds' => 60,
            'max_attempts' => 3,
            'min_interval_ms' => 550,
        ],
    ]);
}

function fencingEngine(
    Database $db,
    GatewayInterface $b24,
    ClientInterface $lastochka,
    Config $config
): SyncEngine {
    /** @var array<string, mixed> $mapping */
    $mapping = require APP_ROOT . '/config/mapping.php';

    return new SyncEngine(
        $config,
        $b24,
        $lastochka,
        new Mapper($mapping),
        new MapRepository($db),
        new CursorRepository($db),
        new JobRepository($db),
        new SyncLogRepository($db),
        new ConflictResolver($config->section('sync.conflict')),
        new Logger('test', null, 'error'),
        new IdempotencyRepository($db),
        new LockRepository($db)
    );
}

test('Fencing: heartbeat/complete/fail/kill отклоняют NULL и пустой lease_token', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    foreach ([null, '', '   '] as $badToken) {
        TestCase::assertThrows(
            InvalidLeaseTokenException::class,
            static fn () => $jobs->heartbeat($id, 'worker-1', 60, $badToken),
            'heartbeat должен отклонять недействительный токен'
        );
        TestCase::assertThrows(
            InvalidLeaseTokenException::class,
            static fn () => $jobs->complete($id, 'worker-1', $badToken),
            'complete должен отклонять недействительный токен'
        );
        TestCase::assertThrows(
            InvalidLeaseTokenException::class,
            static fn () => $jobs->fail($id, 'ошибка', null, 'worker-1', $badToken),
            'fail должен отклонять недействительный токен'
        );
        TestCase::assertThrows(
            InvalidLeaseTokenException::class,
            static fn () => $jobs->kill($id, 'DLQ', 'worker-1', $badToken),
            'kill должен отклонять недействительный токен'
        );
    }

    // Ни одна отклонённая попытка не должна изменить задачу.
    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertSame('worker-1', $row['locked_by']);
    TestCase::assertSame((string) $job['lease_token'], $row['lease_token']);
    TestCase::assertNull($row['finished_at']);
    TestCase::assertNull($row['last_error']);
});

test('Fencing: неверный lease_token не изменяет задачу', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('test.job', []);
    $job = $jobs->reserve('default', 'worker-1', 60);
    TestCase::assertNotNull($job);

    TestCase::assertFalse($jobs->heartbeat($id, 'worker-1', 60, 'wrong-token'));
    TestCase::assertFalse($jobs->complete($id, 'worker-1', 'wrong-token'));
    TestCase::assertSame('stale', $jobs->fail($id, 'ошибка', null, 'worker-1', 'wrong-token'));
    TestCase::assertFalse($jobs->kill($id, 'DLQ', 'worker-1', 'wrong-token'));

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertSame('worker-1', $row['locked_by']);
    TestCase::assertSame((string) $job['lease_token'], $row['lease_token']);
    TestCase::assertNull($row['finished_at']);
    TestCase::assertNull($row['last_error']);
});

test('Fencing: старый Worker не меняет задачу после reclaim и передачи lease', static function (): void {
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

    TestCase::assertFalse($jobs->heartbeat($id, 'worker-1', 60, (string) $first['lease_token']));
    TestCase::assertFalse($jobs->complete($id, 'worker-1', (string) $first['lease_token']));
    TestCase::assertSame(
        'stale',
        $jobs->fail($id, 'поздняя ошибка', null, 'worker-1', (string) $first['lease_token'])
    );
    TestCase::assertFalse($jobs->kill($id, 'DLQ', 'worker-1', (string) $first['lease_token']));

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertSame('running', $row['status']);
    TestCase::assertSame('worker-2', $row['locked_by']);
    TestCase::assertSame((string) $second['lease_token'], $row['lease_token']);

    TestCase::assertTrue($jobs->complete($id, 'worker-2', (string) $second['lease_token']));
});

test('Fencing: истёкший lease не продлевается старым владельцем', static function (): void {
    Clock::freeze('2026-01-01T00:00:00Z');

    try {
        $db = freshTestDb();
        $jobs = new JobRepository($db);

        $id = $jobs->push('test.job', []);
        $job = $jobs->reserve('default', 'worker-1', 60);
        TestCase::assertNotNull($job);

        $before = $db->fetch('SELECT locked_until FROM jobs WHERE id = :id', ['id' => $id]);
        Clock::advance(61);

        TestCase::assertFalse($jobs->heartbeat($id, 'worker-1', 60, (string) $job['lease_token']));

        $after = $db->fetch('SELECT locked_until FROM jobs WHERE id = :id', ['id' => $id]);
        TestCase::assertSame($before['locked_until'], $after['locked_until'], 'Истёкший lease не должен продлеваться');
    } finally {
        Clock::unfreeze();
    }
});

test('TTL: бюджет HTTP и Retry-After учтены в нижней границе lock TTL', static function (): void {
    $config = fencingConfig(1);

    $httpMax = RetryBudget::httpMaxSeconds(20, 60);
    $restMax = RetryBudget::restCallMaxSeconds(30, 60, 3, 550);
    $ttl = RetryBudget::lockTtlSeconds($config);

    TestCase::assertSame(80, $httpMax, 'timeout + retry budget');
    TestCase::assertSame(93, $restMax, 'timeout + общий бюджет + throttle');
    TestCase::assertTrue($ttl >= max($httpMax, $restMax) * RetryBudget::LOCK_TTL_CALLS + RetryBudget::LOCK_TTL_MARGIN_SECONDS);
    TestCase::assertTrue($ttl >= 120, 'TTL должен перекрывать самый долгий внешний вызов');
});

test('TTL: длительный Retry-After не приводит к потере блокировки', static function (): void {
    Clock::freeze('2026-01-01T00:00:00Z');

    try {
        [$db, $path] = fencingFileDb();
        $locks = new LockRepository($db);
        $name = LockRepository::entityName('counterparty', '101', null);
        $ttl = RetryBudget::lockTtlSeconds(fencingConfig(1));

        TestCase::assertTrue($locks->acquire($name, 'owner-1', $ttl));

        // Имитируем один внешний вызов, растянутый длинным Retry-After и
        // таймаутом. Блокировка должна остаться действительной.
        $singleCall = max(
            RetryBudget::httpMaxSeconds(20, 60),
            RetryBudget::restCallMaxSeconds(30, 60, 3, 550)
        );
        Clock::advance($singleCall + 5);
        TestCase::assertTrue($locks->renew($name, 'owner-1', $ttl));

        // А после полного TTL блокировка уже не воскрешается.
        Clock::advance($ttl + 1);
        TestCase::assertFalse($locks->renew($name, 'owner-1', $ttl));

        fencingRemoveDb($path);
    } finally {
        Clock::unfreeze();
    }
});

test('HTTP: длительный Retry-After не выходит за бюджет повторов', static function (): void {
    $server = startTestHttpServer();
    $clock = new class {
        public float $now = 1000.0;
    };
    $slept = 0.0;
    $sleeper = static function (float $seconds) use (&$slept, $clock): void {
        $slept += $seconds;
        $clock->now += $seconds;
    };
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient(
        $logger,
        5,
        3,
        10,
        10,
        60,
        $sleeper,
        static fn (): float => $clock->now
    );
    $url = $server['base_url'] . '/rate-limit-long?case=' . bin2hex(random_bytes(4));

    try {
        try {
            $client->request('GET', $url, [
                'retries' => 3,
                'timeout' => 5,
                'max_retry_seconds' => 10,
            ]);
            TestCase::assertTrue(false, 'Ожидалось исключение 429');
        } catch (HttpException $e) {
            TestCase::assertSame(429, $e->status);
        }

        TestCase::assertSame(1, httpCount($url), 'Повтор за пределами бюджета не выполняется');
        TestCase::assertTrue($slept < 0.0001, 'Нельзя спать дольше бюджета');
        TestCase::assertTrue($clock->now - 1000.0 < 1.0, 'Симулированное время не должно расти');
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: повторы GET укладываются в согласованный временной бюджет', static function (): void {
    $server = startTestHttpServer();
    $clock = new class {
        public float $now = 1000.0;
    };
    $slept = 0.0;
    $sleeper = static function (float $seconds) use (&$slept, $clock): void {
        $slept += $seconds;
        $clock->now += $seconds;
    };
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient(
        $logger,
        5,
        3,
        10,
        10,
        60,
        $sleeper,
        static fn (): float => $clock->now
    );

    $flaky = $server['base_url'] . '/flaky-get?case=' . bin2hex(random_bytes(4));

    try {
        $response = $client->request('GET', $flaky, [
            'retries' => 3,
            'timeout' => 5,
            'max_retry_seconds' => 10,
        ]);
        TestCase::assertSame(200, $response->status);
        TestCase::assertSame(3, httpCount($flaky));
        TestCase::assertTrue($slept <= 10.0, 'Суммарные задержки не должны превышать бюджет');
        TestCase::assertTrue($clock->now - 1000.0 <= 10.0 + 5.0, 'timeout + бюджет');
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: исчерпание бюджета прекращает повторы', static function (): void {
    $server = startTestHttpServer();
    $clock = new class {
        public float $now = 1000.0;
    };
    $slept = 0.0;
    $sleeper = static function (float $seconds) use (&$slept, $clock): void {
        $slept += $seconds;
        $clock->now += $seconds;
    };
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient(
        $logger,
        5,
        5,
        10,
        3,
        60,
        $sleeper,
        static fn (): float => $clock->now
    );
    $url = $server['base_url'] . '/always-500?case=' . bin2hex(random_bytes(4));

    try {
        try {
            $client->request('GET', $url, [
                'retries' => 5,
                'timeout' => 5,
                'max_retry_seconds' => 3,
            ]);
            TestCase::assertTrue(false, 'Ожидалось исключение 500');
        } catch (HttpException $e) {
            TestCase::assertSame(500, $e->status);
        }

        TestCase::assertSame(2, httpCount($url), 'После исчерпания бюджета новых попыток нет');
        TestCase::assertTrue($slept <= 3.0);
        TestCase::assertTrue($clock->now - 1000.0 <= 3.0 + 5.0);
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: внешний бюджет RestClient укладывается в timeout + retry budget', static function (): void {
    $server = startTestHttpServer();
    $clock = new class {
        public float $now = 1000.0;
    };
    $slept = 0.0;
    $sleeper = static function (float $seconds) use (&$slept, $clock): void {
        $slept += $seconds;
        $clock->now += $seconds;
    };
    $clockFn = static fn (): float => $clock->now;
    $logger = new Logger('test', null, 'error');
    $http = new HttpClient($logger, 5, 0, 10, 10, 60, $sleeper, $clockFn);
    $rest = new RestClient(
        $server['base_url'],
        $http,
        $logger,
        0.0,
        null,
        5,
        3,
        3,
        $sleeper,
        $clockFn
    );
    $url = $server['base_url'] . '/crm.deal.list.json';
    @unlink(httpCounterPath($url));

    try {
        $result = $rest->result('crm.deal.list', ['select' => ['ID']]);
        TestCase::assertSame([['ID' => '1']], $result);
        TestCase::assertSame(2, httpCount($url));
        TestCase::assertTrue($slept <= 3.0, 'Внешние паузы не должны превышать бюджет');
        TestCase::assertTrue($clock->now - 1000.0 <= 3.0 + 5.0, 'timeout + бюджет RestClient');
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: длинный Retry-After в теле B24 не растягивает бюджет RestClient', static function (): void {
    $server = startTestHttpServer();
    $clock = new class {
        public float $now = 1000.0;
    };
    $slept = 0.0;
    $sleeper = static function (float $seconds) use (&$slept, $clock): void {
        $slept += $seconds;
        $clock->now += $seconds;
    };
    $clockFn = static fn (): float => $clock->now;
    $logger = new Logger('test', null, 'error');
    $http = new HttpClient($logger, 5, 0, 10, 10, 60, $sleeper, $clockFn);
    $rest = new RestClient(
        $server['base_url'],
        $http,
        $logger,
        0.0,
        null,
        5,
        3,
        3,
        $sleeper,
        $clockFn
    );
    $url = $server['base_url'] . '/crm.long.rate.json';
    @unlink(httpCounterPath($url));

    try {
        try {
            $rest->result('crm.long.rate');
            TestCase::assertTrue(false, 'Ожидалось исключение лимита');
        } catch (\Firmova\LastochkaB24\Bitrix24\RestException $e) {
            TestCase::assertSame('QUERY_LIMIT_EXCEEDED', $e->errorCode);
        }

        TestCase::assertSame(1, httpCount($url), 'Повтор за пределами бюджета не выполняется');
        TestCase::assertTrue($slept < 0.0001, 'Длинный Retry-After не должен усыплять процесс');
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('Entity lock: потеря блокировки после мутации останавливает следующие записи', static function (): void {
    [$db, $path] = fencingFileDb();
    $locks = new LockRepository($db);
    $name = LockRepository::entityName('counterparty', '101', null);
    $steal = false;

    $gateway = new FakeB24Gateway();
    $gateway->seed('counterparty', '101', [
        'ID' => '101',
        'TITLE' => 'ООО «Ромашка»',
        'UF_CRM_INN' => '7701234567',
        'DATE_MODIFY' => '2026-12-01T11:00:00+03:00',
    ]);

    $inner = new MockApiClient();
    $lastochka = new LockStealingLastochkaClient(
        $inner,
        static function () use (&$steal, $db, $name): void {
            if (!$steal) {
                return;
            }

            $db->execute(
                'UPDATE sync_locks SET owner = :owner, expires_at = :expires_at WHERE name = :name',
                [
                    'owner' => 'new-owner',
                    'expires_at' => Clock::plusSeconds(60),
                    'name' => $name,
                ]
            );
        }
    );

    $engine = fencingEngine($db, $gateway, $lastochka, fencingConfig());

    try {
        TestCase::assertSame('ok', $engine->syncFromB24('counterparty', '101')['status']);
        $firstMap = $db->fetch('SELECT * FROM entity_map WHERE entity_type = :t AND b24_id = :id', [
            't' => 'counterparty',
            'id' => '101',
        ]);
        TestCase::assertNotNull($firstMap);

        // Меняем запись в B24, чтобы синхронизация пошла по пути update.
        $gateway->seed('counterparty', '101', [
            'ID' => '101',
            'TITLE' => 'ООО «Ромашка» (обновлено)',
            'UF_CRM_INN' => '7701234567',
            'DATE_MODIFY' => '2026-12-02T11:00:00+03:00',
        ]);

        $steal = true;

        try {
            $engine->syncFromB24('counterparty', '101');
            TestCase::assertTrue(false, 'Ожидалось исключение потери блокировки');
        } catch (LockLostException $e) {
            TestCase::assertStringContains('Блокировка синхронизации потеряна', $e->getMessage());
        }

        // Внешняя мутация до потери блокировки уже произошла, но карта ID
        // после неё не обновлялась: следующая запись остановлена.
        $secondMap = $db->fetch('SELECT * FROM entity_map WHERE entity_type = :t AND b24_id = :id', [
            't' => 'counterparty',
            'id' => '101',
        ]);
        TestCase::assertNotNull($secondMap);
        TestCase::assertSame($firstMap['b24_hash'], $secondMap['b24_hash'], 'Карта ID не должна обновляться после потери блокировки');

        $lockRow = $db->fetch('SELECT owner FROM sync_locks WHERE name = :name', ['name' => $name]);
        TestCase::assertNotNull($lockRow);
        TestCase::assertSame('new-owner', $lockRow['owner'], 'Старый владелец не должен освободить чужую блокировку');

        TestCase::assertFalse($locks->renew($name, 'old-owner', 60));
    } finally {
        fencingRemoveDb($path);
    }
});

test('Entity lock: старый владелец не освобождает блокировку нового владельца', static function (): void {
    [$db, $path] = fencingFileDb();
    $locks = new LockRepository($db);
    $name = LockRepository::entityName('counterparty', '202', null);

    try {
        TestCase::assertTrue($locks->acquire($name, 'old-owner', 60));
        $db->execute(
            'UPDATE sync_locks SET owner = :owner, expires_at = :expires_at WHERE name = :name',
            ['owner' => 'new-owner', 'expires_at' => Clock::plusSeconds(60), 'name' => $name]
        );

        $guard = new EntityLockGuard(
            $locks,
            $name,
            'old-owner',
            60,
            null,
            ['pcntl_fork' => false, 'pcntl_waitpid' => true, 'posix_kill' => true, 'posix_getppid' => true]
        );
        $guard->start();
        TestCase::assertNull($guard->childPid(), 'В синхронном режиме дочерний процесс не создаётся');

        TestCase::assertThrows(LockLostException::class, static fn () => $guard->checkpoint());
        TestCase::assertTrue($guard->lost());

        $guard->release();
        TestCase::assertTrue($locks->isLocked($name), 'Чужая блокировка не должна быть удалена');
        $row = $db->fetch('SELECT owner FROM sync_locks WHERE name = :name', ['name' => $name]);
        TestCase::assertSame('new-owner', $row['owner']);
    } finally {
        fencingRemoveDb($path);
    }
});

test('Entity lock: независимый процесс продлевает блокировку дольше статического TTL', static function (): void {
    if (!function_exists('pcntl_fork') || !function_exists('posix_kill') || !function_exists('pcntl_waitpid')) {
        return;
    }

    [$db, $path] = fencingFileDb();
    $locks = new LockRepository($db);
    $name = LockRepository::entityName('counterparty', '303', null);
    $ttl = 3;

    try {
        TestCase::assertTrue($locks->acquire($name, 'owner-1', $ttl));

        $guard = new EntityLockGuard($locks, $name, 'owner-1', $ttl, new Logger('test', null, 'error'));
        $guard->start();
        TestCase::assertNotNull($guard->childPid(), 'Ожидался процесс независимого продления');

        // Без checkpoint() блокировка должна остаться живой за счёт
        // дочернего процесса, хотя исходный TTL уже истёк.
        usleep(4_200_000);

        TestCase::assertTrue($locks->isLocked($name), 'Блокировка не должна истечь при независимом продлении');
        $row = $db->fetch('SELECT owner FROM sync_locks WHERE name = :name', ['name' => $name]);
        TestCase::assertSame('owner-1', $row['owner']);

        $guard->stop();
        $guard->release();
    } finally {
        fencingRemoveDb($path);
    }
});
