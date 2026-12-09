<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Support\Clock;

test('Очередь: постановка, захват и завершение задачи', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('b24.entity.sync', ['entity_type' => 'counterparty', 'entity_id' => '101']);
    $job = $jobs->reserve();

    TestCase::assertNotNull($job);
    TestCase::assertSame($id, (int) $job['id']);
    TestCase::assertSame(1, (int) $job['attempts']);
    TestCase::assertSame('counterparty', $job['payload_decoded']['entity_type']);
    TestCase::assertNull($jobs->reserve(), 'Вторая задача не должна захватываться');

    $jobs->complete($id, $job['locked_by'], (string) $job['lease_token']);
    TestCase::assertSame(1, $jobs->stats()['done']);
});

test('Очередь: повтор с задержкой и переход в dead', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('b24.entity.sync', ['entity_type' => 'shipment', 'entity_id' => '1'], null, 2);
    $job = $jobs->reserve();
    TestCase::assertNotNull($job);

    $status = $jobs->fail($id, 'временная ошибка', null, (string) $job['locked_by'], (string) $job['lease_token']);
    TestCase::assertSame('pending', $status);

    $row = $db->fetch('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
    TestCase::assertNotNull($row);
    TestCase::assertSame('pending', $row['status']);
    TestCase::assertTrue($row['available_at'] > Clock::now(), 'Задача должна быть отложена');

    $db->execute('UPDATE jobs SET available_at = :now WHERE id = :id', ['now' => Clock::now(), 'id' => $id]);
    $job = $jobs->reserve();
    TestCase::assertNotNull($job);
    TestCase::assertSame(2, (int) $job['attempts']);

    $status = $jobs->fail($id, 'постоянная ошибка', null, (string) $job['locked_by'], (string) $job['lease_token']);
    TestCase::assertSame('dead', $status);
});

test('Очередь: повтор dead-задачи', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('b24.entity.sync', ['entity_type' => 'shipment', 'entity_id' => '1'], null, 1);
    $job = $jobs->reserve();
    TestCase::assertNotNull($job);
    $jobs->fail($id, 'ошибка', null, (string) $job['locked_by'], (string) $job['lease_token']);
    TestCase::assertSame(1, $jobs->stats()['dead']);

    $jobs->retry($id);
    TestCase::assertSame(1, $jobs->stats()['pending']);
});

test('Очередь: неоднозначный CREATE требует --force для ручного повтора', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $id = $jobs->push('b24.entity.sync', ['entity_type' => 'shipment', 'entity_id' => '1'], null, 1);
    $job = $jobs->reserve();
    TestCase::assertNotNull($job);
    $jobs->fail($id, 'Неоднозначный результат создания shipment в «Ласточке»; требуется ручная проверка', null, (string) $job['locked_by'], (string) $job['lease_token']);

    try {
        $jobs->retry($id);
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (RuntimeException $e) {
        TestCase::assertStringContains('--force', $e->getMessage());
    }

    TestCase::assertSame(1, $jobs->stats()['dead']);

    $jobs->retry($id, true);
    TestCase::assertSame(1, $jobs->stats()['pending']);
});

test('Очередь: retryAllFailed пропускает неоднозначные CREATE без force', static function (): void {
    $db = freshTestDb();
    $jobs = new JobRepository($db);

    $ambiguous = $jobs->push('b24.entity.sync', ['entity_type' => 'shipment', 'entity_id' => '1'], null, 1);
    $ambiguousJob = $jobs->reserve();
    TestCase::assertNotNull($ambiguousJob);
    $jobs->fail($ambiguous, 'Неоднозначный результат создания shipment', null, (string) $ambiguousJob['locked_by'], (string) $ambiguousJob['lease_token']);

    $normal = $jobs->push('b24.entity.sync', ['entity_type' => 'shipment', 'entity_id' => '2'], null, 1);
    $normalJob = $jobs->reserve();
    TestCase::assertNotNull($normalJob);
    $jobs->fail($normal, 'обычная ошибка', null, (string) $normalJob['locked_by'], (string) $normalJob['lease_token']);

    TestCase::assertSame(1, $jobs->retryAllFailed('dead', false));
    TestCase::assertSame(1, $jobs->stats()['dead']);

    TestCase::assertSame(1, $jobs->retryAllFailed('dead', true));
    TestCase::assertSame(0, $jobs->stats()['dead']);
});

test('События: дубликаты отбрасываются по event_key', static function (): void {
    $db = freshTestDb();
    $events = new EventRepository($db);

    $first = $events->store('b24', 'b24:ONCRMDEALUPDATE:shipment:1:123', 'ONCRMDEALUPDATE', 'shipment', '1', ['a' => 1]);
    $second = $events->store('b24', 'b24:ONCRMDEALUPDATE:shipment:1:123', 'ONCRMDEALUPDATE', 'shipment', '1', ['a' => 1]);

    TestCase::assertNotNull($first);
    TestCase::assertNull($second);
    TestCase::assertSame(1, $events->stats()['new']);
});

test('Идемпотентность: повторный ответ не перезаписывается', static function (): void {
    $db = freshTestDb();
    $repo = new IdempotencyRepository($db);

    $repo->put('key-1', ['id' => 'first']);
    $repo->put('key-1', ['id' => 'second']);

    TestCase::assertSame(['id' => 'first'], $repo->get('key-1'));
});
