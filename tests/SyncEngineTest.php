<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Lastochka\MockApiClient;
use Firmova\LastochkaB24\Queue\Worker;
use Firmova\LastochkaB24\Storage\Repository\CursorRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Sync\ConflictResolver;
use Firmova\LastochkaB24\Sync\Mapper;
use Firmova\LastochkaB24\Sync\SyncEngine;
use Firmova\LastochkaB24\Tests\Support\FakeB24Gateway;

/**
 * @return array{0: SyncEngine, 1: FakeB24Gateway, 2: MockApiClient, 3: \Firmova\LastochkaB24\Storage\Database}
 */
function makeSyncEngine(
    string $shipmentDirection = 'both',
    string $shipmentCreateFrom = 'both',
    ?\Firmova\LastochkaB24\Lastochka\ClientInterface $lastochkaClient = null,
    ?\Firmova\LastochkaB24\Storage\Repository\LockRepository $locks = null,
    ?\Firmova\LastochkaB24\Storage\Repository\ConflictLogRepository $conflictLog = null
): array
{
    $db = freshTestDb();

    $config = new Config([
        'sync' => [
            'entities' => ['counterparty', 'contact', 'shipment'],
            'direction' => [
                'counterparty' => 'both',
                'contact' => 'both',
                'shipment' => $shipmentDirection,
                'payment' => 'off',
            ],
            'create_from' => [
                'counterparty' => 'both',
                'contact' => 'both',
                'shipment' => $shipmentCreateFrom,
                'payment' => 'lastochka',
            ],
            'conflict' => [
                'counterparty' => [
                    'strategy' => 'newest_wins',
                    'field_owners' => ['inn' => 'b24', 'kpp' => 'b24'],
                ],
                'contact' => ['strategy' => 'newest_wins', 'field_owners' => []],
                'shipment' => [
                    'strategy' => 'newest_wins',
                    'field_owners' => [
                        'number' => 'b24',
                        'amount' => 'b24',
                        'currency' => 'b24',
                        'clientB24Id' => 'b24',
                        'route' => 'b24',
                        'weightKg' => 'b24',
                        'status' => 'lastochka',
                    ],
                ],
                'payment' => ['strategy' => 'newest_wins', 'field_owners' => []],
            ],
            'pull_overlap_seconds' => 120,
            'initial_lookback_days' => 7,
            'batch_size' => 50,
            'retention_days' => 14,
            'default_currency' => 'BYN',
        ],
    ]);

    $b24 = new FakeB24Gateway();
    $lastochka = $lastochkaClient ?? new MockApiClient();

    /** @var array<string, mixed> $mapping */
    $mapping = require APP_ROOT . '/config/mapping.php';
    $mapper = new Mapper($mapping);

    $engine = new SyncEngine(
        $config,
        $b24,
        $lastochka,
        $mapper,
        new MapRepository($db),
        new CursorRepository($db),
        new JobRepository($db),
        new SyncLogRepository($db),
        new ConflictResolver($config->section('sync.conflict')),
        new Logger('test', null, 'error'),
        new IdempotencyRepository($db),
        $locks,
        $conflictLog
    );

    return [$engine, $b24, $lastochka, $db];
}

test('Синхронизация компании из Битрикс24 в «Ласточку»', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $result = $engine->syncFromB24('counterparty', '101');

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('created', $result['action']);

    $lastochkaId = (string) $result['lastochka_id'];
    $dump = $lastochka->dump();

    TestCase::assertSame('ООО «Ромашка»', $dump['counterparty'][$lastochkaId]['name']);
    TestCase::assertSame('7701234567', $dump['counterparty'][$lastochkaId]['inn']);
    TestCase::assertSame('active', $dump['counterparty'][$lastochkaId]['status']);
    TestCase::assertSame('101', $dump['counterparty'][$lastochkaId]['external_id']);
});

test('Повторное событие из Битрикс24 не создаёт дубль', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $engine->syncFromB24('counterparty', '101');
    $result = $engine->syncFromB24('counterparty', '101');

    TestCase::assertSame('skipped', $result['status']);
    TestCase::assertSame('no_changes', $result['reason']);
    TestCase::assertCount(1, $lastochka->dump()['counterparty']);
});

