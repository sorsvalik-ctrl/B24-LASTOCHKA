<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Sync\EntityType;
use Firmova\LastochkaB24\Sync\Mapper;

function mapper(): Mapper
{
    static $mapper = null;

    if ($mapper === null) {
        /** @var array<string, mixed> $mapping */
        $mapping = require APP_ROOT . '/config/mapping.php';
        $mapper = new Mapper($mapping);
    }

    return $mapper;
}

function b24Company(): array
{
    return [
        'ID' => '101',
        'TITLE' => 'ООО «Ромашка»',
        'UF_CRM_CLIENT_STATUS' => 'active',
        'UF_CRM_INN' => '770-123-45-67',
        'UF_CRM_KPP' => '770101001',
        'UF_CRM_CONTRACT' => 'Д-2026/15',
        'UF_CRM_ADDRESS' => 'г. Минск, ул. Тестовая, д. 1',
        'DATE_CREATE' => '2026-12-01T10:00:00+03:00',
        'DATE_MODIFY' => '2026-12-01T11:00:00+03:00',
        'UF_CRM_LASTOCHKA_ID' => '',
    ];
}

function b24Contact(): array
{
    return [
        'ID' => '301',
        'LAST_NAME' => 'Иванов',
        'NAME' => 'Иван',
        'SECOND_NAME' => 'Иванович',
        'POST' => 'Логист',
        'PHONE' => [['VALUE' => '+375 (29) 123-45-67', 'VALUE_TYPE' => 'WORK']],
        'EMAIL' => [['VALUE' => 'IVANOV@EXAMPLE.BY', 'VALUE_TYPE' => 'WORK']],
        'COMPANY_ID' => '101',
        'UF_CRM_LASTOCHKA_COMPANY_ID' => 'LO-COU-1',
        'DATE_CREATE' => '2026-12-01T10:00:00+03:00',
        'DATE_MODIFY' => '2026-12-01T11:00:00+03:00',
        'UF_CRM_LASTOCHKA_ID' => '',
    ];
}

function b24Shipment(): array
{
    return [
        'ID' => '201',
        'TITLE' => 'Минск → Москва',
        'UF_CRM_SHIPMENT_ID' => 'SH-201',
        'UF_CRM_SHIPMENT_NUMBER' => '201/12',
        'COMPANY_ID' => '101',
        'UF_CRM_LASTOCHKA_CLIENT_ID' => 'LO-COU-1',
        'UF_CRM_BATCH_NUMBER' => '0012',
        'UF_CRM_CARRIER_ID' => 'TK-7',
        'UF_CRM_ROUTE' => 'Минск → Москва',
        'UF_CRM_WEIGHT_KG' => '1250.5',
        'OPPORTUNITY' => '3200.50',
        'CURRENCY_ID' => 'BYN',
        'STAGE_ID' => 'C2:EXECUTING',
        'UF_CRM_RELATED_SHIPMENT_ID' => 'SH-100',
        'DATE_CREATE' => '2026-12-01T10:00:00+03:00',
        'DATE_MODIFY' => '2026-12-04T12:00:00+03:00',
        'UF_CRM_LASTOCHKA_SHIPMENT_ID' => '',
    ];
}

test('Маппинг компании Битрикс24 → каноническая модель', static function (): void {
    $canonical = mapper()->toCanonical(EntityType::COUNTERPARTY, b24Company(), 'b24');

    TestCase::assertSame('ООО «Ромашка»', $canonical['name']);
    TestCase::assertSame('active', $canonical['clientStatus']);
    TestCase::assertSame('7701234567', $canonical['inn']);
    TestCase::assertSame('770101001', $canonical['kpp']);
    TestCase::assertSame('Д-2026/15', $canonical['contract']);
    TestCase::assertSame('г. Минск, ул. Тестовая, д. 1', $canonical['address']);
    TestCase::assertSame('101', $canonical['b24Id']);
    TestCase::assertSame('2026-12-01T07:00:00Z', $canonical['createdAt']);
    TestCase::assertSame('2026-12-01T08:00:00Z', $canonical['updatedAt']);
});

