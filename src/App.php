<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24;

use Firmova\LastochkaB24\Admin\AdminActions;
use Firmova\LastochkaB24\Admin\AdminAuth;
use Firmova\LastochkaB24\Admin\AdminMappingActions;
use Firmova\LastochkaB24\Admin\AdminQueries;
use Firmova\LastochkaB24\Admin\AdminUser;
use Firmova\LastochkaB24\Bitrix24\EntityGateway;
use Firmova\LastochkaB24\Bitrix24\EventNormalizer as B24EventNormalizer;
use Firmova\LastochkaB24\Bitrix24\RestClient;
use Firmova\LastochkaB24\Bitrix24\UserFieldSetup;
use Firmova\LastochkaB24\Bitrix24\WebhookVerifier as B24WebhookVerifier;
use Firmova\LastochkaB24\Http\B24WebhookController;
use Firmova\LastochkaB24\Http\HealthController;
use Firmova\LastochkaB24\Http\LastochkaWebhookController;
use Firmova\LastochkaB24\Lastochka\ClientInterface;
use Firmova\LastochkaB24\Lastochka\EventNormalizer as LastochkaEventNormalizer;
use Firmova\LastochkaB24\Lastochka\HttpApiClient;
use Firmova\LastochkaB24\Lastochka\MockApiClient;
use Firmova\LastochkaB24\Lastochka\WebhookVerifier as LastochkaWebhookVerifier;
use Firmova\LastochkaB24\Queue\Worker;
use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Migrator;
use Firmova\LastochkaB24\Storage\Repository\AdminAuditRepository;
use Firmova\LastochkaB24\Storage\Repository\CursorRepository;
use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Storage\Repository\IdempotencyRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Storage\Repository\MetricsSnapshotRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\HttpClient;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Support\RateLimiter;
use Firmova\LastochkaB24\Support\AlertNotifier;
use Firmova\LastochkaB24\Sync\ConflictResolver;
use Firmova\LastochkaB24\Sync\Mapper;
use Firmova\LastochkaB24\Sync\SyncEngine;

/**
 * Простой контейнер зависимостей без фреймворка.
 */
final class App
{
    private ?Config $config = null;
    private ?Logger $logger = null;
    private ?Database $database = null;
    private ?HttpClient $httpClient = null;
    private ?RestClient $restClient = null;
    private ?EntityGateway $b24Gateway = null;
    private ?ClientInterface $lastochkaClient = null;
    private ?Mapper $mapper = null;
    private ?SyncEngine $syncEngine = null;
    private ?Worker $worker = null;

    /** @var array<string, mixed>|null */
    private ?array $mapping = null;

    public function __construct(?Config $config = null)
    {
        $this->config = $config;
    }

    public function config(): Config
    {
        return $this->config ??= Config::fromFile(APP_ROOT . '/config/config.php');
    }

    public function logger(): Logger
    {
        return $this->logger ??= new Logger(
            'app',
            (string) $this->config()->get('logging.file', ''),
            (string) $this->config()->get('logging.level', 'info'),
            (bool) $this->config()->get('logging.debug', false)
        );
    }

    public function db(): Database
    {
        return $this->database ??= new Database(
            (string) $this->config()->get('db.dsn', 'sqlite:' . APP_ROOT . '/var/data.sqlite'),
            $this->config()->get('db.username'),
            $this->config()->get('db.password')
        );
    }

    public function migrationsDir(): string
    {
        $driver = $this->db()->driver();

        return APP_ROOT . '/migrations/' . ($driver === 'mysql' ? 'mysql' : 'sqlite');
    }

    public function migrator(): Migrator
    {
        return new Migrator($this->db());
    }

    public function events(): EventRepository
    {
        return new EventRepository(
            $this->db(),
            $this->jobs(),
            (string) $this->config()->get('storage.event_payload_mode', 'full')
        );
    }

    public function jobs(): JobRepository
    {
        return new JobRepository($this->db());
    }

    public function maps(): MapRepository
    {
        return new MapRepository($this->db());
    }