test('Изменение компании в Битрикс24 обновляет «Ласточку»', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $created = $engine->syncFromB24('counterparty', '101');
    $lastochkaId = (string) $created['lastochka_id'];

    $b24->update('counterparty', '101', ['TITLE' => 'ООО «Ромашка Плюс»']);
    $result = $engine->syncFromB24('counterparty', '101');

    TestCase::assertSame('updated', $result['action']);
    TestCase::assertSame('ООО «Ромашка Плюс»', $lastochka->dump()['counterparty'][$lastochkaId]['name']);
});

test('Эхо-событие из «Ласточки» после записи не откатывает данные', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $created = $engine->syncFromB24('counterparty', '101');
    $lastochkaId = (string) $created['lastochka_id'];

    $result = $engine->syncFromLastochka('counterparty', $lastochkaId);

    TestCase::assertSame('skipped', $result['status']);
    TestCase::assertSame('no_changes', $result['reason']);
});

test('Синхронизация компании из «Ласточки» в Битрикс24', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();

    $lastochka->seed('counterparty', [
        'id' => 'LO-EXT-1',
        'name' => 'ИП Иванов',
        'status' => 'active',
        'inn' => '770123456789',
        'kpp' => '770101001',
        'contract' => 'Д-2026/1',
        'address' => 'г. Минск, ул. Тестовая, 1',
        'updated_at' => '2026-12-02T10:00:00Z',
    ]);

    $result = $engine->syncFromLastochka('counterparty', 'LO-EXT-1');

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('created', $result['action']);

    $b24Id = (string) $result['b24_id'];
    $row = $b24->fetch('counterparty', $b24Id);

    TestCase::assertNotNull($row);
    TestCase::assertSame('ИП Иванов', $row['TITLE']);
    TestCase::assertSame('770123456789', $row['UF_CRM_INN']);
    TestCase::assertSame('770101001', $row['UF_CRM_KPP']);
    TestCase::assertSame('active', $row['UF_CRM_CLIENT_STATUS']);
    TestCase::assertSame('Д-2026/1', $row['UF_CRM_CONTRACT']);
    TestCase::assertSame('г. Минск, ул. Тестовая, 1', $row['UF_CRM_ADDRESS']);
});

test('Контакт из Битрикс24 связывается с компанией в «Ласточке»', static function (): void {
    [$engine, $b24, $lastochka, $db] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());
    $engine->syncFromB24('counterparty', '101');

    $map = $db->fetch(
        'SELECT * FROM entity_map WHERE entity_type = :type AND b24_id = :id',
        ['type' => 'counterparty', 'id' => '101']
    );
    TestCase::assertNotNull($map);
    $lastochkaCompanyId = (string) $map['lastochka_id'];

    $b24->seed('contact', '301', b24Contact());
    $result = $engine->syncFromB24('contact', '301');

    TestCase::assertSame('created', $result['action']);

    $contact = $lastochka->dump()['contact'][(string) $result['lastochka_id']];
    TestCase::assertSame('Иванов', $contact['last_name']);
    TestCase::assertSame('Иван', $contact['first_name']);
    TestCase::assertSame('Иванович', $contact['middle_name']);
    TestCase::assertSame('Логист', $contact['position']);
    TestCase::assertSame('+375291234567', $contact['phone']);
    TestCase::assertSame('ivanov@example.by', $contact['email']);
    TestCase::assertSame($lastochkaCompanyId, $contact['company_id']);
    TestCase::assertSame('101', $contact['company_external_id']);
});

