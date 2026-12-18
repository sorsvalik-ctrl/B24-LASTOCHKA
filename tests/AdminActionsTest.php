<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\AdminActions;
use Firmova\LastochkaB24\Admin\AdminQueries;
use Firmova\LastochkaB24\Admin\AdminUser;
use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Repository\AdminAuditRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\LockRepository;

/**
 * @return array{0: AdminActions, 1: JobRepository, 2: LockRepository, 3: AdminAuditRepository, 4: Database}
 */
function makeAdminActions(): array
{
    $db = freshTestDb();
    $jobs = new JobRepository($db);
    $locks = new LockRepository($db);
    $audit = new AdminAuditRepository($db);

    return [new AdminActions($jobs, $locks, $audit), $jobs, $locks, $audit, $db];
}

TestCase::add('admin: повтор dead-задачи возвращает в очередь и пишет аудит', function (): void {
    [$actions, $jobs, , $audit] = makeAdminActions();
    $admin = new AdminUser('ilya', AdminUser::ROLE_ADMIN);

    $id = $jobs->push('b24.entity.sync', ['entity_type' => 'shipment']);
    $db = $jobs->find($id);
    TestCase::assertTrue($db !== null);

    // Имитируем DLQ: задача dead с ошибкой.
    $ref = new ReflectionProperty(JobRepository::class, 'db');
    /** @var Database $database */
    $database = $ref->getValue($jobs);
    $database->execute("UPDATE jobs SET status = 'dead', last_error = 'boom' WHERE id = :id", ['id' => $id]);

    $result = $actions->retryJob($admin, $id, false, '127.0.0.1');

    TestCase::assertTrue($result['ok']);
    TestCase::assertSame('pending', (string) $jobs->find($id)['status']);
    TestCase::assertSame(1, count($audit->recent(10)));
    TestCase::assertSame('ok', (string) $audit->recent(10)[0]['result']);
});

TestCase::add('admin: повтор неоднозначного CREATE без force блокируется', function (): void {
    [$actions, $jobs, , $audit] = makeAdminActions();
    $integration = new AdminUser('spec', AdminUser::ROLE_INTEGRATION);

    $id = $jobs->push('lastochka.entity.sync', ['entity_type' => 'shipment']);

    $ref = new ReflectionProperty(JobRepository::class, 'db');
    /** @var Database $database */
    $database = $ref->getValue($jobs);
    $database->execute(
        "UPDATE jobs SET status = 'dead', last_error = :err WHERE id = :id",
        ['err' => 'Неоднозначный результат создания', 'id' => $id]
    );

    $result = $actions->retryJob($integration, $id, false, '127.0.0.1');

    TestCase::assertSame(false, $result['ok']);
    TestCase::assertSame('dead', (string) $jobs->find($id)['status']);
    TestCase::assertSame('blocked', (string) $audit->recent(10)[0]['result']);
});

TestCase::add('admin: integration не может force-повторить всё', function (): void {
    [$actions, , , $audit] = makeAdminActions();
    $integration = new AdminUser('spec', AdminUser::ROLE_INTEGRATION);

    $result = $actions->retryAll($integration, true, '10.0.0.1');

    TestCase::assertSame(false, $result['ok']);
    TestCase::assertSame('blocked', (string) $audit->recent(10)[0]['result']);
});

TestCase::add('admin: ручной DLQ возвращает задачу и освобождает lease', function (): void {
    [$actions, $jobs] = makeAdminActions();
    $admin = new AdminUser('ilya', AdminUser::ROLE_ADMIN);

    $id = $jobs->push('b24.pull', ['entity_type' => 'shipment']);

    $result = $actions->killJob($admin, $id, null);

    TestCase::assertTrue($result['ok']);
    $row = $jobs->find($id);
    TestCase::assertSame('dead', (string) $row['status']);
    TestCase::assertSame(null, $row['locked_until']);
});

TestCase::add('admin: просроченные блокировки освобождаются, активные остаются', function (): void {
    [$actions, , $locks] = makeAdminActions();
    $admin = new AdminUser('ilya', AdminUser::ROLE_ADMIN);

    $locks->acquire('entity:shipment:b24:1', 'owner-a', 120); // активная
    $db = new ReflectionProperty(LockRepository::class, 'db');
    /** @var Database $database */
    $database = $db->getValue($locks);
    $database->insert('sync_locks', [
        'name' => 'entity:shipment:b24:2',
        'owner' => 'owner-b',
        'expires_at' => '2000-01-01T00:00:00Z',
        'acquired_at' => '2000-01-01T00:00:00Z',
        'updated_at' => '2000-01-01T00:00:00Z',
    ]);

    $result = $actions->releaseExpiredLocks($admin, null);

    TestCase::assertTrue($result['ok']);
    TestCase::assertSame(1, $result['purged']);
    TestCase::assertTrue($locks->isLocked('entity:shipment:b24:1'));
    TestCase::assertSame(false, $locks->isLocked('entity:shipment:b24:2'));
});

TestCase::add('admin: очередь фильтруется по статусу и ищется по id', function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);
    $queries = new AdminQueries($db);

    $a = $jobs->push('b24.entity.sync', ['entity_type' => 'shipment']);
    $jobs->push('lastochka.entity.sync', ['entity_type' => 'shipment']);

    $dead = $queries->jobs(['status' => 'pending']);
    TestCase::assertSame(2, $dead['total']);

    $byId = $queries->jobs(['q' => (string) $a]);
    TestCase::assertSame(1, $byId['total']);
    TestCase::assertSame($a, (int) $byId['rows'][0]['id']);
});

TestCase::add('admin: сводка ошибок группирует одинаковые ошибки', function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);
    $queries = new AdminQueries($db);

    for ($i = 0; $i < 3; $i++) {
        $id = $jobs->push('b24.entity.sync', ['entity_type' => 'shipment']);
        $db->execute("UPDATE jobs SET status = 'dead', last_error = :e WHERE id = :id", ['e' => 'timeout', 'id' => $id]);
    }

    $errors = $queries->errors(24);

    TestCase::assertSame(3, $errors['counts']['dead']);
    TestCase::assertSame(3, (int) $errors['job_errors'][0]['cnt']);
});