test('Маппинг компании → Ласточка', static function (): void {
    $canonical = mapper()->toCanonical(EntityType::COUNTERPARTY, b24Company(), 'b24');
    $payload = mapper()->fromCanonical(EntityType::COUNTERPARTY, $canonical, 'lastochka');

    TestCase::assertSame('ООО «Ромашка»', $payload['name']);
    TestCase::assertSame('active', $payload['status']);
    TestCase::assertSame('7701234567', $payload['inn']);
    TestCase::assertSame('770101001', $payload['kpp']);
    TestCase::assertSame('Д-2026/15', $payload['contract']);
    TestCase::assertSame('г. Минск, ул. Тестовая, д. 1', $payload['address']);
    TestCase::assertSame('101', $payload['external_id']);
    TestCase::assertTrue(!array_key_exists('id', $payload));
    TestCase::assertTrue(!array_key_exists('created_at', $payload));
});

test('Маппинг компании → Битрикс24', static function (): void {
    $canonical = mapper()->toCanonical(EntityType::COUNTERPARTY, b24Company(), 'b24');
    $payload = mapper()->fromCanonical(EntityType::COUNTERPARTY, $canonical, 'b24');

    TestCase::assertSame('ООО «Ромашка»', $payload['TITLE']);
    TestCase::assertSame('active', $payload['UF_CRM_CLIENT_STATUS']);
    TestCase::assertSame('7701234567', $payload['UF_CRM_INN']);
    TestCase::assertSame('770101001', $payload['UF_CRM_KPP']);
    TestCase::assertSame('Д-2026/15', $payload['UF_CRM_CONTRACT']);
    TestCase::assertSame('г. Минск, ул. Тестовая, д. 1', $payload['UF_CRM_ADDRESS']);
    TestCase::assertTrue(!array_key_exists('ID', $payload));
});

test('Маппинг контакта Битрикс24 → каноническая модель', static function (): void {
    $canonical = mapper()->toCanonical(EntityType::CONTACT, b24Contact(), 'b24');

    TestCase::assertSame('Иванов', $canonical['lastName']);
    TestCase::assertSame('Иван', $canonical['firstName']);
    TestCase::assertSame('Иванович', $canonical['middleName']);
    TestCase::assertSame('Логист', $canonical['position']);
    TestCase::assertSame('+375291234567', $canonical['phone']);
    TestCase::assertSame('ivanov@example.by', $canonical['email']);
    TestCase::assertSame('101', $canonical['companyB24Id']);
    TestCase::assertSame('LO-COU-1', $canonical['companyLastochkaId']);
    TestCase::assertSame('301', $canonical['b24Id']);
});

test('Маппинг контакта → Битрикс24 (мультиполя)', static function (): void {
    $canonical = mapper()->toCanonical(EntityType::CONTACT, b24Contact(), 'b24');
    $payload = mapper()->fromCanonical(EntityType::CONTACT, $canonical, 'b24');

    TestCase::assertSame('Иванов', $payload['LAST_NAME']);
    TestCase::assertSame('Иван', $payload['NAME']);
    TestCase::assertSame('Иванович', $payload['SECOND_NAME']);
    TestCase::assertSame('Логист', $payload['POST']);
    TestCase::assertSame([['VALUE' => '+375291234567', 'VALUE_TYPE' => 'WORK']], $payload['PHONE']);
    TestCase::assertSame([['VALUE' => 'ivanov@example.by', 'VALUE_TYPE' => 'WORK']], $payload['EMAIL']);
    TestCase::assertSame('101', $payload['COMPANY_ID']);
    TestCase::assertSame('LO-COU-1', $payload['UF_CRM_LASTOCHKA_COMPANY_ID']);
});

test('Маппинг отправки Битрикс24 → каноническая модель', static function (): void {
    $canonical = mapper()->toCanonical(EntityType::SHIPMENT, b24Shipment(), 'b24');

    TestCase::assertSame('SH-201', $canonical['shipmentId']);
    TestCase::assertSame('201/12', $canonical['number']);
    TestCase::assertSame('101', $canonical['clientB24Id']);
    TestCase::assertSame('LO-COU-1', $canonical['clientLastochkaId']);
    TestCase::assertSame('0012', $canonical['batchNumber']);
    TestCase::assertSame('TK-7', $canonical['carrierId']);
    TestCase::assertSame('Минск → Москва', $canonical['route']);
    TestCase::assertSame(1250.5, $canonical['weightKg']);
    TestCase::assertSame(3200.5, $canonical['amount']);
    TestCase::assertSame('BYN', $canonical['currency']);
    TestCase::assertSame('in_transit', $canonical['status']);
    TestCase::assertSame('SH-100', $canonical['relatedShipmentId']);
    TestCase::assertSame('201', $canonical['b24Id']);
    TestCase::assertSame('2026-12-04T09:00:00Z', $canonical['updatedAt']);
});