    public function cursors(): CursorRepository
    {
        return new CursorRepository($this->db());
    }

    public function idempotency(): IdempotencyRepository
    {
        return new IdempotencyRepository($this->db());
    }

    public function syncLog(): SyncLogRepository
    {
        return new SyncLogRepository($this->db());
    }

    public function locks(): \Firmova\LastochkaB24\Storage\Repository\LockRepository
    {
        return new \Firmova\LastochkaB24\Storage\Repository\LockRepository($this->db());
    }

    public function conflictLog(): \Firmova\LastochkaB24\Storage\Repository\ConflictLogRepository
    {
        return new \Firmova\LastochkaB24\Storage\Repository\ConflictLogRepository($this->db());
    }

    public function http(): HttpClient
    {
        return $this->httpClient ??= new HttpClient(
            $this->logger(),
            (int) $this->config()->get('http.timeout', 20),
            (int) $this->config()->get('http.retries', 3),
            (int) $this->config()->get('http.connect_timeout', 10),
            (int) $this->config()->get('http.max_retry_seconds', 60),
            (int) $this->config()->get('http.max_retry_after_seconds', 60)
        );
    }

    public function alerts(): AlertNotifier
    {
        return new AlertNotifier(
            $this->logger(),
            $this->http(),
            (string) $this->config()->get('alerts.webhook_url', ''),
            (int) $this->config()->get('alerts.timeout', 10)
        );
    }

    public function rest(): RestClient
    {
        if ($this->restClient !== null) {
            return $this->restClient;
        }

        $webhook = (string) $this->config()->get('b24.inbound_webhook', '');
        if ($webhook === '') {
            throw new \RuntimeException('Не задан B24_INBOUND_WEBHOOK (входящий вебхук Битрикс24)');
        }

        $this->restClient = new RestClient(
            rtrim($webhook, '/') . '/',
            $this->http(),
            $this->logger(),
            ((int) $this->config()->get('b24.min_interval_ms', 550)) / 1000,
            new RateLimiter($this->db()),
            (int) $this->config()->get('b24.timeout', 30),
            (int) $this->config()->get('b24.max_retry_seconds', 60),
            (int) $this->config()->get('b24.max_attempts', 3)
        );

        return $this->restClient;
    }

    public function userFieldSetup(): UserFieldSetup
    {
        return new UserFieldSetup($this->rest());
    }

    public function b24(): EntityGateway
    {
        if ($this->b24Gateway !== null) {
            return $this->b24Gateway;
        }

        $category = $this->config()->get('b24.deal_category_id');
        $categoryId = ($category === null || $category === '') ? null : (int) $category;

        return $this->b24Gateway = new EntityGateway($this->rest(), $categoryId);
    }

    public function lastochka(): ClientInterface
    {
        if ($this->lastochkaClient !== null) {
            return $this->lastochkaClient;
        }

        $driver = (string) $this->config()->get('lastochka.driver', 'http');

        if ($driver === 'mock') {
            $this->lastochkaClient = new MockApiClient();

            return $this->lastochkaClient;
        }

        $baseUrl = (string) $this->config()->get('lastochka.base_url', '');
        if ($baseUrl === '') {
            throw new \RuntimeException('Не задан LASTOCHKA_BASE_URL');
        }

        $this->lastochkaClient = new HttpApiClient(
            $baseUrl,
            [
                'paths' => $this->config()->get('lastochka.paths', []),
                'changes_path' => $this->config()->get('lastochka.changes_path', ''),
                'changes_resource_map' => $this->config()->get('lastochka.changes_resource_map', []),
                'health_path' => $this->config()->get('lastochka.health_path', ''),
                'resource_aliases' => $this->config()->get('lastochka.resource_aliases', []),
                'auth' => $this->config()->get('lastochka.auth', []),
                'signature' => $this->config()->get('lastochka.signature', []),
                'timeout' => (int) $this->config()->get('lastochka.timeout', 20),
                'retries' => (int) $this->config()->get('lastochka.retries', 3),
                'idempotency_supported' => (bool) $this->config()->get('lastochka.idempotency_supported', false),
            ],
            $this->http(),
            $this->logger()
        );

        return $this->lastochkaClient;
    }

