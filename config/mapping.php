<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Sync\EntityType;

$stages = require __DIR__ . '/stages.php';

/**
 * Маппинг под согласованный список данных.
 *
 * Слева — поле канонической модели, справа — имя поля в системе.
 * `transform` — преобразование, `write` — можно ли писать поле в систему.
 *
 * ВАЖНО: коды UF_CRM_* в Битрикс24 нужно создать заранее или заменить
 * на существующие. Список — в docs/04-bitrix24-setup.md.
 */

$counterpartyFields = [
    'name' => ['b24' => 'TITLE', 'lastochka' => 'name', 'transform' => 'trim'],
    'clientStatus' => [
        'b24' => 'UF_CRM_CLIENT_STATUS',
        'lastochka' => 'status',
        'transform' => 'trim',
        'write_null' => ['b24' => true, 'lastochka' => false],
        'null_value' => ['b24' => ''],
    ],
    'inn' => [
        'b24' => 'UF_CRM_INN',
        'lastochka' => 'inn',
        'transform' => 'digits',
        'write_null' => ['b24' => true, 'lastochka' => false],
        'null_value' => ['b24' => ''],
    ],
    'kpp' => [
        'b24' => 'UF_CRM_KPP',
        'lastochka' => 'kpp',
        'transform' => 'digits',
        'write_null' => ['b24' => true, 'lastochka' => false],
        'null_value' => ['b24' => ''],
    ],
    'contract' => [
        'b24' => 'UF_CRM_CONTRACT',
        'lastochka' => 'contract',
        'transform' => 'trim',
        'write_null' => ['b24' => true, 'lastochka' => false],
        'null_value' => ['b24' => ''],
    ],
    'address' => [
        'b24' => 'UF_CRM_ADDRESS',
        'lastochka' => 'address',
        'transform' => 'trim',
        'write_null' => ['b24' => true, 'lastochka' => false],
        'null_value' => ['b24' => ''],
    ],
    'b24Id' => [
        'b24' => 'ID',
        'lastochka' => 'external_id',
        'transform' => 'string',
        'write' => ['b24' => false, 'lastochka' => true],
    ],
    'lastochkaId' => [
        'b24' => 'UF_CRM_LASTOCHKA_ID',
        'lastochka' => 'id',
        'transform' => 'string',
        'write' => ['b24' => true, 'lastochka' => false],
    ],
    'createdAt' => [
        'b24' => 'DATE_CREATE',
        'lastochka' => 'created_at',
        'transform' => 'datetime',
        'write' => false,
    ],
    'updatedAt' => [
        'b24' => 'DATE_MODIFY',
        'lastochka' => 'updated_at',
        'transform' => 'datetime',
        'write' => false,
    ],
    'deleted' => ['lastochka' => 'deleted', 'transform' => 'bool', 'write' => false],
];

$contactFields = [
    'lastName' => ['b24' => 'LAST_NAME', 'lastochka' => 'last_name', 'transform' => 'trim'],
    'firstName' => ['b24' => 'NAME', 'lastochka' => 'first_name', 'transform' => 'trim'],
    'middleName' => [
        'b24' => 'SECOND_NAME',
        'lastochka' => 'middle_name',
        'transform' => 'trim',
        'write_null' => ['b24' => true, 'lastochka' => false],
        'null_value' => ['b24' => ''],
    ],
    'position' => [
        'b24' => 'POST',
        'lastochka' => 'position',
        'transform' => 'trim',
        'write_null' => ['b24' => true, 'lastochka' => false],
        'null_value' => ['b24' => ''],
    ],
    'phone' => [
        'b24' => 'PHONE',
        'lastochka' => 'phone',
        'transform' => [
            'b24' => ['type' => 'multi', 'inner' => 'phone'],
            'lastochka' => 'phone',
        ],
    ],
    'email' => [
        'b24' => 'EMAIL',
        'lastochka' => 'email',
        'transform' => [
            'b24' => ['type' => 'multi', 'inner' => 'lower'],
            'lastochka' => 'lower',
        ],
    ],
    'companyB24Id' => [
        'b24' => 'COMPANY_ID',
        'lastochka' => 'company_external_id',
        'transform' => 'string',
    ],
    'companyLastochkaId' => [
        'b24' => 'UF_CRM_LASTOCHKA_COMPANY_ID',
        'lastochka' => 'company_id',
        'transform' => 'string',
    ],
    'b24Id' => [
        'b24' => 'ID',
        'lastochka' => 'external_id',
        'transform' => 'string',
        'write' => ['b24' => false, 'lastochka' => true],
    ],
    'lastochkaId' => [
        'b24' => 'UF_CRM_LASTOCHKA_ID',
        'lastochka' => 'id',
        'transform' => 'string',
        'write' => ['b24' => true, 'lastochka' => false],
    ],
    'createdAt' => [
        'b24' => 'DATE_CREATE',
        'lastochka' => 'created_at',
        'transform' => 'datetime',
        'write' => false,
    ],
    'updatedAt' => [
        'b24' => 'DATE_MODIFY',
        'lastochka' => 'updated_at',
        'transform' => 'datetime',
        'write' => false,
    ],
    'deleted' => ['lastochka' => 'deleted', 'transform' => 'bool', 'write' => false],
];

