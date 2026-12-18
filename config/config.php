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
        // Токен в query string не рекомендуется: попадает в access-логи.
        'health_allow_query_token' => Env::bool('HEALTH_ALLOW_QUERY_TOKEN', false),
    ],

    'storage' => [
        // full — хранить payload целиком (нужно для payload-mode);
        // masked — маскировать ПДн; hash — хранить только SHA-256.
        // masked/hash несовместимы с LASTOCHKA_WEBHOOK_MODE=payload.
        'event_payload_mode' => Env::get('EVENT_PAYLOAD_MODE', 'full'),
        'event_retention_days' => Env::int('EVENT_RETENTION_DAYS', 30),
    ],

    'db' => [
        'dsn' => Env::get('DB_DSN', 'sqlite:' . APP_ROOT . '/var/data.sqlite'),
        'username' => Env::get('DB_USERNAME'),
        'password' => Env::get('DB_PASSWORD'),
    ],

    'http' => [
        'timeout' => Env::int('HTTP_TIMEOUT', 20),
        'connect_timeout' => Env::int('HTTP_CONNECT_TIMEOUT', 10),
        'max_retry_seconds' => Env::int('HTTP_MAX_RETRY_SECONDS', 60),
        // Верхняя граница одной задержки Retry-After. Слишком большой
        // Retry-After не выходит за общий бюджет повторов.
        'max_retry_after_seconds' => Env::int('HTTP_MAX_RETRY_AFTER_SECONDS', 60),
        'retries' => Env::int('HTTP_RETRIES', 3),
        'max_body_bytes' => Env::int('HTTP_MAX_BODY_BYTES', 1048576),
    ],

    'queue' => [
        'lease_seconds' => Env::int('QUEUE_LEASE_SECONDS', 900),
        // 0 — авто: lease/3, не чаще раза в 5 секунд.
        'heartbeat_interval_seconds' => Env::int('QUEUE_HEARTBEAT_INTERVAL_SECONDS', 0),
    ],

    'logging' => [
        'file' => Env::get('LOG_FILE', APP_ROOT . '/var/logs/app.log'),
        'level' => Env::get('LOG_LEVEL', 'info'),
        'debug' => Env::bool('APP_DEBUG', false),
    ],

    'alerts' => [
        // Необязательный webhook для DLQ-уведомлений (Slack/Teams/свой сервис).
        // Пусто — уведомление остаётся только в логе (error).
        'webhook_url' => Env::get('ALERT_WEBHOOK_URL', ''),
        'timeout' => Env::int('ALERT_TIMEOUT', 10),
    ],

    'admin' => [
        // Панель /admin/. Пусто — панель полностью закрыта (безопасный дефолт).
        // Формат: login:password_или_hash:role, через запятую.
        //   role = admin | integration
        // Хеш — password_hash(); он же валидная htpasswd-запись для nginx.
        'users' => Env::get('ADMIN_USERS', ''),
        // Ключ подписи cookie. Пусто — выводится из ADMIN_USERS, тогда
        // смена пароля или добавление пользователя завершит все сессии.
        'secret' => Env::get('ADMIN_SECRET', ''),
        'session_seconds' => Env::int('ADMIN_SESSION_SECONDS', 43200),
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
        // Защита от replay: ts события обязателен и должен быть в окне.
        'webhook_tolerance' => Env::int('B24_WEBHOOK_TOLERANCE', 300),
        'webhook_require_timestamp' => Env::bool('B24_WEBHOOK_REQUIRE_TIMESTAMP', true),
        // Если отправки вынесены в отдельную воронку — укажите её CATEGORY_ID.
        // Пусто — модуль работает со всеми сделками.
        'deal_category_id' => Env::get('B24_DEAL_CATEGORY_ID', ''),
        // Пауза между запросами к REST: облако ограничивает ~2 запроса/сек.
        'min_interval_ms' => Env::int('B24_MIN_INTERVAL_MS', 550),
        // Таймаут одного HTTP-запроса к REST Битрикс24.
        'timeout' => Env::int('B24_TIMEOUT', 30),
        // Жёсткий бюджет внешних повторов RestClient (включая
        // QUERY_LIMIT_EXCEEDED в теле ответа). Вложенный HttpClient
        // получает только остаток этого бюджета.
        'max_retry_seconds' => Env::int('B24_MAX_RETRY_SECONDS', 60),
        'max_attempts' => Env::int('B24_MAX_ATTEMPTS', 3),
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
        // Подтверждена ли поставщиком поддержка Idempotency-Key для POST.
        // По умолчанию false: неоднозначный CREATE не повторяем автоматически.
        'idempotency_supported' => Env::bool('LASTOCHKA_IDEMPOTENCY_SUPPORTED', false),
        // Явная гарантия, что 429/425 не выполнили мутацию. Включать только
        // после подтверждения поставщиком; иначе POST/PATCH не повторяются.
        'retry_rate_limited_mutations' => Env::bool('LASTOCHKA_RETRY_RATE_LIMITED_MUTATIONS', false),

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
        // Включать после подтверждения, что поставщик всегда шлёт event_id.
        'webhook_require_event_id' => Env::bool('LASTOCHKA_WEBHOOK_REQUIRE_EVENT_ID', false),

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

        // Оставлено для обратной совместимости. B24-pull использует
        // составной курсор (DATE_MODIFY, ID), перекрытие не требуется.
        'pull_overlap_seconds' => Env::int('SYNC_PULL_OVERLAP_SECONDS', 120),
        'initial_lookback_days' => Env::int('SYNC_INITIAL_LOOKBACK_DAYS', 7),
        'batch_size' => Env::int('SYNC_BATCH_SIZE', 50),
        'retention_days' => Env::int('SYNC_RETENTION_DAYS', 14),
        'default_currency' => Env::get('SYNC_DEFAULT_CURRENCY', 'RUB'),
        // Сериализация синхронизации одной сущности.
        'lock_ttl_seconds' => Env::int('SYNC_LOCK_TTL_SECONDS', 600),
        // Неоднозначный CREATE по умолчанию уходит в DLQ, не повторяется.
        'retry_ambiguous_create' => Env::bool('SYNC_RETRY_AMBIGUOUS_CREATE', false),
        // Допустимое расхождение часов при newest_wins (секунды).
        'conflict_clock_skew_seconds' => Env::int('SYNC_CONFLICT_CLOCK_SKEW_SECONDS', 2),
        // Запрещать создание shipment/contact, если связанная компания
        // не найдена или не синхронизирована. false — прежнее best-effort
        // поведение (создать без COMPANY_ID).
        'require_linked_company' => Env::bool('SYNC_REQUIRE_LINKED_COMPANY', true),
    ],
];
