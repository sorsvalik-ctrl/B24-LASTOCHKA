<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Lastochka\EventNormalizer;
use Firmova\LastochkaB24\Lastochka\MockApiClient;
use Firmova\LastochkaB24\Queue\Worker;
use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Sync\ConflictResolver;
use Firmova\LastochkaB24\Sync\Mapper;
use Firmova\LastochkaB24\Sync\SyncEngine;
use Firmova\LastochkaB24\Tests\Support\FakeB24Gateway;

/**
 * Полный снимок: инфраструктура теста.
 *
 * @return array{
 *   engine: SyncEngine,
 *   b24: FakeB24Gateway,
 *   lastochka: MockApiClient,
 *   db: \Firmova\LastochkaB24\Storage\Database,
 *   jobs: JobRepository,
 *   events: EventRepository,
 *   normalizer: EventNormalizer
 * }
 */
function fullSnapshotSetup(): array
{
    $db = freshTestDb();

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
        new IdempotencyRepository($db)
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
    ];
}

/**
 * @param array<string, mixed> $ctx
 * @param array<string, mixed> $payload
 * @return array{event: array<string, mixed>, accepted: array<string, mixed>}
 */
function fullSnapshotAccept(array $ctx, array $payload): array
{
    $error = $ctx['normalizer']->validateEnvelope($payload);
    TestCase::assertNull($error, 'конверт должен быть валидным');

    $event = $ctx['normalizer']->normalize($payload);
    TestCase::assertNotNull($event);

    $job = $ctx['engine']->planLastochkaPayload([
        'entity_type' => $event['entity_type'],
        'entity_id' => $event['entity_id'],
        'action' => $event['action'],
        'version' => $event['version'],
        'event_at' => $event['occurred_at'],
        'payload' => $payload['data'],
    ]);

    $accepted = $ctx['events']->accept(
        'lastochka',
        'lastochka:event:' . $event['event_id'],
        $event['event'],
        $event['entity_type'],
        $event['entity_id'],
        $payload,
        $job
    );

    return ['event' => $event, 'accepted' => $accepted];
}

/**
 * @param array<string, mixed> $ctx
 * @return array{processed: int, done: int, retried: int, dead: int}
 */
