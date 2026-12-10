<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Lastochka\EventNormalizer;
use Firmova\LastochkaB24\Lastochka\MockApiClient;
use Firmova\LastochkaB24\Queue\Worker;
use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\LockRepository;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Support\AlertNotifier;
use Firmova\LastochkaB24\Support\Clock;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Sync\ConflictResolver;
use Firmova\LastochkaB24\Sync\LinkedCompanyMissingException;
use Firmova\LastochkaB24\Sync\Mapper;
use Firmova\LastochkaB24\Sync\SyncEngine;
use Firmova\LastochkaB24\Tests\Support\FakeB24Gateway;

/**
 * @return array{
 *   engine: SyncEngine,
 *   b24: FakeB24Gateway,
 *   lastochka: MockApiClient,
 *   db: \Firmova\LastochkaB24\Storage\Database,
 *   jobs: JobRepository,
 *   events: EventRepository,
 *   normalizer: EventNormalizer,
 *   locks: LockRepository
 * }
 */
function strictLinkedCompanySetup(bool $requireLinkedCompany = true): array
{
    $db = freshTestDb();
    $locks = new LockRepository($db);

    $config = new Config([
        'sync' => [
            'entities' => ['counterparty', 'contact', 'shipment'],
            'direction' => [
                'counterparty' => 'both',
                'contact' => 'both',
                'shipment' => 'lastochka_to_b24',
                'payment' => 'off',
            ],
            'create_from' => [
                'counterparty' => 'both',
                'contact' => 'both',
                'shipment' => 'lastochka',
                'payment' => 'lastochka',
            ],
            'conflict' => [
                'counterparty' => [
                    'strategy' => 'newest_wins',
                    'field_owners' => ['inn' => 'b24', 'kpp' => 'b24'],
                ],
                'contact' => ['strategy' => 'newest_wins', 'field_owners' => []],
                'shipment' => ['strategy' => 'source_wins', 'field_owners' => []],
                'payment' => ['strategy' => 'newest_wins', 'field_owners' => []],
            ],
            'initial_lookback_days' => 7,
            'batch_size' => 50,
            'retention_days' => 14,
            'default_currency' => 'RUB',
            'require_linked_company' => $requireLinkedCompany,
        ],
    ]);

    $b24 = new FakeB24Gateway();
    $lastochka = new MockApiClient();

    /** @var array<string, mixed> $mapping */
    $mapping = require APP_ROOT . '/config/mapping.php';
    $mapper = new Mapper($mapping);

    $jobs = new JobRepository($db);

    $engine = new SyncEngine(
        $config,
        $b24,
        $lastochka,
        $mapper,
        new MapRepository($db),
        new \Firmova\LastochkaB24\Storage\Repository\CursorRepository($db),
        $jobs,
        new \Firmova\LastochkaB24\Storage\Repository\SyncLogRepository($db),
        new ConflictResolver($config->section('sync.conflict')),
        new Logger('test', null, 'error'),
        new IdempotencyRepository($db),
        $locks
    );

    return [
        'engine' => $engine,
        'b24' => $b24,
        'lastochka' => $lastochka,
        'db' => $db,
        'jobs' => $jobs,
        'events' => new EventRepository($db, $jobs),
        'normalizer' => new EventNormalizer([
            'company' => 'counterparty',
            'contact' => 'contact',
            'shipment' => 'shipment',
        ]),
        'locks' => $locks,
    ];
}

test('Strict: shipment без компании не создаёт сделку', static function (): void {
    $ctx = strictLinkedCompanySetup();

    try {
        $ctx['engine']->syncFromLastochkaPayload(
            'shipment',
            shipmentSnapshot(),
            'strict-missing-company',
            'created',
            null,
            '2026-12-10T10:00:00Z'
        );
        TestCase::assertTrue(false, 'Ожидалось LinkedCompanyMissingException');
    } catch (LinkedCompanyMissingException $e) {
        TestCase::assertStringContains('Связанная компания не найдена', $e->getMessage());
    }

    TestCase::assertCount(0, $ctx['b24']->dump()['shipment'] ?? []);
});

test('Strict: contact без компании не создаёт контакт', static function (): void {
    $ctx = strictLinkedCompanySetup();

    try {
        $ctx['engine']->syncFromLastochkaPayload(
            'contact',
            contactSnapshot(),
            'strict-missing-company-contact',
            'created',
            null,
            '2026-12-10T10:00:00Z'
        );
        TestCase::assertTrue(false, 'Ожидалось LinkedCompanyMissingException');
    } catch (LinkedCompanyMissingException $e) {
        TestCase::assertStringContains('Связанная компания не найдена', $e->getMessage());
    }

    TestCase::assertCount(0, $ctx['b24']->dump()['contact'] ?? []);
});