    public function mapper(): Mapper
    {
        if ($this->mapper !== null) {
            return $this->mapper;
        }

        $this->mapper = new Mapper($this->mapping());

        return $this->mapper;
    }

    /**
     * Действующий маппинг: из БД, если он там сохранён, иначе из файла.
     *
     * Файл остаётся фолбэком: пустая таблица или недоступная база
     * возвращают систему к прежнему поведению.
     *
     * @return array<string, mixed>
     */
    public function mapping(): array
    {
        if ($this->mapping !== null) {
            return $this->mapping;
        }

        $fromDb = $this->mappingRepository()->load();

        if ($fromDb !== []) {
            return $this->mapping = $fromDb;
        }

        /** @var array<string, mixed> $fromFile */
        $fromFile = require APP_ROOT . '/config/mapping.php';

        return $this->mapping = $fromFile;
    }

    /**
     * Карта статусов: из БД, если есть, иначе из файла.
     *
     * @return array{b24: array<string, string>, lastochka: array<string, string>, lastochka_write: array<string, string>}
     */
    public function stages(): array
    {
        $fromDb = $this->mappingRepository()->loadStages();

        if ($fromDb['b24'] !== [] || $fromDb['lastochka'] !== []) {
            return $fromDb;
        }

        /** @var array{b24: array<string, string>, lastochka: array<string, string>, lastochka_write: array<string, string>} $fromFile */
        $fromFile = require APP_ROOT . '/config/stages.php';

        return $fromFile;
    }

    public function syncEngine(): SyncEngine
    {
        return $this->syncEngine ??= new SyncEngine(
            $this->config(),
            $this->b24(),
            $this->lastochka(),
            $this->mapper(),
            $this->maps(),
            $this->cursors(),
            $this->jobs(),
            $this->syncLog(),
            new ConflictResolver(
                $this->config()->section('sync.conflict'),
                (int) $this->config()->get('sync.conflict_clock_skew_seconds', 2)
            ),
            $this->logger(),
            $this->idempotency(),
            $this->locks(),
            $this->conflictLog()
        );
    }

    public function monitor(): \Firmova\LastochkaB24\Diagnostics\Monitor
    {
        return new \Firmova\LastochkaB24\Diagnostics\Monitor(
            $this->events(),
            $this->jobs(),
            $this->cursors(),
            $this->syncLog(),
            $this->conflictLog()
        );
    }

    public function reconciler(): \Firmova\LastochkaB24\Sync\Reconciler
    {
        return new \Firmova\LastochkaB24\Sync\Reconciler(
            $this->maps(),
            $this->b24(),
            $this->lastochka(),
            $this->mapper(),
            $this->logger()
        );
    }

    public function worker(): Worker
    {
        return $this->worker ??= new Worker(
            $this->jobs(),
            $this->idempotency(),
            $this->syncEngine(),
            $this->config(),
            $this->logger(),
            null,
            $this->events(),
            $this->alerts()
        );
    }

    public function b24WebhookVerifier(): B24WebhookVerifier
    {
        return new B24WebhookVerifier(
            (string) $this->config()->get('b24.outgoing_token', ''),
            (string) $this->config()->get('b24.domain', '') ?: null,
            (string) $this->config()->get('b24.member_id', '') ?: null,
            (string) $this->config()->get('b24.outgoing_token_previous', '') ?: null,
            (int) $this->config()->get('b24.webhook_tolerance', 300),
            (bool) $this->config()->get('b24.webhook_require_timestamp', true)
        );
    }