function fullSnapshotRunWorker(array $ctx, int $limit = 20): array
{
    $worker = new Worker(
        $ctx['jobs'],
        new IdempotencyRepository($ctx['db']),
        $ctx['engine'],
        new Config(['sync' => ['retention_days' => 14], 'queue' => ['lease_seconds' => 900]]),
        new Logger('test', null, 'error'),
        null,
        $ctx['events']
    );

    return $worker->runOnce($limit);
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function companySnapshot(array $overrides = []): array
{
    return array_merge([
        'id' => '7',
        'name' => 'ООО Ромашка',
        'status' => 'active',
        'inn' => '0123456789',
        'kpp' => '012345678',
        'contract' => 'Договор №15 от 2026-01-10',
        'address' => 'г. Москва, ул. Ленина, д. 1',
    ], $overrides);
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function contactSnapshot(array $overrides = []): array
{
    return array_merge([
        'id' => '7',
        'last_name' => 'Петров',
        'first_name' => 'Иван',
        'middle_name' => 'Сергеевич',
        'position' => null,
        'phone' => '+79001234567',
        'email' => 'ivan@example.com',
        'company_id' => '7',
    ], $overrides);
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function shipmentSnapshot(array $overrides = []): array
{
    return array_merge([
        'id' => '15',
        'number' => 'LS42',
        'client_id' => '7',
        'batch_number' => 3,
        'transport_company' => 'CDEK',
        'route' => 'Брест - Москва - Казань',
        'weight' => 1.5,
        'amount' => 120.5,
        'currency' => 'RUB',
        'status' => 'В Пути',
    ], $overrides);
}

/**
 * @param array<string, mixed> $data
 * @return array<string, mixed>
 */
function fullSnapshotEnvelope(string $entityType, string $event, string $eventId, string $timestamp, array $data): array
{
    return [
        'entity_type' => $entityType,
        'event' => $event,
        'event_id' => $eventId,
        'timestamp' => $timestamp,
        'data' => $data,
    ];
}

test('Полный снимок: created компании создаёт компанию в B24 и сохраняет внешний ID', static function (): void {
    $ctx = fullSnapshotSetup();
    $payload = fullSnapshotEnvelope('company', 'created', '5d0c7b9e-3a41-5f0e-9c2b-6e1f4a8d7c30', '2026-12-10T07:08:00Z', companySnapshot());

    $result = fullSnapshotAccept($ctx, $payload);
    TestCase::assertSame('accepted', $result['accepted']['status']);
    TestCase::assertSame('counterparty', $result['event']['entity_type']);
    TestCase::assertSame('add', $result['event']['action']);

    $stats = fullSnapshotRunWorker($ctx);
    TestCase::assertSame(1, $stats['done']);

    $companies = $ctx['b24']->dump()['counterparty'] ?? [];
    TestCase::assertCount(1, $companies);
    $company = array_values($companies)[0];

    TestCase::assertSame('ООО Ромашка', $company['TITLE']);
    TestCase::assertSame('active', $company['UF_CRM_CLIENT_STATUS']);
    TestCase::assertSame('0123456789', $company['UF_CRM_INN']);
    TestCase::assertSame('012345678', $company['UF_CRM_KPP']);
    TestCase::assertSame('Договор №15 от 2026-01-10', $company['UF_CRM_CONTRACT']);
    TestCase::assertSame('г. Москва, ул. Ленина, д. 1', $company['UF_CRM_ADDRESS']);
    TestCase::assertSame('7', $company['UF_CRM_LASTOCHKA_ID']);

    $map = $ctx['db']->fetch(
        'SELECT * FROM entity_map WHERE entity_type = :type AND lastochka_id = :id',
        ['type' => 'counterparty', 'id' => '7']
    );
    TestCase::assertNotNull($map);
    TestCase::assertSame((string) $company['ID'], (string) $map['b24_id']);
    TestCase::assertSame('2026-12-10T07:08:00.000000Z', $map['lastochka_event_at']);
});

test('Полный снимок: created контакта связывает его с компанией и допускает совпадение ID', static function (): void {
    $ctx = fullSnapshotSetup();

    fullSnapshotAccept($ctx, fullSnapshotEnvelope('company', 'created', 'evt-company-7', '2026-12-10T07:08:00Z', companySnapshot()));
    fullSnapshotRunWorker($ctx);

    $companyB24Id = (string) array_values($ctx['b24']->dump()['counterparty'])[0]['ID'];

    $contactPayload = fullSnapshotEnvelope('contact', 'created', 'a81e2c44-0b7d-5d19-8f63-1c9e5b2a7d04', '2026-12-10T07:09:00Z', contactSnapshot());
    $accepted = fullSnapshotAccept($ctx, $contactPayload);
    TestCase::assertSame('accepted', $accepted['accepted']['status']);

    $stats = fullSnapshotRunWorker($ctx);
    TestCase::assertSame(1, $stats['done']);

    $contacts = $ctx['b24']->dump()['contact'] ?? [];
    TestCase::assertCount(1, $contacts);
    $contact = array_values($contacts)[0];

    TestCase::assertSame('Петров', $contact['LAST_NAME']);
    TestCase::assertSame('Иван', $contact['NAME']);
    TestCase::assertSame('Сергеевич', $contact['SECOND_NAME']);
    TestCase::assertSame('', $contact['POST'], 'null очищает поле');
    TestCase::assertSame([['VALUE' => '+79001234567', 'VALUE_TYPE' => 'WORK']], $contact['PHONE']);
    TestCase::assertSame([['VALUE' => 'ivan@example.com', 'VALUE_TYPE' => 'WORK']], $contact['EMAIL']);
    TestCase::assertSame($companyB24Id, $contact['COMPANY_ID']);
    TestCase::assertSame('7', $contact['UF_CRM_LASTOCHKA_COMPANY_ID']);
    TestCase::assertSame('7', $contact['UF_CRM_LASTOCHKA_ID']);

    // Одинаковые ID у company и contact допустимы: карта различает тип.
    $maps = $ctx['db']->fetchAll(
        "SELECT entity_type, lastochka_id FROM entity_map WHERE lastochka_id = '7' ORDER BY entity_type"
    );
    TestCase::assertCount(2, $maps);
    TestCase::assertSame('contact', $maps[0]['entity_type']);
    TestCase::assertSame('counterparty', $maps[1]['entity_type']);
});

test('Полный снимок: created отправки связывает её с компанией', static function (): void {
    $ctx = fullSnapshotSetup();

    fullSnapshotAccept($ctx, fullSnapshotEnvelope('company', 'created', 'evt-company-7', '2026-12-10T07:08:00Z', companySnapshot()));
    fullSnapshotRunWorker($ctx);
    $companyB24Id = (string) array_values($ctx['b24']->dump()['counterparty'])[0]['ID'];

    $shipmentPayload = fullSnapshotEnvelope('shipment', 'created', 'c3f9a1d2-7e55-5b08-a4c6-0d8e2f1b9a77', '2026-12-10T07:12:00Z', shipmentSnapshot());
    $accepted = fullSnapshotAccept($ctx, $shipmentPayload);
    TestCase::assertSame('accepted', $accepted['accepted']['status']);

    $stats = fullSnapshotRunWorker($ctx);
    TestCase::assertSame(1, $stats['done']);

    $shipments = $ctx['b24']->dump()['shipment'] ?? [];
    TestCase::assertCount(1, $shipments);
    $shipment = array_values($shipments)[0];

    TestCase::assertSame($companyB24Id, $shipment['COMPANY_ID']);
    TestCase::assertSame('7', $shipment['UF_CRM_LASTOCHKA_CLIENT_ID']);
    TestCase::assertSame('15', $shipment['UF_CRM_LASTOCHKA_SHIPMENT_ID']);
    TestCase::assertSame('LS42', $shipment['UF_CRM_SHIPMENT_NUMBER']);
    TestCase::assertSame('3', $shipment['UF_CRM_BATCH_NUMBER']);
    TestCase::assertSame('CDEK', $shipment['UF_CRM_CARRIER_ID']);
    TestCase::assertSame('Брест - Москва - Казань', $shipment['UF_CRM_ROUTE']);
    TestCase::assertSame(1.5, $shipment['UF_CRM_WEIGHT_KG']);
    TestCase::assertSame(120.5, $shipment['OPPORTUNITY']);
    TestCase::assertSame('RUB', $shipment['CURRENCY_ID']);
    TestCase::assertSame('C2:EXECUTING', $shipment['STAGE_ID']);
});

test('Полный снимок: статус «Принят» создаёт сделку на стадии C2:NEW', static function (): void {
    $ctx = fullSnapshotSetup();

    fullSnapshotAccept($ctx, fullSnapshotEnvelope('company', 'created', 'evt-company-7', '2026-12-10T07:08:00Z', companySnapshot()));
    fullSnapshotRunWorker($ctx);

    fullSnapshotAccept($ctx, fullSnapshotEnvelope(
        'shipment',
        'created',
        'evt-shipment-accepted',
        '2026-12-10T07:12:00Z',
        shipmentSnapshot(['status' => 'Принят'])
    ));
    $stats = fullSnapshotRunWorker($ctx);
    TestCase::assertSame(1, $stats['done']);

    $shipment = array_values($ctx['b24']->dump()['shipment'])[0];
    TestCase::assertSame('C2:NEW', $shipment['STAGE_ID']);
});

test('Полный снимок: updated компании обновляет поля и сохраняет отсутствующие', static function (): void {
    $ctx = fullSnapshotSetup();

    fullSnapshotAccept($ctx, fullSnapshotEnvelope('company', 'created', 'evt-company-created', '2026-12-10T07:08:00Z', companySnapshot()));
    fullSnapshotRunWorker($ctx);

    $update = companySnapshot([
        'name' => 'ООО Ромашка Плюс',
        'status' => 'blocked',
        'contract' => 'Договор №16',
    ]);
    unset($update['address']);

    fullSnapshotAccept($ctx, fullSnapshotEnvelope('company', 'updated', 'evt-company-updated', '2026-12-10T07:30:00Z', $update));
    $stats = fullSnapshotRunWorker($ctx);
    TestCase::assertSame(1, $stats['done']);

    $company = array_values($ctx['b24']->dump()['counterparty'])[0];
    TestCase::assertSame('ООО Ромашка Плюс', $company['TITLE']);
    TestCase::assertSame('blocked', $company['UF_CRM_CLIENT_STATUS']);
    TestCase::assertSame('Договор №16', $company['UF_CRM_CONTRACT']);
    TestCase::assertSame('г. Москва, ул. Ленина, д. 1', $company['UF_CRM_ADDRESS'], 'отсутствующее поле сохраняется');
    TestCase::assertSame('0123456789', $company['UF_CRM_INN'], 'отсутствующий ИНН сохраняется');
});

test('Полный снимок: updated контакта очищает null и сохраняет отсутствующее поле', static function (): void {
    $ctx = fullSnapshotSetup();

    fullSnapshotAccept($ctx, fullSnapshotEnvelope('company', 'created', 'evt-company-7', '2026-12-10T07:08:00Z', companySnapshot()));
    fullSnapshotRunWorker($ctx);

    fullSnapshotAccept($ctx, fullSnapshotEnvelope('contact', 'created', 'evt-contact-created', '2026-12-10T07:09:00Z', contactSnapshot(['position' => 'Логист'])));
    fullSnapshotRunWorker($ctx);

    $update = contactSnapshot(['middle_name' => null]);
    unset($update['position']);

    fullSnapshotAccept($ctx, fullSnapshotEnvelope('contact', 'updated', 'evt-contact-updated', '2026-12-10T07:40:00Z', $update));
    $stats = fullSnapshotRunWorker($ctx);
    TestCase::assertSame(1, $stats['done']);

    $contact = array_values($ctx['b24']->dump()['contact'])[0];
    TestCase::assertSame('', $contact['SECOND_NAME'], 'null очищает отчество');
    TestCase::assertSame('Логист', $contact['POST'], 'отсутствующая должность сохраняется');
    TestCase::assertSame('Петров', $contact['LAST_NAME']);
});

test('Полный снимок: updated компании очищает поле через null', static function (): void {
    $ctx = fullSnapshotSetup();

    fullSnapshotAccept($ctx, fullSnapshotEnvelope('company', 'created', 'evt-company-created', '2026-12-10T07:08:00Z', companySnapshot()));
    fullSnapshotRunWorker($ctx);

    $update = companySnapshot(['contract' => null]);
    fullSnapshotAccept($ctx, fullSnapshotEnvelope('company', 'updated', 'evt-company-null', '2026-12-10T07:45:00Z', $update));
    fullSnapshotRunWorker($ctx);

    $company = array_values($ctx['b24']->dump()['counterparty'])[0];
    TestCase::assertSame('', $company['UF_CRM_CONTRACT']);
    TestCase::assertSame('ООО Ромашка', $company['TITLE']);
});

test('Полный снимок: updated отправки обновляет проекцию', static function (): void {
    $ctx = fullSnapshotSetup();

    fullSnapshotAccept($ctx, fullSnapshotEnvelope('company', 'created', 'evt-company-7', '2026-12-10T07:08:00Z', companySnapshot()));
    fullSnapshotRunWorker($ctx);

    fullSnapshotAccept($ctx, fullSnapshotEnvelope('shipment', 'created', 'evt-shipment-created', '2026-12-10T07:12:00Z', shipmentSnapshot()));
    fullSnapshotRunWorker($ctx);

    $update = shipmentSnapshot([
        'route' => 'Брест - Москва',
        'weight' => 2.5,
        'status' => 'Завершен',
    ]);
    fullSnapshotAccept($ctx, fullSnapshotEnvelope('shipment', 'updated', 'evt-shipment-updated', '2026-12-10T08:00:00Z', $update));
    $stats = fullSnapshotRunWorker($ctx);
    TestCase::assertSame(1, $stats['done']);

    $shipment = array_values($ctx['b24']->dump()['shipment'])[0];
    TestCase::assertSame('Брест - Москва', $shipment['UF_CRM_ROUTE']);
    TestCase::assertSame(2.5, $shipment['UF_CRM_WEIGHT_KG']);
    TestCase::assertSame('C2:WON', $shipment['STAGE_ID']);
});

test('Полный снимок: повторная доставка event_id не создаёт вторую задачу и дубль', static function (): void {
    $ctx = fullSnapshotSetup();
    $payload = fullSnapshotEnvelope('company', 'created', 'evt-company-repeat', '2026-12-10T07:08:00Z', companySnapshot());

    $first = fullSnapshotAccept($ctx, $payload);
    $second = fullSnapshotAccept($ctx, $payload);

    TestCase::assertSame('accepted', $first['accepted']['status']);
    TestCase::assertSame('duplicate', $second['accepted']['status']);
    TestCase::assertCount(1, $ctx['db']->fetchAll('SELECT * FROM jobs'));
    TestCase::assertCount(1, $ctx['db']->fetchAll('SELECT * FROM events'));

    fullSnapshotRunWorker($ctx);
    TestCase::assertCount(1, $ctx['b24']->dump()['counterparty']);

    $third = fullSnapshotAccept($ctx, $payload);
    TestCase::assertSame('duplicate', $third['accepted']['status']);
    TestCase::assertCount(1, $ctx['db']->fetchAll('SELECT * FROM jobs'));
});

test('Полный снимок: событие с более старым timestamp не перезаписывает актуальное', static function (): void {
    $ctx = fullSnapshotSetup();

    $newer = $ctx['engine']->syncFromLastochkaPayload(
        'counterparty',
        companySnapshot(['name' => 'Актуальное']),
        'test-newer',
        'created',
        null,
        '2026-12-10T08:00:00Z'
    );
    TestCase::assertSame('created', $newer['action']);

    $stale = $ctx['engine']->syncFromLastochkaPayload(
        'counterparty',
        companySnapshot(['name' => 'Устаревшее']),
        'test-stale',
        'updated',
        null,
        '2026-12-10T07:00:00Z'
    );

    TestCase::assertSame('skipped', $stale['status']);
    TestCase::assertSame('stale_event', $stale['reason']);
    TestCase::assertSame('Актуальное', array_values($ctx['b24']->dump()['counterparty'])[0]['TITLE']);
});

test('Полный снимок: одинаковый timestamp с разными данными не перезаписывает состояние', static function (): void {
    $ctx = fullSnapshotSetup();

    $first = $ctx['engine']->syncFromLastochkaPayload(
        'counterparty',
        companySnapshot(['name' => 'Первое']),
        'test-equal-1',
        'created',
        null,
        '2026-12-10T08:00:00Z'
    );
    TestCase::assertSame('created', $first['action']);

    $second = $ctx['engine']->syncFromLastochkaPayload(
        'counterparty',
        companySnapshot(['name' => 'Второе']),
        'test-equal-2',
        'updated',
        null,
        '2026-12-10T08:00:00Z'
    );

    TestCase::assertSame('skipped', $second['status']);
    TestCase::assertSame('ambiguous_event_order', $second['reason']);
    TestCase::assertSame('Первое', array_values($ctx['b24']->dump()['counterparty'])[0]['TITLE']);
});

test('Полный снимок: более новый timestamp применяется', static function (): void {
    $ctx = fullSnapshotSetup();

    $ctx['engine']->syncFromLastochkaPayload(
        'counterparty',
        companySnapshot(['name' => 'Первое']),
        'test-new-1',
        'created',
        null,
        '2026-12-10T08:00:00Z'
    );

    $result = $ctx['engine']->syncFromLastochkaPayload(
        'counterparty',
        companySnapshot(['name' => 'Второе']),
        'test-new-2',
        'updated',
        null,
        '2026-12-10T08:00:01Z'
    );

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('updated', $result['action']);
    TestCase::assertSame('Второе', array_values($ctx['b24']->dump()['counterparty'])[0]['TITLE']);
});

test('Полный снимок: deleted принимается, но удаление не распространяется', static function (): void {
    $ctx = fullSnapshotSetup();

    fullSnapshotAccept($ctx, fullSnapshotEnvelope('company', 'created', 'evt-company-created', '2026-12-10T07:08:00Z', companySnapshot()));
    fullSnapshotRunWorker($ctx);

    $deleted = fullSnapshotEnvelope('company', 'deleted', 'evt-company-deleted', '2026-12-10T08:00:00Z', ['id' => '7']);
    $accepted = fullSnapshotAccept($ctx, $deleted);
    TestCase::assertSame('accepted', $accepted['accepted']['status']);

    $stats = fullSnapshotRunWorker($ctx);
    TestCase::assertSame(1, $stats['done']);
    TestCase::assertCount(1, $ctx['b24']->dump()['counterparty']);

    $result = $ctx['engine']->syncFromLastochkaPayload('counterparty', ['id' => '7'], 'test-delete', 'delete', null, '2026-12-10T08:00:00Z');
    TestCase::assertSame('skipped', $result['status']);
    TestCase::assertSame('delete_not_supported', $result['reason']);
});

test('Полный снимок: невалидный entity_type отклоняется', static function (): void {
    $normalizer = new EventNormalizer();

    $error = $normalizer->validateEnvelope([
        'entity_type' => 'invoice',
        'event' => 'created',
        'event_id' => 'evt-1',
        'timestamp' => '2026-12-10T07:08:00Z',
        'data' => ['id' => '1'],
    ]);

    TestCase::assertSame('invalid_entity_type', $error);
});

test('Полный снимок: невалидный event отклоняется', static function (): void {
    $normalizer = new EventNormalizer();

    $error = $normalizer->validateEnvelope([
        'entity_type' => 'company',
        'event' => 'archived',
        'event_id' => 'evt-1',
        'timestamp' => '2026-12-10T07:08:00Z',
        'data' => companySnapshot(),
    ]);

    TestCase::assertSame('invalid_event', $error);
});

test('Полный снимок: невалидный data отклоняется', static function (): void {
    $normalizer = new EventNormalizer();

    TestCase::assertSame('invalid_data', $normalizer->validateEnvelope([
        'entity_type' => 'company',
        'event' => 'created',
        'event_id' => 'evt-1',
        'timestamp' => '2026-12-10T07:08:00Z',
        'data' => [],
    ]));

    TestCase::assertSame('invalid_data', $normalizer->validateEnvelope([
        'entity_type' => 'company',
        'event' => 'created',
        'event_id' => 'evt-1',
        'timestamp' => '2026-12-10T07:08:00Z',
        'data' => 'not-an-object',
    ]));
});

test('Полный снимок: timestamp без часового пояса отклоняется', static function (): void {
    $normalizer = new EventNormalizer();

    $error = $normalizer->validateEnvelope([
        'entity_type' => 'company',
        'event' => 'created',
        'event_id' => 'evt-1',
        'timestamp' => '2026-12-10T07:08:00',
        'data' => companySnapshot(),
    ]);

    TestCase::assertSame('invalid_timestamp', $error);
});

test('Полный снимок: некорректные типы полей отклоняются', static function (): void {
    $normalizer = new EventNormalizer();

    TestCase::assertSame('invalid_field_type:batch_number', $normalizer->validateEnvelope([
        'entity_type' => 'shipment',
        'event' => 'created',
        'event_id' => 'evt-shipment',
        'timestamp' => '2026-12-10T07:08:00Z',
        'data' => shipmentSnapshot(['batch_number' => '3']),
    ]));

    TestCase::assertSame('invalid_field_type:weight', $normalizer->validateEnvelope([
        'entity_type' => 'shipment',
        'event' => 'created',
        'event_id' => 'evt-shipment',
        'timestamp' => '2026-12-10T07:08:00Z',
        'data' => shipmentSnapshot(['weight' => '1.5']),
    ]));

    TestCase::assertSame('invalid_field_type:middle_name', $normalizer->validateEnvelope([
        'entity_type' => 'contact',
        'event' => 'created',
        'event_id' => 'evt-contact',
        'timestamp' => '2026-12-10T07:08:00Z',
        'data' => contactSnapshot(['middle_name' => 123]),
    ]));

    TestCase::assertSame('missing_field:phone', $normalizer->validateEnvelope([
        'entity_type' => 'contact',
        'event' => 'created',
        'event_id' => 'evt-contact',
        'timestamp' => '2026-12-10T07:08:00Z',
        'data' => array_diff_key(contactSnapshot(), ['phone' => true]),
    ]));

    TestCase::assertSame('missing_field:name', $normalizer->validateEnvelope([
        'entity_type' => 'company',
        'event' => 'created',
        'event_id' => 'evt-company',
        'timestamp' => '2026-12-10T07:08:00Z',
        'data' => companySnapshot(['name' => null]),
    ]));
});

test('Полный снимок: валидный конверт не возвращает ошибку', static function (): void {
    $normalizer = new EventNormalizer();

    TestCase::assertNull($normalizer->validateEnvelope(fullSnapshotEnvelope(
        'company',
        'created',
        'evt-valid',
        '2026-12-10T07:08:00Z',
        companySnapshot()
    )));

    TestCase::assertNull($normalizer->validateEnvelope(fullSnapshotEnvelope(
        'contact',
        'updated',
        'evt-valid-contact',
        '2026-12-10T07:08:00+03:00',
        contactSnapshot()
    )));

    TestCase::assertNull($normalizer->validateEnvelope(fullSnapshotEnvelope(
        'shipment',
        'deleted',
        'evt-valid-shipment',
        '2026-12-10T07:08:00Z',
        ['id' => '15']
    )));
});
