<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Bitrix24\GatewayInterface;
use Firmova\LastochkaB24\Lastochka\MockApiClient;
use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Migrator;
use Firmova\LastochkaB24\Storage\Repository\CursorRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\LockRepository;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;
use Firmova\LastochkaB24\Support\Clock;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Sync\ConflictResolver;
use Firmova\LastochkaB24\Sync\Mapper;
use Firmova\LastochkaB24\Sync\SyncEngine;
use Firmova\LastochkaB24\Sync\SyncException;
use Firmova\LastochkaB24\Tests\Support\FakeB24Gateway;
use Firmova\LastochkaB24\Tests\Support\LockStealingB24Gateway;

/**
 * @return array{0: SyncEngine, 1: MockApiClient, 2: Database}
 */
function fileSyncEngine(
    Database $db,
    GatewayInterface $b24,
    Config $config,
    ?LockRepository $locks = null
): array {
    /** @var array<string, mixed> $mapping */
    $mapping = require APP_ROOT . '/config/mapping.php';
    $lastochka = new MockApiClient();

    $engine = new SyncEngine(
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
        $locks ?? new LockRepository($db)
    );

    return [$engine, $lastochka, $db];
}

function lockTestConfig(int $ttl = 600): Config
{
    return new Config([
        'sync' => [
            'entities' => ['counterparty'],
            'direction' => ['counterparty' => 'both'],
            'create_from' => ['counterparty' => 'both'],
            'conflict' => ['counterparty' => ['strategy' => 'newest_wins', 'field_owners' => []]],
            'batch_size' => 50,
            'retention_days' => 14,
            'lock_ttl_seconds' => $ttl,
        ],
        'http' => [
            'timeout' => 20,
            'connect_timeout' => 10,
            'max_retry_seconds' => 60,
        ],
        'lastochka' => ['timeout' => 20],
        'b24' => ['timeout' => 30],
    ]);
}

test('Entity lock: TTL перекрывает HTTP retry budget и таймауты', static function (): void {
    $path = sys_get_temp_dir() . '/lastochka-lock-ttl-' . bin2hex(random_bytes(6)) . '.sqlite';
    $db = new Database('sqlite:' . $path);
    (new Migrator($db))->migrate(APP_ROOT . '/migrations/sqlite');

    $name = LockRepository::entityName('counterparty', '101', null);
    $acquiredAt = null;
    $expiresAt = null;

    $gateway = new LockStealingB24Gateway(
        new FakeB24Gateway(),
        static function () use ($db, $name, &$acquiredAt, &$expiresAt): void {
            $row = $db->fetch('SELECT acquired_at, expires_at FROM sync_locks WHERE name = :name', ['name' => $name]);

            if ($row !== null) {
                $acquiredAt = (string) $row['acquired_at'];
                $expiresAt = (string) $row['expires_at'];
            }
        }
    );
    $gateway->seed('counterparty', '101', [
        'ID' => '101',
        'TITLE' => 'ООО «Ромашка»',
        'UF_CRM_INN' => '7701234567',
        'DATE_MODIFY' => '2026-12-01T11:00:00+03:00',
    ]);

    [$engine] = fileSyncEngine($db, $gateway, lockTestConfig(1));

    $result = $engine->syncFromB24('counterparty', '101');
    TestCase::assertSame('ok', $result['status']);

    TestCase::assertNotNull($acquiredAt);
    TestCase::assertNotNull($expiresAt);

    // 60 (retry budget) + 30 (максимальный timeout) + 30 (запас).
    TestCase::assertTrue(
        strtotime($expiresAt) - strtotime($acquiredAt) >= 120,
        'TTL блокировки слишком мал: ' . $acquiredAt . ' → ' . $expiresAt
    );

    @unlink($path);
    @unlink($path . '-wal');
    @unlink($path . '-shm');
});

test('Entity lock: потеря блокировки во время внешнего вызова останавливает мутации', static function (): void {
    $path = sys_get_temp_dir() . '/lastochka-lock-lost-' . bin2hex(random_bytes(6)) . '.sqlite';
    $db = new Database('sqlite:' . $path);
    (new Migrator($db))->migrate(APP_ROOT . '/migrations/sqlite');

    $name = LockRepository::entityName('counterparty', '101', null);
    $oldOwner = null;

    $gateway = new LockStealingB24Gateway(
        new FakeB24Gateway(),
        static function () use ($db, $name, &$oldOwner): void {
            $row = $db->fetch('SELECT * FROM sync_locks WHERE name = :name', ['name' => $name]);

            if ($row === null) {
                return;
            }

            $oldOwner = (string) $row['owner'];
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
    $gateway->seed('counterparty', '101', [
        'ID' => '101',
        'TITLE' => 'ООО «Ромашка»',
        'UF_CRM_INN' => '7701234567',
        'DATE_MODIFY' => '2026-12-01T11:00:00+03:00',
    ]);

    [$engine, $lastochka] = fileSyncEngine($db, $gateway, lockTestConfig());
    $locks = new LockRepository($db);

    try {
        $engine->syncFromB24('counterparty', '101');
        TestCase::assertTrue(false, 'Ожидалось исключение потери блокировки');
    } catch (SyncException $e) {
        TestCase::assertStringContains('Блокировка синхронизации потеряна', $e->getMessage());
    }

    TestCase::assertNotNull($oldOwner);
    TestCase::assertCount(0, $lastochka->dump()['counterparty'] ?? [], 'Мутация в «Ласточке» не должна выполняться');
    TestCase::assertCount(0, $db->fetchAll('SELECT * FROM entity_map'), 'Карта ID не должна обновляться после потери блокировки');

    $row = $db->fetch('SELECT owner FROM sync_locks WHERE name = :name', ['name' => $name]);
    TestCase::assertNotNull($row);
    TestCase::assertSame('new-owner', $row['owner']);

    TestCase::assertFalse($locks->renew($name, $oldOwner, 60), 'Старый владелец не может продлить чужую блокировку');
    $locks->release($name, $oldOwner);
    TestCase::assertTrue($locks->isLocked($name), 'Старый владелец не может освободить чужую блокировку');

    @unlink($path);
    @unlink($path . '-wal');
    @unlink($path . '-shm');
});