    public function lastochkaWebhookVerifier(): LastochkaWebhookVerifier
    {
        return new LastochkaWebhookVerifier(
            (string) $this->config()->get('lastochka.webhook_secret', ''),
            (string) $this->config()->get('lastochka.webhook_signature_header', 'X-Lastochka-Signature'),
            (string) $this->config()->get('lastochka.webhook_timestamp_header', 'X-Lastochka-Timestamp'),
            (int) $this->config()->get('lastochka.webhook_tolerance', 300),
            (string) $this->config()->get('lastochka.webhook_secret_previous', '') ?: null
        );
    }

    public function b24WebhookController(): B24WebhookController
    {
        return new B24WebhookController(
            $this->b24WebhookVerifier(),
            new B24EventNormalizer(),
            $this->events(),
            $this->syncEngine(),
            $this->logger(),
            (int) $this->config()->get('http.max_body_bytes', 1048576),
            (array) $this->config()->get('b24.allowed_ips', [])
        );
    }

    public function lastochkaWebhookController(): LastochkaWebhookController
    {
        return new LastochkaWebhookController(
            $this->lastochkaWebhookVerifier(),
            new LastochkaEventNormalizer($this->config()->section('lastochka.resource_aliases')),
            $this->events(),
            $this->syncEngine(),
            $this->logger(),
            (string) $this->config()->get('lastochka.webhook_mode', 'payload') === 'payload',
            (int) $this->config()->get('http.max_body_bytes', 1048576),
            (array) $this->config()->get('lastochka.allowed_ips', []),
            ['application/json'],
            (bool) $this->config()->get('lastochka.webhook_require_event_id', false)
        );
    }

    public function healthController(): HealthController
    {
        return new HealthController(
            $this->db(),
            $this->events(),
            $this->jobs(),
            $this->maps(),
            $this->cursors(),
            $this->syncLog(),
            $this->config(),
            $this->logger()
        );
    }

    public function adminAudit(): AdminAuditRepository
    {
        return new AdminAuditRepository($this->db());
    }

    public function metricsSnapshots(): MetricsSnapshotRepository
    {
        return new MetricsSnapshotRepository($this->db());
    }

    public function adminQueries(): AdminQueries
    {
        return new AdminQueries($this->db());
    }

    public function mappingInspector(): \Firmova\LastochkaB24\Admin\MappingInspector
    {
        return new \Firmova\LastochkaB24\Admin\MappingInspector($this->mapping(), $this->mappingRepository());
    }

    public function mappingRepository(): \Firmova\LastochkaB24\Storage\Repository\MappingRepository
    {
        return new \Firmova\LastochkaB24\Storage\Repository\MappingRepository($this->db());
    }

    public function adminMappingActions(): AdminMappingActions
    {
        return new AdminMappingActions($this->mappingRepository(), $this->adminAudit());
    }

    /**
     * Проверка полей в Битрикс24. Создаётся только по запросу из панели:
     * конструктор не обращается к сети, но RestClient требует настроенный
     * входящий вебхук и может бросить исключение.
     */
    public function fieldChecker(): \Firmova\LastochkaB24\Admin\FieldChecker
    {
        return \Firmova\LastochkaB24\Admin\FieldChecker::fromRest(
            $this->rest(),
            $this->mappingInspector(),
            $this->logger()->error(...)
        );
    }

    public function adminActions(): AdminActions
    {
        return new AdminActions($this->jobs(), $this->locks(), $this->adminAudit());
    }

    public function adminAuth(): AdminAuth
    {
        return AdminAuth::fromConfig($this->config(), $this->logger());
    }

    public function adminController(): \Firmova\LastochkaB24\Admin\AdminController
    {
        return new \Firmova\LastochkaB24\Admin\AdminController(
            $this->adminAuth(),
            $this->adminQueries(),
            $this->adminActions(),
            $this->monitor(),
            $this->syncLog(),
            $this->adminAudit(),
            $this->metricsSnapshots(),
            $this->conflictLog(),
            $this->logger(),
            $this->config(),
            $this->mappingInspector(),
            $this->adminMappingActions(),
            fn (): \Firmova\LastochkaB24\Admin\FieldChecker => $this->fieldChecker()
        );
    }
}