test('Отправка из Битрикс24 связывается с клиентом в «Ласточке»', static function (): void {
    [$engine, $b24, $lastochka, $db] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());
    $engine->syncFromB24('counterparty', '101');

    $map = $db->fetch(
        'SELECT * FROM entity_map WHERE entity_type = :type AND b24_id = :id',
        ['type' => 'counterparty', 'id' => '101']
    );
    TestCase::assertNotNull($map);
    $lastochkaClientId = (string) $map['lastochka_id'];

    $b24->seed('shipment', '201', b24Shipment());
    $result = $engine->syncFromB24('shipment', '201');

    TestCase::assertSame('created', $result['action']);

    $shipment = $lastochka->dump()['shipment'][(string) $result['lastochka_id']];
    TestCase::assertSame('SH-201', $shipment['shipment_id']);
    TestCase::assertSame('201/12', $shipment['number']);
    TestCase::assertSame($lastochkaClientId, $shipment['client_id']);
    TestCase::assertSame('101', $shipment['client_external_id']);
    TestCase::assertSame('0012', $shipment['batch_number']);
    TestCase::assertSame('TK-7', $shipment['transport_company']);
    TestCase::assertSame('Минск → Москва', $shipment['route']);
    TestCase::assertSame(1250.5, $shipment['weight']);
    TestCase::assertSame(3200.5, $shipment['amount']);
    TestCase::assertSame('BYN', $shipment['currency']);
    TestCase::assertSame('В Пути', $shipment['status']);
    TestCase::assertSame('SH-100', $shipment['related_shipment_id']);
});

test('В режиме «создаёт Ласточка» событие сделки не создаёт отправку', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine('both', 'lastochka');
    $b24->seed('shipment', '201', b24Shipment());

    $result = $engine->syncFromB24('shipment', '201');

    TestCase::assertSame('skipped', $result['status']);
    TestCase::assertSame('create_not_allowed', $result['reason']);
    TestCase::assertTrue(!isset($lastochka->dump()['shipment']));
});

test('Отправка из «Ласточки» создаёт сделку в Битрикс24', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();

    $lastochka->seed('counterparty', [
        'id' => 'LO-COU-1',
        'name' => 'ООО «Ромашка»',
        'inn' => '7701234567',
        'status' => 'active',
        'updated_at' => '2026-12-02T10:00:00Z',
    ]);
    $companyResult = $engine->syncFromLastochka('counterparty', 'LO-COU-1');
    $b24CompanyId = (string) $companyResult['b24_id'];

    $lastochka->seed('shipment', [
        'id' => 'LO-SHP-1',
        'shipment_id' => 'SH-1',
        'number' => '1/26',
        'client_id' => 'LO-COU-1',
        'client_external_id' => $b24CompanyId,
        'batch_number' => '5',
        'carrier_id' => 'TK-1',
        'route' => 'Минск → Москва',
        'weight_kg' => 800.5,
        'amount' => 1500,
        'currency' => 'BYN',
        'status' => 'new',
        'related_shipment_id' => 'SH-0',
        'updated_at' => '2026-12-03T10:00:00Z',
    ]);

    $result = $engine->syncFromLastochka('shipment', 'LO-SHP-1');

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('created', $result['action']);

    $b24Id = (string) $result['b24_id'];
    $row = $b24->fetch('shipment', $b24Id);

    TestCase::assertNotNull($row);
    TestCase::assertSame($b24CompanyId, $row['COMPANY_ID']);
    TestCase::assertSame('SH-1', $row['UF_CRM_SHIPMENT_ID']);
    TestCase::assertSame('1/26', $row['UF_CRM_SHIPMENT_NUMBER']);
    TestCase::assertSame('5', $row['UF_CRM_BATCH_NUMBER']);
    TestCase::assertSame('TK-1', $row['UF_CRM_CARRIER_ID']);
    TestCase::assertSame('Минск → Москва', $row['UF_CRM_ROUTE']);
    TestCase::assertSame(800.5, $row['UF_CRM_WEIGHT_KG']);
    TestCase::assertSame(1500.0, $row['OPPORTUNITY']);
    TestCase::assertSame('BYN', $row['CURRENCY_ID']);
    TestCase::assertSame('C2:NEW', $row['STAGE_ID']);
    TestCase::assertSame('SH-0', $row['UF_CRM_RELATED_SHIPMENT_ID']);
    TestCase::assertSame('Минск → Москва', $row['TITLE']);
});

