<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Bitrix24\GatewayInterface;
use Firmova\LastochkaB24\Lastochka\MockApiClient;
use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Repository\CursorRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\LockRepository;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Sync\ConflictResolver;
use Firmova\LastochkaB24\Sync\Mapper;
use Firmova\LastochkaB24\Sync\SyncEngine;
use Firmova\LastochkaB24\Sync\SyncException;
use Firmova\LastochkaB24\Tests\Support\FakeB24Gateway;

require dirname(__DIR__, 2) . '/bootstrap.php';
require dirname(__DIR__) . '/Support/FakeB24Gateway.php';

/**
 * Замедляет B24 fetch, чтобы встречные процессы гарантированно пересеклись
 * по времени и проверили единую блокировку сущности.
 */
final class SlowB24Gateway implements GatewayInterface
{
    public function __construct(
        private readonly FakeB24Gateway $inner,
        private readonly int $delayMicroseconds = 2_000_000
    ) {
    }

    public function fetch(string $entityType, string $id): ?array
    {
        usleep($this->delayMicroseconds);

        return $this->inner->fetch($entityType, $id);
    }

    public function create(string $entityType, array $fields): string
    {
        return $this->inner->create($entityType, $fields);
    }

    public function update(string $entityType, string $id, array $fields): void
    {
        $this->inner->update($entityType, $id, $fields);
    }

    public function delete(string $entityType, string $id): void
    {
        $this->inner->delete($entityType, $id);
    }

    public function listChanged(
        string $entityType,
        string $since,
        array $select = [],
        int $limit = 50,
        ?string $afterId = null
    ): array {
        return $this->inner->listChanged($entityType, $since, $select, $limit, $afterId);
    }

    public function findByFields(string $entityType, array $criteria): ?array
    {
        return $this->inner->findByFields($entityType, $criteria);
    }

    public function ping(): bool
    {
        return $this->inner->ping();
    }

    public function matchesScope(string $entityType, array $entity): bool
    {
        return $this->inner->matchesScope($entityType, $entity);
    }

    public function seed(string $entityType, string $id, array $fields): void
    {
        $this->inner->seed($entityType, $id, $fields);
    }
}

$dsn = (string) ($argv[1] ?? '');
$direction = (string) ($argv[2] ?? '');
$barrier = (string) ($argv[3] ?? '');

if ($dsn === '' || !in_array($direction, ['b24', 'lastochka'], true)) {
    fwrite(STDERR, "usage: sync_entity.php <dsn> <b24|lastochka> <barrier_file>\n");
    exit(2);
}

$db = new Database($dsn);

$config = new Config([
    'sync' => [
        'entities' => ['counterparty'],
        'direction' => ['counterparty' => 'both'],
        'create_from' => ['counterparty' => 'both'],
        'conflict' => ['counterparty' => ['strategy' => 'newest_wins', 'field_owners' => []]],
        'batch_size' => 50,
        'retention_days' => 14,
        'lock_ttl_seconds' => 600,
    ],
]);

$b24 = new SlowB24Gateway(new FakeB24Gateway());
$b24->seed('counterparty', '101', [
    'ID' => '101',
    'TITLE' => 'ООО «Ромашка»',
    'UF_CRM_CLIENT_STATUS' => 'active',
    'UF_CRM_INN' => '7701234567',
    'DATE_MODIFY' => '2026-12-01T11:00:00+03:00',
    'UF_CRM_LASTOCHKA_ID' => 'LO-1',
]);

$lastochka = new MockApiClient();
$lastochka->seed('counterparty', [
    'id' => 'LO-1',
    'name' => 'ООО «Ромашка»',
    'status' => 'active',
    'inn' => '7701234567',
    'external_id' => '101',
    'updated_at' => '2026-12-02T10:00:00Z',
]);

/** @var array<string, mixed> $mapping */
$mapping = require APP_ROOT . '/config/mapping.php';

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
    new LockRepository($db)
);

// Стартовый барьер: оба процесса начинают одновременно.
if ($barrier !== '') {
    file_put_contents($barrier . '.' . $direction . '.ready', '1');
}

while ($barrier !== '' && !file_exists($barrier)) {
    usleep(1000);
}

try {
    $result = $direction === 'b24'
        ? $engine->syncFromB24('counterparty', '101')
        : $engine->syncFromLastochka('counterparty', 'LO-1');

    fwrite(STDOUT, json_encode([
        'direction' => $direction,
        'status' => $result['status'],
        'action' => $result['action'] ?? null,
    ], JSON_UNESCAPED_UNICODE) . PHP_EOL);
} catch (SyncException $e) {
    if (str_contains($e->getMessage(), 'уже синхронизируется')
        || str_contains($e->getMessage(), 'Блокировка')
    ) {
        fwrite(STDOUT, json_encode([
            'direction' => $direction,
            'status' => 'locked',
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL);
        exit(0);
    }

    fwrite(STDERR, $e::class . ': ' . $e->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, $e::class . ': ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