$shipmentFields = [
    'shipmentId' => ['b24' => 'UF_CRM_SHIPMENT_ID', 'lastochka' => 'shipment_id', 'transform' => 'string'],
    'number' => ['b24' => 'UF_CRM_SHIPMENT_NUMBER', 'lastochka' => 'number', 'transform' => 'string'],
    'clientB24Id' => [
        'b24' => 'COMPANY_ID',
        'lastochka' => 'client_external_id',
        'transform' => 'string',
    ],
    'clientLastochkaId' => [
        'b24' => 'UF_CRM_LASTOCHKA_CLIENT_ID',
        'lastochka' => 'client_id',
        'transform' => 'string',
    ],
    'batchNumber' => ['b24' => 'UF_CRM_BATCH_NUMBER', 'lastochka' => 'batch_number', 'transform' => 'string'],
    // В контракте полного снимка поле называется transport_company.
    // carrier_id оставлен как исторический синоним для чтения.
    'carrierId' => [
        'b24' => 'UF_CRM_CARRIER_ID',
        'lastochka' => ['transport_company', 'carrier_id'],
        'transform' => 'trim',
    ],
    'route' => ['b24' => 'UF_CRM_ROUTE', 'lastochka' => 'route', 'transform' => 'trim'],
    // В контракте полного снимка поле называется weight.
    // weight_kg оставлен как исторический синоним для чтения.
    'weightKg' => [
        'b24' => 'UF_CRM_WEIGHT_KG',
        'lastochka' => ['weight', 'weight_kg'],
        'transform' => 'money',
    ],
    'amount' => ['b24' => 'OPPORTUNITY', 'lastochka' => 'amount', 'transform' => 'money'],
    'currency' => ['b24' => 'CURRENCY_ID', 'lastochka' => 'currency', 'transform' => 'upper'],
    // Статус отправки = стадия сделки. Карта — в config/stages.php.
    // Связь возврата с завершённой отправкой (если используется).
    'relatedShipmentId' => [
        'b24' => 'UF_CRM_RELATED_SHIPMENT_ID',
        'lastochka' => 'related_shipment_id',
        'transform' => 'string',
    ],
    'status' => [
        'b24' => 'STAGE_ID',
        'lastochka' => 'status',
        'transform' => [
            'type' => 'enum',
            'map' => [
                'b24' => $stages['b24'],
                'lastochka' => $stages['lastochka'],
            ],
            'write_map' => [
                'b24' => array_flip($stages['b24']),
                'lastochka' => $stages['lastochka_write'],
            ],
        ],
    ],
    'b24Id' => [
        'b24' => 'ID',
        'lastochka' => 'external_id',
        'transform' => 'string',
        'write' => ['b24' => false, 'lastochka' => true],
    ],
    'lastochkaId' => [
        'b24' => 'UF_CRM_LASTOCHKA_SHIPMENT_ID',
        'lastochka' => 'id',
        'transform' => 'string',
        'write' => ['b24' => true, 'lastochka' => false],
    ],
    'createdAt' => [
        'b24' => 'DATE_CREATE',
        'lastochka' => 'created_at',
        'transform' => 'datetime',
        'write' => false,
    ],
    'updatedAt' => [
        'b24' => 'DATE_MODIFY',
        'lastochka' => 'updated_at',
        'transform' => 'datetime',
        'write' => false,
    ],
    'deleted' => ['lastochka' => 'deleted', 'transform' => 'bool', 'write' => false],
];

