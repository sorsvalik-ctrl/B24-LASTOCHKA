<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Sync\Mapper;
use Firmova\LastochkaB24\Sync\Schema;

test('Сохранённый ответ идемпотентности не вызывает повторный create', static function (): void {
    [$engine, $b24, $lastochka, $db] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    /** @var array<string, mixed> $mapping */
    $mapping = require APP_ROOT . '/config/mapping.php';
    $mapper = new Mapper($mapping);
    $canonical = $mapper->toCanonical('counterparty', b24Company(), 'b24');
    $hash = Schema::hash('counterparty', $canonical);
    $key = hash('sha256', implode(':', ['b24_to_lastochka', 'counterparty', '101', $hash]));

    $idempotency = new IdempotencyRepository($db);
    $idempotency->put($key, ['id' => 'cached-1', 'name' => 'Из кеша']);

    $result = $engine->syncFromB24('counterparty', '101');

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('created', $result['action']);
    TestCase::assertSame('cached-1', $result['lastochka_id']);

    foreach ($lastochka->calls() as $call) {
        TestCase::assertFalse(($call['method'] ?? '') === 'create', 'create не должен вызываться');
    }
});
