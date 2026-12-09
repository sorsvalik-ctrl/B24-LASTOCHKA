<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Support\Env;

/**
 * Конфигурация приложения. Секреты берутся только из окружения/.env.
 * Значения по умолчанию рассчитаны на локальный запуск.
 */
return [
    'app' => [
        'name' => 'lastochka-b24',
        'env' => Env::get('APP_ENV', 'production'),
        'debug' => Env::bool('APP_DEBUG', false),
        'timezone' => Env::get('APP_TIMEZONE', 'Europe/Moscow'),
        'health_token' => Env::get('HEALTH_TOKEN', ''),
    ],

    'db' => [
        'dsn' => Env::get('DB_DSN', 'sqlite:' . APP_ROOT . '/var/data.sqlite'),
        'username' => Env::get('DB_USERNAME'),
        'password' => Env::get('DB_PASSWORD'),
    ],

    'http' => [
        'timeout' => Env::int('HTTP_TIMEOUT', 20),
        'retries' => Env::int('HTTP_RETRIES', 3),
        'max_body_bytes' => Env::int('HTTP_MAX_BODY_BYTES', 1048576),
    ],

    'queue' => [
        'lease_seconds' => Env::int('QUEUE_LEASE_SECONDS', 900),
    ],

    'logging' => [
        'file' => Env::get('LOG_FILE', APP_ROOT . '/var/logs/app.log'),
        'level' => Env::get('LOG_LEVEL', 'info'),
        'debug' => Env::bool('APP_DEBUG', false),
    ],

    'b24' => [
        // Полный URL входящего вебхука:
        // https://<portal>.bitrix24.ru/rest/<user_id>/<token>/
        'portal' => Env::get('B24_PORTAL', ''),
        'inbound_webhook' => Env::get('B24_INBOUND_WEBHOOK', ''),
        // Секрет исходящего вебхука (application_token).
        'outgoing_token' => Env::get('B24_OUTGOING_TOKEN', ''),
        // Предыдущий токен на время ротации.
        'outgoing_token_previous' => Env::get('B24_OUTGOING_TOKEN_PREVIOUS', ''),
        // Необязательные проверки источника события.
        'domain' => Env::get('B24_DOMAIN', ''),
        'member_id' => Env::get('B24_MEMBER_ID', ''),
        // Необязательный allowlist IP (через запятую). Пусто — без ограничений.
        'allowed_ips' => Env::list('B24_ALLOWED_IPS', []),
        // Если отправки вынесены в отдельную воронку — укажите её CATEGORY_ID.
        // Пусто — модуль работает со всеми сделками.
        'deal_category_id' => Env::get('B24_DEAL_CATEGORY_ID', ''),
        // Пауза между запросами к REST: облако ограничивает ~2 запроса/сек.
        'min_interval_ms' => Env::int('B24_MIN_INTERVAL_MS', 550),
    ],

    'lastochka' => [
        // http — реальный API, mock — встроенная заглушка для разработки.
        'driver' => Env::get('LASTOCHKA_DRIVER', 'http'),
        'base_url' => Env::get('LASTOCHKA_BASE_URL', ''),
        'health_path' => Env::get('LASTOCHKA_HEALTH_PATH', '/health'),
        // Если у API есть отдельный журнал изменений — указать путь.
        // Иначе используется list с фильтром updated_since.
        'changes_path' => Env::get('LASTOCHKA_CHANGES_PATH', ''),
        // Имена ресурсов для журнала изменений (если API ждёт множественное число).
        'changes_resource_map' => [
            'counterparty' => 'counterparties',
            'contact' => 'contacts',
            'shipment' => 'shipments',
            'payment' => 'payments',
        ],
        'timeout' => Env::int('LASTOCHKA_TIMEOUT', 20),
        'retries' => Env::int('LASTOCHKA_RETRIES', 3),

        'auth' => [
            // bearer | api_key | basic | none
            'type' => Env::get('LASTOCHKA_AUTH_TYPE', 'bearer'),
            'token' => Env::get('LASTOCHKA_TOKEN', ''),
            'header' => Env::get('LASTOCHKA_AUTH_HEADER', 'X-API-Key'),
            'username' => Env::get('LASTOCHKA_USERNAME', ''),
            'password' => Env::get('LASTOCHKA_PASSWORD', ''),
        ],

        // Подпись исходящих запросов (если требуется «Ласточкой»).
        'signature' => [
            'secret' => Env::get('LASTOCHKA_SIGN_SECRET', ''),
            'header' => Env::get('LASTOCHKA_SIGN_HEADER', 'X-Lastochka-Signature'),
            'timestamp_header' => Env::get('LASTOCHKA_SIGN_TIMESTAMP_HEADER', 'X-Lastochka-Timestamp'),
        ],

        // Проверка входящих событий «Ласточки».
        // payload — брать полный объект из вебхука; id — добирать через API.
        'webhook_mode' => Env::get('LASTOCHKA_WEBHOOK_MODE', 'payload'),
        'webhook_secret' => Env::get('LASTOCHKA_WEBHOOK_SECRET', ''),
        'webhook_secret_previous' => Env::get('LASTOCHKA_WEBHOOK_SECRET_PREVIOUS', ''),
        'allowed_ips' => Env::list('LASTOCHKA_ALLOWED_IPS', []),
        'webhook_signature_header' => Env::get('LASTOCHKA_WEBHOOK_SIGNATURE_HEADER', 'X-Lastochka-Signature'),
        'webhook_timestamp_header' => Env::get('LASTOCHKA_WEBHOOK_TIMESTAMP_HEADER', 'X-Lastochka-Timestamp'),
        'webhook_tolerance' => Env::int('LASTOCHKA_WEBHOOK_TOLERANCE', 300),

        // Пути REST-ресурсов. Меняются под спецификацию «Ласточки».
        'paths' => [
            'counterparty' => Env::get('LASTOCHKA_PATH_COUNTERPARTY', '/counterparties'),
            'contact' => Env::get('LASTOCHKA_PATH_CONTACT', '/contacts'),
            'shipment' => Env::get('LASTOCHKA_PATH_SHIPMENT', '/shipments'),
            'payment' => Env::get('LASTOCHKA_PATH_PAYMENT', '/payments'),
        ],

        // Соответствие имён ресурсов в событиях и канонической модели.
        'resource_aliases' => [
            'shipment' => 'shipment',
            'shipments' => 'shipment',
            'order' => 'shipment',
            'orders' => 'shipment',
            'counterparty' => 'counterparty',
            'counterparties' => 'counterparty',
            'company' => 'counterparty',
            'companies' => 'counterparty',
            'contact' => 'contact',
            'contacts' => 'contact',
            'payment' => 'payment',
            'payments' => 'payment',
        ],
    ],

    'sync' => [
        // Если все данные ведутся в сделках — оставьте только shipment.
        // Если сделка ссылается на компанию/контакт — добавьте counterparty,contact.
        'entities' => Env::list('SYNC_ENTITIES', ['counterparty', 'contact', 'shipment']),

        // both | b24_to_lastochka | lastochka_to_b24 | off
        'direction' => [
            'counterparty' => Env::get('SYNC_DIR_COUNTERPARTY', 'both'),
            'contact' => Env::get('SYNC_DIR_CONTACT', 'both'),
            'shipment' => Env::get('SYNC_DIR_SHIPMENT', 'lastochka_to_b24'),
            'payment' => Env::get('SYNC_DIR_PAYMENT', 'off'),
        ],

        // Кто главный по конфликтующим полям.
        'conflict' => [
            'counterparty' => [
                'strategy' => 'newest_wins',
                'field_owners' => [
                    'inn' => 'b24',
                    'kpp' => 'b24',
                ],
            ],
            'contact' => [
                'strategy' => 'newest_wins',
                'field_owners' => [],
            ],
            'shipment' => [
                'strategy' => 'newest_wins',
                'field_owners' => [
                    'shipmentId' => 'lastochka',
                    'number' => 'lastochka',
                    'clientB24Id' => 'lastochka',
                    'clientLastochkaId' => 'lastochka',
                    'batchNumber' => 'lastochka',
                    'carrierId' => 'lastochka',
                    'route' => 'lastochka',
                    'weightKg' => 'lastochka',
                    'amount' => 'lastochka',
                    'currency' => 'lastochka',
                    'status' => 'lastochka',
                    'relatedShipmentId' => 'lastochka',
                ],
            ],
            'payment' => [
                'strategy' => 'newest_wins',
                'field_owners' => [],
            ],
        ],

        // Кто может создавать сущность. Для отправок — только «Ласточка».
        'create_from' => [
            'counterparty' => 'both',
            'contact' => 'both',
            'shipment' => Env::get('SYNC_CREATE_SHIPMENT', 'lastochka'),
            'payment' => 'lastochka',
        ],

        'pull_overlap_seconds' => Env::int('SYNC_PULL_OVERLAP_SECONDS', 120),
        'initial_lookback_days' => Env::int('SYNC_INITIAL_LOOKBACK_DAYS', 7),
        'batch_size' => Env::int('SYNC_BATCH_SIZE', 50),
        'retention_days' => Env::int('SYNC_RETENTION_DAYS', 14),
        'default_currency' => Env::get('SYNC_DEFAULT_CURRENCY', 'RUB'),
    ],
];
