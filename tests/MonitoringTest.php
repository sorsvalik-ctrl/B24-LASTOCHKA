<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Diagnostics\Monitor;
use Firmova\LastochkaB24\Storage\Repository\ConflictLogRepository;
use Firmova\LastochkaB24\Storage\Repository\CursorRepository;
use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;
use Firmova\LastochkaB24\Sync\Mapper;
use Firmova\LastochkaB24\Sync\Reconciler;

test('Мониторинг: видит события без задач и DLQ', static function (): void {
    $db = freshTestDb();
    $events = new EventRepository($db, new JobRepository($db));
    $jobs = new JobRepository($db);
    $syncLog = new SyncLogRepository($db);

    $events->store('b24', 'orphan-1', 'ONCRMCOMPANYUPDATE', 'counterparty', '1', []);

    $deadId = $jobs->push('b24.entity.sync', ['entity_type' => 'counterparty', 'entity_id' => '2'], null, 1);
    $deadJob = $jobs->reserve();
    TestCase::assertNotNull($deadJob);
    $jobs->fail($deadId, 'ошибка', null, (string) $deadJob['locked_by'], (string) $deadJob['lease_token']);

    $syncLog->add('corr-1', 'b24_to_lastochka', 'counterparty', '1', 'LO-1', 'updated', 'ok');
    $syncLog->add('corr-2', 'b24_to_lastochka', 'counterparty', '1', 'LO-1', 'updated', 'error', 'temporary');

    $monitor = new Monitor(
        $events,
        $jobs,
        new CursorRepository($db),
        $syncLog,
        new ConflictLogRepository($db)
    );

    $snapshot = $monitor->snapshot();

    TestCase::assertSame(1, $snapshot['events']['without_jobs']);
    TestCase::assertSame(1, $snapshot['queue']['dlq']);
    TestCase::assertArrayHasKey('b24_to_lastochka', $snapshot['last_successful_sync']);
    TestCase::assertSame(1, $snapshot['recent_failures']);
});

test('Reconciliation: находит отсутствующую сущность в Битрикс24', static function (): void {
    [$engine, $b24, $lastochka, $db] = makeSyncEngine('both', 'both');
    $b24->seed('counterparty', '101', b24Company());
    $engine->syncFromB24('counterparty', '101');

    /** @var array<string, mixed> $mapping */
    $mapping = require APP_ROOT . '/config/mapping.php';
    $reconciler = new Reconciler(
        new \Firmova\LastochkaB24\Storage\Repository\MapRepository($db),
        $b24,
        $lastochka,
        new Mapper($mapping),
        new \Firmova\LastochkaB24\Support\Logger('test', null, 'error')
    );

    $clean = $reconciler->report(10);
    TestCase::assertSame(1, $clean['checked']);
    TestCase::assertCount(0, $clean['issues']);

    $b24->delete('counterparty', '101');
    $report = $reconciler->report(10);

    TestCase::assertCount(1, $report['issues']);
    TestCase::assertSame('missing_in_b24', $report['issues'][0]['issue']);
});

test('Reconciliation: находит расхождение ID', static function (): void {
    [$engine, $b24, $lastochka, $db] = makeSyncEngine('both', 'both');
    $b24->seed('counterparty', '101', b24Company());
    $engine->syncFromB24('counterparty', '101');

    $b24->update('counterparty', '101', ['UF_CRM_LASTOCHKA_ID' => 'LO-WRONG']);

    /** @var array<string, mixed> $mapping */
    $mapping = require APP_ROOT . '/config/mapping.php';
    $reconciler = new Reconciler(
        new \Firmova\LastochkaB24\Storage\Repository\MapRepository($db),
        $b24,
        $lastochka,
        new Mapper($mapping),
        new \Firmova\LastochkaB24\Support\Logger('test', null, 'error')
    );

    $report = $reconciler->report(10);

    TestCase::assertCount(1, $report['issues']);
    TestCase::assertSame('id_mismatch', $report['issues'][0]['issue']);
});