test('Strict: worker откладывает shipment, company создаёт компанию, повтор создаёт сделку со связью', static function (): void {
    $ctx = strictLinkedCompanySetup();

    fullSnapshotAccept($ctx, fullSnapshotEnvelope(
        'shipment',
        'created',
        'strict-shipment-before-company',
        '2026-12-10T10:00:00Z',
        shipmentSnapshot()
    ));

    fullSnapshotAccept($ctx, fullSnapshotEnvelope(
        'company',
        'created',
        'strict-company-after-shipment',
        '2026-12-10T10:01:00Z',
        companySnapshot()
    ));

    $first = fullSnapshotRunWorker($ctx, 10);

    TestCase::assertSame(2, $first['processed']);
    TestCase::assertSame(1, $first['done']);
    TestCase::assertSame(1, $first['retried']);
    TestCase::assertCount(0, $ctx['b24']->dump()['shipment'] ?? []);
    TestCase::assertCount(1, $ctx['b24']->dump()['counterparty'] ?? []);

    // Снимаем backoff, чтобы не ждать 30–45 секунд в тесте.
    $ctx['db']->execute(
        'UPDATE jobs SET available_at = :now WHERE status = :status',
        ['now' => Clock::now(), 'status' => 'pending']
    );

    $second = fullSnapshotRunWorker($ctx, 10);

    TestCase::assertSame(1, $second['done']);

    $shipment = array_values($ctx['b24']->dump()['shipment'] ?? [])[0] ?? null;
    TestCase::assertNotNull($shipment);
    TestCase::assertSame(
        (string) array_values($ctx['b24']->dump()['counterparty'])[0]['ID'],
        (string) ($shipment['COMPANY_ID'] ?? '')
    );
});

test('Strict отключён: сохраняется прежнее поведение — сделка создаётся без компании', static function (): void {
    $ctx = strictLinkedCompanySetup(false);

    $result = $ctx['engine']->syncFromLastochkaPayload(
        'shipment',
        shipmentSnapshot(),
        'soft-missing-company',
        'created',
        null,
        '2026-12-10T10:00:00Z'
    );

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('created', $result['action']);

    $shipment = array_values($ctx['b24']->dump()['shipment'] ?? [])[0] ?? null;
    TestCase::assertNotNull($shipment);
    TestCase::assertFalse(array_key_exists('COMPANY_ID', $shipment), 'COMPANY_ID не должен записываться');
});

test('Strict: занятая блокировка компании даёт retryable LinkedCompanyMissingException', static function (): void {
    $ctx = strictLinkedCompanySetup();

    // Компания есть в API, но её синхронизация уже занята другим процессом.
    $ctx['lastochka']->seed('counterparty', [
        'id' => '7',
        'name' => 'ООО Ромашка',
        'inn' => '0123456789',
        'updated_at' => '2026-12-10T09:00:00Z',
    ]);

    $lockName = LockRepository::entityName('counterparty', null, '7');
    TestCase::assertTrue($ctx['locks']->acquire($lockName, 'other-process', 60));

    try {
        $ctx['engine']->syncFromLastochkaPayload(
            'shipment',
            shipmentSnapshot(),
            'strict-company-lock-busy',
            'created',
            null,
            '2026-12-10T10:00:00Z'
        );
        TestCase::assertTrue(false, 'Ожидалось LinkedCompanyMissingException');
    } catch (LinkedCompanyMissingException $e) {
        TestCase::assertStringContains('Связанная компания не найдена', $e->getMessage());
    } finally {
        $ctx['locks']->release($lockName, 'other-process');
    }

    TestCase::assertCount(0, $ctx['b24']->dump()['shipment'] ?? []);
});

test('Strict: после исчерпания попыток задача уходит в DLQ и пишет уведомление', static function (): void {
    $ctx = strictLinkedCompanySetup();
    $logFile = tempnam(sys_get_temp_dir(), 'lastochka-dlq-');
    TestCase::assertNotNull($logFile);

    $logger = new Logger('test', $logFile, 'error');
    $alerts = new AlertNotifier($logger, null, '');

    $ctx['jobs']->push(
        'lastochka.payload.sync',
        [
            'entity_type' => 'shipment',
            'entity_id' => '7',
            'action' => 'created',
            'event_at' => '2026-12-10T10:00:00Z',
            'payload' => shipmentSnapshot(),
            'correlation_id' => 'strict-dlq',
        ],
        null,
        1
    );

    $worker = new Worker(
        $ctx['jobs'],
        new IdempotencyRepository($ctx['db']),
        $ctx['engine'],
        new Config([
            'sync' => ['retention_days' => 14],
            'queue' => ['lease_seconds' => 900],
        ]),
        $logger,
        null,
        null,
        $alerts
    );

    $stats = $worker->runOnce(1);

    TestCase::assertSame(1, $stats['dead']);

    $log = (string) file_get_contents($logFile);
    @unlink($logFile);

    TestCase::assertStringContains('DLQ: linked_company_missing', $log);
    TestCase::assertStringContains('"job_id"', $log);
    TestCase::assertCount(0, $ctx['b24']->dump()['shipment'] ?? []);
});
