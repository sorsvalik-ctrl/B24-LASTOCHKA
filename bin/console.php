#!/usr/bin/env php
<?php

declare(strict_types=1);

use Firmova\LastochkaB24\App;

require dirname(__DIR__) . '/bootstrap.php';

$app = new App();

$argv = $_SERVER['argv'] ?? [];
array_shift($argv);

$command = (string) (array_shift($argv) ?? 'help');
$options = [];
$positional = [];

foreach ($argv as $arg) {
    if (str_starts_with($arg, '--')) {
        $parts = explode('=', substr($arg, 2), 2);
        $options[$parts[0]] = $parts[1] ?? true;
        continue;
    }

    $positional[] = $arg;
}

/**
 * @param array<string, mixed>|string $data
 */
function out(array|string $data): void
{
    if (is_string($data)) {
        fwrite(STDOUT, $data . PHP_EOL);

        return;
    }

    fwrite(STDOUT, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}

try {
    switch ($command) {
        case 'migrate':
            $applied = $app->migrator()->migrate($app->migrationsDir());
            out(['applied' => $applied, 'driver' => $app->db()->driver()]);
            break;

        case 'status':
            out([
                'app' => [
                    'env' => $app->config()->get('app.env'),
                    'timezone' => $app->config()->get('app.timezone'),
                    'entities' => $app->config()->get('sync.entities'),
                    'direction' => $app->config()->get('sync.direction'),
                    'create_from' => $app->config()->get('sync.create_from'),
                    'b24_deal_category_id' => $app->config()->get('b24.deal_category_id'),
                    'lastochka_driver' => $app->config()->get('lastochka.driver'),
                ],
                'database' => [
                    'driver' => $app->db()->driver(),
                    'dsn' => $app->config()->get('db.dsn'),
                ],
                'queue' => $app->jobs()->stats(),
                'events' => $app->events()->stats(),
                'maps' => $app->maps()->stats(),
                'cursors' => $app->cursors()->all(),
                'last_sync' => $app->syncLog()->recent(10),
            ]);
            break;

        case 'b24:ping':
            out(['ok' => $app->b24()->ping()]);
            break;

        case 'b24:setup-fields':
            out($app->userFieldSetup()->setup(isset($options['apply'])));
            break;

        case 'b24:stages':
            $categories = $app->rest()->result('crm.dealcategory.list', []);
            $stages = [0 => $app->rest()->result('crm.dealcategory.stage.list', ['id' => 0])];

            if (is_array($categories)) {
                foreach ($categories as $category) {
                    $categoryId = (int) ($category['ID'] ?? 0);
                    if ($categoryId > 0) {
                        $stages[$categoryId] = $app->rest()->result('crm.dealcategory.stage.list', ['id' => $categoryId]);
                    }
                }
            }

            out(['categories' => $categories, 'stages' => $stages]);
            break;

        case 'lastochka:ping':
            out(['ok' => $app->lastochka()->ping()]);
            break;

        case 'queue:work':
            $limit = (int) ($options['limit'] ?? 100);
            $sleep = (int) ($options['sleep'] ?? 5);
            $queue = (string) ($options['queue'] ?? 'default');

            if (isset($options['once'])) {
                out($app->worker()->runOnce($limit, $queue));
            } else {
                out($app->worker()->runForever($sleep, $limit, $queue));
            }
            break;

        case 'queue:list':
            $status = isset($options['status']) ? (string) $options['status'] : null;
            $limit = (int) ($options['limit'] ?? 50);
            out($app->jobs()->list($status, $limit));
            break;

        case 'queue:retry':
            $force = isset($options['force']);

            if (isset($options['all'])) {
                out(['retried' => $app->jobs()->retryAllFailed((string) ($options['status'] ?? 'dead'), $force)]);
                break;
            }

            $id = (int) ($positional[0] ?? 0);
            if ($id <= 0) {
                throw new RuntimeException('Укажите ID задачи: queue:retry <id> [--force] или queue:retry --all [--force]');
            }

            $app->jobs()->retry($id, $force);
            out(['retried' => $id]);
            break;

        case 'queue:purge':
            out(['purged' => $app->jobs()->purgeCompleted((int) ($options['days'] ?? 14))]);
            break;

        case 'queue:recover':
            out($app->jobs()->reclaimExpired((int) ($options['limit'] ?? 100)));
            break;

        case 'queue:recover-events':
            out($app->worker()->recoverMissingEvents((int) ($options['limit'] ?? 100)));
            break;

        case 'monitor':
            out($app->monitor()->snapshot());
            break;

        case 'metrics:snapshot':
            // Снимок пишется отдельным cron-вызовом: история нужна для
            // будущих графиков, а не для текущей панели.
            $snapshot = $app->monitor()->snapshot();
            $id = $app->metricsSnapshots()->record($snapshot);
            out(['snapshot_id' => $id, 'captured_at' => $snapshot['time']]);
            break;

        case 'mapping:import':
            // Перенос текущего config/mapping.php и config/stages.php в БД.
            // Дальше источник правды — БД; файл остаётся фолбэком.
            /** @var array<string, mixed> $mapping */
            $mapping = require APP_ROOT . '/config/mapping.php';
            /** @var array<string, mixed> $stages */
            $stages = require APP_ROOT . '/config/stages.php';

            $app->mappingRepository()->save($mapping, $stages);

            $entities = 0;
            $fields = 0;

            foreach ($mapping as $config) {
                $entities++;
                $fields += count($config['b24']['fields'] ?? []);
            }

            out([
                'imported' => [
                    'entities' => $entities,
                    'fields' => $fields,
                    'statuses' => count($stages['b24'] ?? []) + count($stages['lastochka'] ?? []) + count($stages['lastochka_write'] ?? []),
                ],
            ]);
            break;

        case 'mapping:show':
            out([
                'populated' => $app->mappingRepository()->isPopulated(),
                'entities' => array_keys($app->mapping()),
                'stages' => $app->stages(),
            ]);
            break;

        case 'admin:hash':
            $password = (string) ($options['password'] ?? $positional[0] ?? '');

            if ($password === '') {
                // Пароль не принимаем аргументом, если он не задан: это
                // попадёт в историю shell. Лучше через переменную окружения.
                $password = (string) getenv('ADMIN_PASSWORD');
            }

            if ($password === '') {
                throw new RuntimeException(
                    'Укажите пароль: ADMIN_PASSWORD=... php bin/console.php admin:hash, или admin:hash --password=...'
                );
            }

            out(['hash' => password_hash($password, PASSWORD_BCRYPT)]);
            break;

        case 'events:cleanup':
            out(['purged' => $app->events()->purgeProcessed((int) ($options['days'] ?? 30))]);
            break;

        case 'conflicts:list':
            out($app->conflictLog()->recent((int) ($options['limit'] ?? 50)));
            break;

        case 'reconcile':
            out($app->reconciler()->report((int) ($options['limit'] ?? 100)));
            break;

        case 'sync:pull':
            $direction = (string) ($positional[0] ?? 'all');
            $entityArg = $positional[1] ?? null;
            $entities = $entityArg !== null
                ? [$entityArg]
                : (array) $app->config()->get('sync.entities', []);

            $result = [];

            foreach ($entities as $entity) {
                if ($direction === 'b24' || $direction === 'all') {
                    $result['b24'][$entity] = $app->syncEngine()->pullB24($entity);
                }

                if ($direction === 'lastochka' || $direction === 'all') {
                    $result['lastochka'][$entity] = $app->syncEngine()->pullLastochka($entity);
                }
            }

            out($result);
            break;

        case 'sync:entity':
            $direction = (string) ($positional[0] ?? '');
            $type = (string) ($positional[1] ?? '');
            $id = (string) ($positional[2] ?? '');

            if (!in_array($direction, ['b24', 'lastochka'], true) || $type === '' || $id === '') {
                throw new RuntimeException('Формат: sync:entity <b24|lastochka> <entity_type> <id>');
            }

            out(
                $direction === 'b24'
                    ? $app->syncEngine()->syncFromB24($type, $id)
                    : $app->syncEngine()->syncFromLastochka($type, $id)
            );
            break;

        case 'map:list':
            out($app->maps()->all((int) ($options['limit'] ?? 100)));
            break;

        case 'events:list':
            out($app->events()->recent((int) ($options['limit'] ?? 50)));
            break;

        case 'log:list':
            out($app->syncLog()->recent((int) ($options['limit'] ?? 50)));
            break;

        case 'help':
        default:
            out(
                "Доступные команды:\n"
                . "  migrate                              применить миграции БД\n"
                . "  status                               состояние очереди и синхронизации\n"
                . "  b24:ping                             проверить входящий вебхук Битрикс24\n"
                . "  b24:setup-fields [--apply]           создать UF-поля (по умолчанию план)\n"
                . "  b24:stages                           список воронок и стадий сделок\n"
                . "  lastochka:ping                       проверить доступ к API «Ласточки»\n"
                . "  queue:work [--once] [--limit=N]      обработать очередь\n"
                . "  queue:list [--status=pending]        список задач\n"
                . "  queue:retry <id> | --all [--force]    повторить задачу(и)\n"
                . "  queue:recover                        вернуть задачи с истёкшим lease\n"
                . "  queue:recover-events                 создать задачи для событий без задач\n"
                . "  queue:purge [--days=N]               удалить завершённые задачи\n"
                . "  monitor                              метрики очереди и синхронизации\n"
                . "  metrics:snapshot                     записать снимок метрик (для графиков)\n"
                . "  admin:hash                           получить хеш пароля для ADMIN_USERS\n"
                . "  mapping:import                       перенести маппинг из файла в БД\n"
                . "  mapping:show                         показать действующий маппинг\n"
                . "  events:cleanup [--days=N]            удалить только обработанные события\n"
                . "  conflicts:list                       журнал конфликтов полей\n"
                . "  reconcile [--limit=N]                диагностика расхождений ID\n"
                . "  sync:pull [b24|lastochka|all] [type] догрузить изменения\n"
                . "  sync:entity <b24|lastochka> <type> <id>\n"
                . "  map:list                             таблица соответствия ID\n"
                . "  events:list                          последние события\n"
                . "  log:list                             журнал синхронизации\n"
            );
            break;
    }
} catch (Throwable $e) {
    $app->logger()->error('Ошибка команды CLI', [
        'command' => $command,
        'error' => $e->getMessage(),
        'exception' => $e::class,
    ]);

    fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