test('Маппинг отправки → Ласточка', static function (): void {
    $canonical = mapper()->toCanonical(EntityType::SHIPMENT, b24Shipment(), 'b24');
    $payload = mapper()->fromCanonical(EntityType::SHIPMENT, $canonical, 'lastochka');

    TestCase::assertSame('SH-201', $payload['shipment_id']);
    TestCase::assertSame('201/12', $payload['number']);
    TestCase::assertSame('101', $payload['client_external_id']);
    TestCase::assertSame('LO-COU-1', $payload['client_id']);
    TestCase::assertSame('0012', $payload['batch_number']);
    TestCase::assertSame('TK-7', $payload['transport_company']);
    TestCase::assertSame('Минск → Москва', $payload['route']);
    TestCase::assertSame(1250.5, $payload['weight']);
    TestCase::assertSame(3200.5, $payload['amount']);
    TestCase::assertSame('BYN', $payload['currency']);
    TestCase::assertSame('В Пути', $payload['status']);
    TestCase::assertSame('SH-100', $payload['related_shipment_id']);
    TestCase::assertSame('201', $payload['external_id']);
    TestCase::assertTrue(!array_key_exists('id', $payload));
});

test('Маппинг отправки → Битрикс24', static function (): void {
    $canonical = mapper()->toCanonical(EntityType::SHIPMENT, b24Shipment(), 'b24');
    $payload = mapper()->fromCanonical(EntityType::SHIPMENT, $canonical, 'b24');

    TestCase::assertSame('SH-201', $payload['UF_CRM_SHIPMENT_ID']);
    TestCase::assertSame('201/12', $payload['UF_CRM_SHIPMENT_NUMBER']);
    TestCase::assertSame('101', $payload['COMPANY_ID']);
    TestCase::assertSame('LO-COU-1', $payload['UF_CRM_LASTOCHKA_CLIENT_ID']);
    TestCase::assertSame('0012', $payload['UF_CRM_BATCH_NUMBER']);
    TestCase::assertSame('TK-7', $payload['UF_CRM_CARRIER_ID']);
    TestCase::assertSame('Минск → Москва', $payload['UF_CRM_ROUTE']);
    TestCase::assertSame(1250.5, $payload['UF_CRM_WEIGHT_KG']);
    TestCase::assertSame(3200.5, $payload['OPPORTUNITY']);
    TestCase::assertSame('BYN', $payload['CURRENCY_ID']);
    TestCase::assertSame('C2:EXECUTING', $payload['STAGE_ID']);
    TestCase::assertSame('SH-100', $payload['UF_CRM_RELATED_SHIPMENT_ID']);
    TestCase::assertTrue(!array_key_exists('ID', $payload));
});

test('Статус «Завершен» маппится в стадию C1:WON и обратно', static function (): void {
    $shipment = b24Shipment();
    $shipment['STAGE_ID'] = 'C2:WON';

    $canonical = mapper()->toCanonical(EntityType::SHIPMENT, $shipment, 'b24');
    TestCase::assertSame('completed', $canonical['status']);

    $lastochkaPayload = mapper()->fromCanonical(EntityType::SHIPMENT, $canonical, 'lastochka');
    TestCase::assertSame('Завершен', $lastochkaPayload['status']);

    $b24Payload = mapper()->fromCanonical(EntityType::SHIPMENT, $canonical, 'b24');
    TestCase::assertSame('C2:WON', $b24Payload['STAGE_ID']);
});

test('Статус «Принят» маппится в C2:NEW, «Новый» остаётся синонимом', static function (): void {
    $accepted = mapper()->toCanonical(EntityType::SHIPMENT, [
        'id' => '15',
        'status' => 'Принят',
    ], 'lastochka');
    TestCase::assertSame('new', $accepted['status']);

    $legacy = mapper()->toCanonical(EntityType::SHIPMENT, [
        'id' => '16',
        'status' => 'Новый',
    ], 'lastochka');
    TestCase::assertSame('new', $legacy['status']);

    $b24Payload = mapper()->fromCanonical(EntityType::SHIPMENT, $accepted, 'b24');
    TestCase::assertSame('C2:NEW', $b24Payload['STAGE_ID']);

    $lastochkaPayload = mapper()->fromCanonical(EntityType::SHIPMENT, $accepted, 'lastochka');
    TestCase::assertSame('Принят', $lastochkaPayload['status']);
});

test('Список полей для crm.*.list минимален', static function (): void {
    $fields = mapper()->b24SelectFields(EntityType::SHIPMENT);

    TestCase::assertSame(['ID', 'DATE_MODIFY'], $fields);
});
