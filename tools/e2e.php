<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Lastochka\HttpApiClient;
use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Migrator;
use Firmova\LastochkaB24\Storage\Repository\CursorRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\HttpClient;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Sync\ConflictResolver;
use Firmova\LastochkaB24\Sync\Mapper;
use Firmova\LastochkaB24\Sync\SyncEngine;
use Firmova\LastochkaB24\Tests\Support\FakeB24Gateway;

require dirname(__DIR__) . '/bootstrap.php';
require dirname(__DIR__) . '/tests/Support/FakeB24Gateway.php';

$baseUrl = (string) getenv('LASTOCHKA_BASE_URL');
if ($baseUrl === '') {
    fwrite(STDERR, "Не задан LASTOCHKA_BASE_URL\n");
    exit(1);
}

$logger = new Logger('e2e', null, 'error');
$http = new HttpClient($logger);
$lastochka = new HttpApiClient($baseUrl, [
    'paths' => [
        'counterparty' => '/counterparties',
        'contact' => '/contacts',
        'shipment' => '/shipments',
        'payment' => '/payments',
    ],
    'health_path' => '/health',
    'auth' => ['type' => 'none'],
], $http, $logger);

if (!$lastochka->ping()) {
    fwrite(STDERR, "Мок «Ласточки» недоступен\n");
    exit(1);
}

$db = new Database('sqlite::memory:');
(new Migrator($db))->migrate(APP_ROOT . '/migrations/sqlite');

$config = new Config([
    'sync' => [
        'entities' => ['counterparty', 'shipment'],
        'direction' => ['counterparty' => 'both', 'shipment' => 'both', 'payment' => 'off'],
        'conflict' => [
            'counterparty' => ['strategy' => 'newest_wins', 'field_owners' => []],
            'shipment' => ['strategy' => 'newest_wins', 'field_owners' => []],
        ],
        'pull_overlap_seconds' => 120,
        'initial_lookback_days' => 7,
        'batch_size' => 50,
        'default_currency' => 'RUB',
    ],
]);

$b24 = new FakeB24Gateway();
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
    $logger,
    new IdempotencyRepository($db)
);

$b24->seed('counterparty', '101', [
    'TITLE' => 'ООО «Э2Э Тест»',
    'UF_CRM_CLIENT_STATUS' => 'active',
    'UF_CRM_INN' => '7701234567',
    'UF_CRM_KPP' => '770101001',
    'UF_CRM_CONTRACT' => 'Д-2026/1',
    'UF_CRM_ADDRESS' => 'г. Минск, ул. Тестовая, 1',
    'DATE_CREATE' => '2026-12-01T10:00:00+03:00',
    'DATE_MODIFY' => '2026-12-01T10:00:00+03:00',
]);

$result = $engine->syncFromB24('counterparty', '101');

if (($result['status'] ?? '') !== 'ok') {
    fwrite(STDERR, 'Синхронизация компании не удалась: ' . json_encode($result, JSON_UNESCAPED_UNICODE) . "\n");
    exit(1);
}

$list = $lastochka->list('counterparty', ['external_id' => '101']);

if (count($list['items']) !== 1) {
    fwrite(STDERR, 'В «Ласточке» не найдена созданная компания: ' . json_encode($list, JSON_UNESCAPED_UNICODE) . "\n");
    exit(1);
}

$company = $list['items'][0];

if (($company['name'] ?? '') !== 'ООО «Э2Э Тест»' || ($company['inn'] ?? '') !== '7701234567') {
    fwrite(STDERR, 'Данные компании не совпадают: ' . json_encode($company, JSON_UNESCAPED_UNICODE) . "\n");
    exit(1);
}

$b24->seed('shipment', '201', [
    'TITLE' => 'Минск → Москва',
    'UF_CRM_SHIPMENT_ID' => 'SH-201',
    'UF_CRM_SHIPMENT_NUMBER' => '201/12',
    'COMPANY_ID' => '101',
    'UF_CRM_BATCH_NUMBER' => '0012',
    'UF_CRM_CARRIER_ID' => 'TK-7',
    'UF_CRM_ROUTE' => 'Минск → Москва',
    'UF_CRM_WEIGHT_KG' => '1250.5',
    'OPPORTUNITY' => '3200.50',
    'CURRENCY_ID' => 'BYN',
    'STAGE_ID' => 'C2:EXECUTING',
    'DATE_CREATE' => '2026-12-01T10:00:00+03:00',
    'DATE_MODIFY' => '2026-12-04T12:00:00+03:00',
]);

$result = $engine->syncFromB24('shipment', '201');

if (($result['status'] ?? '') !== 'ok') {
    fwrite(STDERR, 'Синхронизация отправки не удалась: ' . json_encode($result, JSON_UNESCAPED_UNICODE) . "\n");
    exit(1);
}

$shipments = $lastochka->list('shipment', ['external_id' => '201']);

if (count($shipments['items']) !== 1) {
    fwrite(STDERR, 'В «Ласточке» не найдена созданная отправка: ' . json_encode($shipments, JSON_UNESCAPED_UNICODE) . "\n");
    exit(1);
}

$shipment = $shipments['items'][0];

if (($shipment['shipment_id'] ?? '') !== 'SH-201'
    || ($shipment['client_id'] ?? '') !== $company['id']
    || ($shipment['client_external_id'] ?? '') !== '101'
    || ($shipment['batch_number'] ?? '') !== '0012'
    || ($shipment['transport_company'] ?? '') !== 'TK-7'
    || (float) ($shipment['weight'] ?? 0) !== 1250.5
) {
    fwrite(STDERR, 'Данные отправки не совпадают: ' . json_encode($shipment, JSON_UNESCAPED_UNICODE) . "\n");
    exit(1);
}

fwrite(STDOUT, "E2E OK: компания {$company['id']} и отправка {$shipment['id']} созданы в «Ласточке» через HTTP\n");