test('Изменение статуса отправки в «Ласточке» обновляет сделку', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();

    $lastochka->seed('counterparty', [
        'id' => 'LO-COU-1',
        'name' => 'ООО «Ромашка»',
        'updated_at' => '2026-12-02T10:00:00Z',
    ]);
    $engine->syncFromLastochka('counterparty', 'LO-COU-1');

    $lastochka->seed('shipment', [
        'id' => 'LO-SHP-1',
        'shipment_id' => 'SH-1',
        'number' => '1/26',
        'client_id' => 'LO-COU-1',
        'status' => 'new',
        'updated_at' => '2026-12-03T10:00:00Z',
    ]);
    $created = $engine->syncFromLastochka('shipment', 'LO-SHP-1');
    $b24Id = (string) $created['b24_id'];

    $lastochka->update('shipment', 'LO-SHP-1', ['status' => 'in_transit']);
    $result = $engine->syncFromLastochka('shipment', 'LO-SHP-1');

    TestCase::assertSame('updated', $result['action']);
    TestCase::assertSame('C2:EXECUTING', $b24->fetch('shipment', $b24Id)['STAGE_ID']);
});

test('Отправка может прийти раньше компании — связь создаётся автоматически', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());
    $shipment = b24Shipment();
    unset($shipment['UF_CRM_LASTOCHKA_CLIENT_ID']);
    $b24->seed('shipment', '201', $shipment);

    $result = $engine->syncFromB24('shipment', '201');

    TestCase::assertSame('created', $result['action']);

    $companies = $lastochka->dump()['counterparty'];
    $shipments = $lastochka->dump()['shipment'];

    TestCase::assertCount(1, $companies);
    TestCase::assertCount(1, $shipments);

    $companyId = (string) array_key_first($companies);
    $shipment = array_values($shipments)[0];

    TestCase::assertSame($companyId, $shipment['client_id']);
    TestCase::assertSame('101', $shipment['client_external_id']);
});

test('Контакт может прийти раньше компании — связь создаётся автоматически', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());
    $contact = b24Contact();
    unset($contact['UF_CRM_LASTOCHKA_COMPANY_ID']);
    $b24->seed('contact', '301', $contact);

    $result = $engine->syncFromB24('contact', '301');

    TestCase::assertSame('created', $result['action']);

    $companies = $lastochka->dump()['counterparty'];
    $contacts = $lastochka->dump()['contact'];

    TestCase::assertCount(1, $companies);
    TestCase::assertCount(1, $contacts);

    $companyId = (string) array_key_first($companies);
    $syncedContact = array_values($contacts)[0];

    TestCase::assertSame($companyId, $syncedContact['company_id']);
    TestCase::assertSame('101', $syncedContact['company_external_id']);
});

test('В режиме «создаёт Ласточка» обновления существующей сделки применяются', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine('both', 'lastochka');

    $lastochka->seed('counterparty', [
        'id' => 'LO-COU-1',
        'name' => 'ООО «Ромашка»',
        'updated_at' => '2026-12-02T10:00:00Z',
    ]);
    $engine->syncFromLastochka('counterparty', 'LO-COU-1');

    $lastochka->seed('shipment', [
        'id' => 'LO-SHP-1',
        'shipment_id' => 'SH-1',
        'number' => '1/26',
        'client_id' => 'LO-COU-1',
        'route' => 'Минск → Москва',
        'status' => 'new',
        'updated_at' => '2026-12-03T10:00:00Z',
    ]);
    $created = $engine->syncFromLastochka('shipment', 'LO-SHP-1');
    $b24Id = (string) $created['b24_id'];

    $b24->update('shipment', $b24Id, ['UF_CRM_ROUTE' => 'Минск → Гомель']);
    $result = $engine->syncFromB24('shipment', $b24Id);

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('updated', $result['action']);
    TestCase::assertSame('Минск → Гомель', $lastochka->dump()['shipment']['LO-SHP-1']['route']);
});