$paymentFields = [
    'number' => ['b24' => 'accountNumber', 'lastochka' => 'number', 'transform' => 'string'],
    'shipmentB24Id' => ['b24' => 'entityId', 'lastochka' => 'shipment_external_id', 'transform' => 'string'],
    'shipmentLastochkaId' => [
        'b24' => 'UF_CRM_LASTOCHKA_SHIPMENT_ID',
        'lastochka' => 'shipment_id',
        'transform' => 'string',
    ],
    'amount' => ['b24' => 'sum', 'lastochka' => 'amount', 'transform' => 'money'],
    'currency' => ['b24' => 'currency', 'lastochka' => 'currency', 'transform' => 'upper'],
    'status' => ['b24' => 'paid', 'lastochka' => 'status', 'transform' => 'trim'],
    'paidAt' => ['b24' => 'datePaid', 'lastochka' => 'paid_at', 'transform' => 'datetime'],
    'method' => ['b24' => 'paySystemName', 'lastochka' => 'method', 'transform' => 'trim'],
    'purpose' => ['b24' => 'comments', 'lastochka' => 'purpose', 'transform' => 'trim'],
    'b24Id' => [
        'b24' => 'id',
        'lastochka' => 'external_id',
        'transform' => 'string',
        'write' => ['b24' => false, 'lastochka' => true],
    ],
    'lastochkaId' => [
        'b24' => 'UF_CRM_LASTOCHKA_PAYMENT_ID',
        'lastochka' => 'id',
        'transform' => 'string',
        'write' => ['b24' => true, 'lastochka' => false],
    ],
    'createdAt' => [
        'b24' => 'dateCreate',
        'lastochka' => 'created_at',
        'transform' => 'datetime',
        'write' => false,
    ],
    'updatedAt' => [
        'b24' => 'datePaid',
        'lastochka' => 'updated_at',
        'transform' => 'datetime',
        'write' => false,
    ],
];

return [
    EntityType::COUNTERPARTY => [
        'b24' => ['entity' => 'company', 'id_field' => 'ID', 'fields' => $counterpartyFields],
        'lastochka' => ['resource' => 'counterparty', 'id_field' => 'id', 'fields' => $counterpartyFields],
        'match' => [
            'b24' => ['UF_CRM_INN'],
            'lastochka' => ['inn'],
        ],
    ],

    EntityType::CONTACT => [
        'b24' => ['entity' => 'contact', 'id_field' => 'ID', 'fields' => $contactFields],
        'lastochka' => ['resource' => 'contact', 'id_field' => 'id', 'fields' => $contactFields],
        'match' => [
            'b24' => ['EMAIL', 'PHONE'],
            'lastochka' => ['email', 'phone'],
        ],
    ],

    EntityType::SHIPMENT => [
        'b24' => ['entity' => 'deal', 'id_field' => 'ID', 'fields' => $shipmentFields],
        'lastochka' => ['resource' => 'shipment', 'id_field' => 'id', 'fields' => $shipmentFields],
        'match' => [
            'b24' => ['ID'],
            'lastochka' => ['external_id', 'shipment_id', 'number'],
        ],
    ],

    EntityType::PAYMENT => [
        'b24' => ['entity' => 'payment', 'id_field' => 'id', 'fields' => $paymentFields],
        'lastochka' => ['resource' => 'payment', 'id_field' => 'id', 'fields' => $paymentFields],
        'match' => [
            'b24' => ['ID'],
            'lastochka' => ['external_id'],
        ],
    ],
];