test('Payload из «Ласточки» создаёт сделку без GET к API', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $payload = [
        'id' => 'LO-SHP-P1',
        'shipment_id' => 'SH-P1',
        'number' => 'P1/26',
        'client_id' => 'LO-COU-1',
        'client_external_id' => '101',
        'batch_number' => '0012',
        'carrier_id' => 'TK-1',
        'route' => 'Минск → Москва',
        'weight_kg' => 100.5,
        'amount' => 2000,
        'currency' => 'BYN',
        'status' => 'В Пути',
        'related_shipment_id' => 'SH-0',
        'updated_at' => '2026-12-09T10:00:00Z',
    ];

    $result = $engine->syncFromLastochkaPayload('shipment', $payload, 'test-payload');

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('created', $result['action']);

    $b24Id = (string) $result['b24_id'];
    $row = $b24->fetch('shipment', $b24Id);

    TestCase::assertNotNull($row);
    TestCase::assertSame('101', $row['COMPANY_ID']);
    TestCase::assertSame('SH-P1', $row['UF_CRM_SHIPMENT_ID']);
    TestCase::assertSame('P1/26', $row['UF_CRM_SHIPMENT_NUMBER']);
    TestCase::assertSame('0012', $row['UF_CRM_BATCH_NUMBER']);
    TestCase::assertSame('TK-1', $row['UF_CRM_CARRIER_ID']);
    TestCase::assertSame('Минск → Москва', $row['UF_CRM_ROUTE']);
    TestCase::assertSame(100.5, $row['UF_CRM_WEIGHT_KG']);
    TestCase::assertSame(2000.0, $row['OPPORTUNITY']);
    TestCase::assertSame('C2:EXECUTING', $row['STAGE_ID']);
    TestCase::assertSame('SH-0', $row['UF_CRM_RELATED_SHIPMENT_ID']);

    // Главное: полный payload не должен приводить к GET /shipments/{id}.
    TestCase::assertCount(0, $lastochka->calls());
});

test('Событие update без существующей сделки создаёт проекцию', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $payload = [
        'id' => 'LO-SHP-UPD',
        'shipment_id' => 'SH-UPD',
        'number' => 'UPD/1',
        'client_id' => 'LO-COU-1',
        'client_external_id' => '101',
        'external_id' => '999999',
        'status' => 'В Пути',
    ];

    $result = $engine->syncFromLastochkaPayload('shipment', $payload, 'test-update', 'update');

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('created', $result['action']);
    TestCase::assertCount(1, $b24->dump()['shipment']);
    TestCase::assertCount(0, $lastochka->calls());
});

test('Запоздавшее событие с меньшей версией не перезаписывает проекцию', static function (): void {
    [$engine, $b24] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $payload = [
        'id' => 'LO-SHP-VER',
        'shipment_id' => 'SH-VER',
        'number' => 'VER/1',
        'client_id' => 'LO-COU-1',
        'client_external_id' => '101',
        'route' => 'Минск → Москва',
        'status' => 'Новый',
    ];

    $created = $engine->syncFromLastochkaPayload('shipment', $payload, 'test-version-2', 'add', 2);
    TestCase::assertSame('created', $created['action']);
    $b24Id = (string) $created['b24_id'];

    $stale = $payload;
    $stale['route'] = 'Минск → Брест';
    $result = $engine->syncFromLastochkaPayload('shipment', $stale, 'test-version-1', 'update', 1);

    TestCase::assertSame('skipped', $result['status']);
    TestCase::assertSame('stale_event', $result['reason']);
    TestCase::assertSame('Минск → Москва', $b24->fetch('shipment', $b24Id)['UF_CRM_ROUTE']);
});

test('Событие с более новой версией применяется', static function (): void {
    [$engine, $b24] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $payload = [
        'id' => 'LO-SHP-VER2',
        'shipment_id' => 'SH-VER2',
        'number' => 'VER2/1',
        'client_id' => 'LO-COU-1',
        'client_external_id' => '101',
        'route' => 'Минск → Москва',
        'status' => 'Новый',
    ];

    $created = $engine->syncFromLastochkaPayload('shipment', $payload, 'test-version-1', 'add', 1);
    TestCase::assertSame('created', $created['action']);
    $b24Id = (string) $created['b24_id'];

    $payload['status'] = 'В Пути';
    $result = $engine->syncFromLastochkaPayload('shipment', $payload, 'test-version-2', 'update', 2);

    TestCase::assertSame('ok', $result['status']);
    TestCase::assertSame('updated', $result['action']);
    TestCase::assertSame('C2:EXECUTING', $b24->fetch('shipment', $b24Id)['STAGE_ID']);
});

test('Повторный add с тем же ID обновляет, а не дублирует', static function (): void {
    [$engine, $b24, $lastochka] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());

    $payload = [
        'id' => 'LO-SHP-ADD',
        'shipment_id' => 'SH-ADD',
        'number' => 'ADD/1',
        'client_id' => 'LO-COU-1',
        'client_external_id' => '101',
        'route' => 'Минск → Москва',
        'status' => 'Новый',
    ];

    $first = $engine->syncFromLastochkaPayload('shipment', $payload, 'test-add-1', 'add');
    TestCase::assertSame('created', $first['action']);

    $payload['route'] = 'Минск → Гомель';
    $second = $engine->syncFromLastochkaPayload('shipment', $payload, 'test-add-2', 'add');

    TestCase::assertSame('updated', $second['action']);
    TestCase::assertCount(1, $b24->dump()['shipment']);
    TestCase::assertCount(0, $lastochka->calls());
});

test('Pull из Битрикс24 ставит найденные отправки в очередь', static function (): void {
    [$engine, $b24, , $db] = makeSyncEngine();
    $b24->seed('shipment', '201', b24Shipment());

    $count = $engine->pullB24('shipment', '2020-01-01T00:00:00+00:00');

    TestCase::assertSame(1, $count);

    $jobs = $db->fetchAll('SELECT * FROM jobs');
    TestCase::assertCount(1, $jobs);
    TestCase::assertSame('b24.entity.sync', $jobs[0]['job_type']);

    $cursor = $db->fetch('SELECT value FROM cursors WHERE name = :name', ['name' => 'b24:shipment']);
    TestCase::assertNotNull($cursor);
});

test('Pull из «Ласточки» ставит изменения отправок в очередь', static function (): void {
    [$engine, , $lastochka, $db] = makeSyncEngine();

    $lastochka->seed('shipment', [
        'id' => 'LO-SHP-1',
        'shipment_id' => 'SH-1',
        'number' => '1/26',
        'updated_at' => '2026-12-01T00:00:00Z',
    ]);

    $count = $engine->pullLastochka('shipment');

    TestCase::assertSame(1, $count);
    TestCase::assertCount(1, $db->fetchAll('SELECT * FROM jobs'));
});

test('Воркер обрабатывает отправку end-to-end', static function (): void {
    [$engine, $b24, $lastochka, $db] = makeSyncEngine();
    $b24->seed('counterparty', '101', b24Company());
    $b24->seed('shipment', '201', b24Shipment());

    $jobs = new JobRepository($db);
    $jobs->push('b24.entity.sync', [
        'entity_type' => 'counterparty',
        'entity_id' => '101',
        'action' => 'add',
        'correlation_id' => 'test-company',
    ]);
    $jobs->push('b24.entity.sync', [
        'entity_type' => 'shipment',
        'entity_id' => '201',
        'action' => 'add',
        'correlation_id' => 'test-shipment',
    ]);

    $worker = new Worker(
        $jobs,
        new IdempotencyRepository($db),
        $engine,
        new Config(['sync' => ['retention_days' => 14]]),
        new Logger('test', null, 'error')
    );

    $stats = $worker->runOnce(10);

    TestCase::assertSame(2, $stats['processed']);
    TestCase::assertSame(2, $stats['done']);
    TestCase::assertCount(1, $lastochka->dump()['counterparty']);
    TestCase::assertCount(1, $lastochka->dump()['shipment']);
});
