<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Admin;

use Firmova\LastochkaB24\Admin\AdminMappingActions;
use Firmova\LastochkaB24\Admin\FieldChecker;
use Firmova\LastochkaB24\Diagnostics\Monitor;
use Firmova\LastochkaB24\Storage\Repository\AdminAuditRepository;
use Firmova\LastochkaB24\Storage\Repository\ConflictLogRepository;
use Firmova\LastochkaB24\Storage\Repository\MetricsSnapshotRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Support\PiiMasker;

/**
 * HTTP-контроллер панели /admin/.
 *
 * Роутинг:
 *   GET/POST /admin/login   — вход
 *   POST     /admin/logout  — выход
 *   GET      /admin/        — обзор
 *   GET      /admin/jobs    — очередь
 *   GET      /admin/jobs/{id} — деталь задачи
 *   GET      /admin/errors  — ошибки
 *   GET      /admin/locks   — блокировки
 *   GET      /admin/sync    — журнал успешных/пропущенных операций
 *   GET      /admin/map     — карта ID, конфликты, курсоры
 *   POST     /admin/action  — действия (retry, kill, release locks)
 *
 * Все POST защищены CSRF-токеном и записываются в аудит.
 */
final class AdminController
{
    public const BASE = '/admin';

    public function __construct(
        private readonly AdminAuth $auth,
        private readonly AdminQueries $queries,
        private readonly AdminActions $actions,
        private readonly Monitor $monitor,
        private readonly SyncLogRepository $syncLog,
        private readonly AdminAuditRepository $audit,
        private readonly MetricsSnapshotRepository $snapshots,
        private readonly ConflictLogRepository $conflicts,
        private readonly Logger $logger,
        private readonly Config $config,
        private readonly MappingInspector $mapping,
        private readonly AdminMappingActions $mappingActions,
        /** @var \Closure(): FieldChecker */
        private readonly \Closure $checkerFactory
    ) {
    }

    public function handle(): void
    {
        if (!$this->enabled()) {
            $this->markDisabled();

            return;
        }

        $this->securityHeaders();

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        $path = '/' . trim(substr($path, strlen(self::BASE)), '/');

        if ($path === '/login') {
            $method === 'POST' ? $this->login() : $this->loginForm();

            return;
        }

        if ($path === '/logout') {
            $this->logout();

            return;
        }

        $user = $this->currentUser();

        if ($user === null) {
            $this->redirect(self::BASE . '/login');

            return;
        }

        if ($method === 'POST' && $path === '/action') {
            $this->action($user);

            return;
        }

        if ($method !== 'GET') {
            $this->render(405, 'Метод не поддерживается', $this->baseView($user));

            return;
        }

        $this->route($user, $path);
    }

    public function enabled(): bool
    {
        return trim((string) $this->config->get('admin.users', '')) !== '';
    }

    public function markDisabled(): void
    {
        // Панель выключена: отвечаем 404, чтобы не подтверждать её наличие.
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Not Found\n";
    }

    // ---------------------------------------------------------------- страницы

    private function route(AdminUser $user, string $path): void
    {
        if (preg_match('#^/jobs/(\d+)$#', $path, $m) === 1) {
            $this->jobDetail($user, (int) $m[1]);

            return;
        }

        switch ($path) {
            case '':
            case '/':
                $this->dashboard($user);
                break;

            case '/jobs':
                $this->jobsPage($user);
                break;

            case '/errors':
                $this->errorsPage($user);
                break;

            case '/locks':
                $this->locksPage($user);
                break;

            case '/sync':
                $this->syncPage($user);
                break;

            case '/map':
                $this->mapPage($user);
                break;

            case '/fields':
                $this->fieldsPage($user);
                break;

            case '/fields/check':
                $this->fieldsCheckPage($user);
                break;

            default:
                $this->render(404, 'Страница не найдена', $this->baseView($user));
        }
    }

    private function dashboard(AdminUser $user): void
    {
        $snapshot = $this->monitor->snapshot();
        $errors = $this->queries->errors(24);
        $health = $this->health($snapshot);

        $this->renderView('dashboard', $this->baseView($user) + [
            'title' => 'Обзор',
            'nav' => 'dashboard',
            'snapshot' => $snapshot,
            'health' => $health,
            'errors' => $errors,
            'recentLog' => $this->syncLog->recent(10),
            'audit' => $this->audit->recent(8),
        ]);
    }

    private function jobsPage(AdminUser $user): void
    {
        $filters = [
            'status' => (string) ($_GET['status'] ?? ''),
            'job_type' => (string) ($_GET['job_type'] ?? ''),
            'q' => (string) ($_GET['q'] ?? ''),
            'page' => (int) ($_GET['page'] ?? 1),
        ];

        $this->renderView('jobs', $this->baseView($user) + [
            'title' => 'Очередь',
            'nav' => 'jobs',
            'filters' => $filters,
            'result' => $this->queries->jobs($filters),
            'jobTypes' => array_map(static fn (array $r): string => (string) $r['job_type'], $this->queries->jobTypes()),
            'stats' => $this->monitor->snapshot()['queue'],
        ]);
    }

    private function jobDetail(AdminUser $user, int $id): void
    {
        $job = $this->queries->job($id);

        if ($job === null) {
            $this->render(404, 'Задача не найдена', $this->baseView($user));

            return;
        }

        $payload = json_decode((string) ($job['payload'] ?? ''), true);
        $payload = is_array($payload) ? $payload : [];
        $showRaw = $user->canSeeRawPayload() && isset($_GET['raw']);

        $this->renderView('job', $this->baseView($user) + [
            'title' => 'Задача #' . $id,
            'nav' => 'jobs',
            'job' => $job,
            'payload' => $showRaw ? $payload : PiiMasker::mask($payload),
            'raw' => $showRaw,
            'event' => isset($job['event_id']) && $job['event_id'] !== null
                ? $this->queries->event((int) $job['event_id'])
                : null,
            'audit' => $this->audit->recent(200),
        ]);
    }

    private function errorsPage(AdminUser $user): void
    {
        $hours = in_array((int) ($_GET['hours'] ?? 24), [1, 24, 168, 720], true) ? (int) $_GET['hours'] : 24;
        $failedEvents = $this->queries->events(['status' => 'failed']);

        $this->renderView('errors', $this->baseView($user) + [
            'title' => 'Ошибки',
            'nav' => 'errors',
            'hours' => $hours,
            'errors' => $this->queries->errors($hours),
            'failedEvents' => $failedEvents,
        ]);
    }

    private function locksPage(AdminUser $user): void
    {
        $data = $this->queries->locks();

        $this->renderView('locks', $this->baseView($user) + [
            'title' => 'Блокировки',
            'nav' => 'locks',
            'locks' => $data['locks'],
            'running' => $data['running'],
        ]);
    }

    private function syncPage(AdminUser $user): void
    {
        $filters = [
            'result' => (string) ($_GET['result'] ?? ''),
            'direction' => (string) ($_GET['direction'] ?? ''),
            'page' => (int) ($_GET['page'] ?? 1),
        ];

        $this->renderView('sync', $this->baseView($user) + [
            'title' => 'Журнал синхронизации',
            'nav' => 'sync',
            'filters' => $filters,
            'result' => $this->queries->syncLog($filters),
            'lastSuccess' => $this->syncLog->lastSuccessByDirection(),
        ]);
    }

    private function mapPage(AdminUser $user): void
    {
        $this->renderView('map', $this->baseView($user) + [
            'title' => 'Карта ID и состояние',
            'nav' => 'map',
            'maps' => $this->queries->entityMap(100),
            'conflicts' => $this->queries->conflicts(50),
            'cursors' => $this->queries->cursors(),
            'rateLimits' => $this->queries->rateLimits(),
            'snapshots' => $this->snapshots->recent(10),
        ]);
    }

    private function fieldsCheckPage(AdminUser $user): void
    {
        $requested = (string) ($_GET['entity'] ?? '');
        $entities = $this->mapping->entities();

        $checker = null;
        $error = null;
        $results = [];

        try {
            $checker = $this->checker();
        } catch (\Throwable $e) {
            // Нет входящего вебхука или REST недоступен — показываем
            // причину, а не страницу ошибки.
            $error = $e->getMessage();
        }

        if ($checker !== null) {
            if (in_array($requested, $entities, true)) {
                $results = [$checker->check($requested)];
            } else {
                $results = $checker->checkAll();
            }
        }

        $this->renderView('fields_check', $this->baseView($user) + [
            'title' => 'Проверка полей в Битрикс24',
            'nav' => 'fields',
            'entities' => $entities,
            'requested' => $requested,
            'results' => $results,
            'error' => $error,
        ]);
    }

    private function checker(): FieldChecker
    {
        return ($this->checkerFactory)();
    }

    /**
     * Экран «Поля»: таблица, правка поля, карта статусов.
     */
    private function fieldsPage(AdminUser $user): void
    {
        $entities = $this->mapping->entities();
        $selected = (string) ($_GET['entity'] ?? '');

        if (!in_array($selected, $entities, true)) {
            $selected = $entities[0] ?? '';
        }

        $this->renderView('fields', $this->baseView($user) + [
            'title' => 'Поля и маппинг',
            'nav' => 'fields',
            'entities' => $entities,
            'selected' => $selected,
            'summary' => $selected !== '' ? $this->mapping->summary($selected) : [],
            'fields' => $selected !== '' ? $this->mapping->fields($selected) : [],
            'stages' => MappingInspector::stages($this->mapping->effectiveStages()),
            'statusRows' => $this->mapping->statusRows('b24'),
            'statusRowsLastochka' => $this->mapping->statusRows('lastochka'),
            'statusRowsWrite' => $this->mapping->statusRows('lastochka_write'),
            'dbPopulated' => $this->mapping->dbPopulated(),
            'transforms' => AdminMappingActions::TRANSFORMS,
        ]);
    }

    // ------------------------------------------------------------------ вход

    private function loginForm(string $error = ''): void
    {
        if ($this->currentUser() !== null) {
            $this->redirect(self::BASE);

            return;
        }

        $this->renderView('login', [
            'title' => 'Вход в панель',
            'navKey' => 'login',
            'error' => $error,
        ]);
    }

    private function login(): void
    {
        $login = trim((string) ($_POST['login'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        // Простая защита от подбора: не больше 10 попыток в минуту с одного IP.
        if (!$this->loginRateAllowed()) {
            http_response_code(429);
            $this->loginForm('Слишком много попыток. Подождите минуту.');

            return;
        }

        $user = $this->auth->login($login, $password);

        if ($user === null) {
            http_response_code(401);
            $this->loginForm('Неверный логин или пароль.');
            $this->audit->add($login !== '' ? $login : 'unknown', 'anonymous', 'login', null, 'error', 'Неверный логин или пароль', $this->ip());

            return;
        }

        $cookie = $this->auth->issue($user);
        $this->setCookie($cookie);

        $this->logger->info('admin: сессия открыта', ['login' => $user->login, 'ip' => $this->ip()]);
        $this->redirect(self::BASE);
    }

    private function logout(): void
    {
        $user = $this->currentUser();

        if ($user !== null) {
            $this->logger->info('admin: выход', ['login' => $user->login]);
            $this->audit->add($user->login, $user->role, 'logout', null, 'ok', null, $this->ip());
        }

        $this->setCookie('', -3600);
        $this->redirect(self::BASE . '/login');
    }

    // -------------------------------------------------------------- действия

    private function action(AdminUser $user): void
    {
        $cookie = (string) ($_COOKIE[AdminAuth::COOKIE] ?? '');
        $csrf = (string) ($_POST['csrf'] ?? '');
        $name = (string) ($_POST['action'] ?? '');
        $id = (int) ($_POST['id'] ?? 0);
        $force = isset($_POST['force']);
        $back = (string) ($_POST['back'] ?? self::BASE);

        // Возврат только внутрь панели: не даём использовать панель
        // как open redirect.
        if (!str_starts_with($back, self::BASE)) {
            $back = self::BASE;
        }

        if (!$this->auth->checkCsrf($user, $cookie, $csrf)) {
            $this->audit->add($user->login, $user->role, 'csrf', $name, 'error', 'Неверный CSRF-токен', $this->ip());
            $this->flashRedirect($back, 'Неверный CSRF-токен. Обновите страницу.', 'error');

            return;
        }

        if (!$user->canAct()) {
            $this->flashRedirect($back, 'Недостаточно прав для действий.', 'error');

            return;
        }

        $result = match ($name) {
            'job.retry' => $this->actions->retryJob($user, $id, $force, $this->ip()),
            'job.kill' => $this->actions->killJob($user, $id, $this->ip()),
            'jobs.retry_all' => $this->actions->retryAll($user, $force, $this->ip()),
            'locks.release_expired' => $this->actions->releaseExpiredLocks($user, $this->ip()),
            'mapping.field' => $this->mappingActions->updateField(
                $user,
                (string) ($_POST['entity'] ?? ''),
                (string) ($_POST['canonical'] ?? ''),
                $_POST,
                $this->ip()
            ),
            'mapping.status.add' => $this->mappingActions->addStatus(
                $user,
                (string) ($_POST['kind'] ?? ''),
                (string) ($_POST['source'] ?? ''),
                (string) ($_POST['canonical'] ?? ''),
                $this->ip()
            ),
            'mapping.status.delete' => $this->mappingActions->deleteStatus($user, $id, $this->ip()),
            default => ['ok' => false, 'message' => 'Неизвестное действие'],
        };

        $this->flashRedirect($back, $result['message'], $result['ok'] ? 'ok' : 'error');
    }

    // -------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private function baseView(AdminUser $user): array
    {
        $cookie = (string) ($_COOKIE[AdminAuth::COOKIE] ?? '');

        return [
            'user' => $user,
            'csrf' => $this->auth->csrfToken($user, $cookie),
            'base' => self::BASE,
            'flash' => $this->takeFlash(),
            'brand' => 'Ласточка · Битрикс24',
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array{level: string, label: string, reasons: list<string>}
     */
    private function health(array $snapshot): array
    {
        $queue = is_array($snapshot['queue'] ?? null) ? $snapshot['queue'] : [];
        $events = is_array($snapshot['events'] ?? null) ? $snapshot['events'] : [];
        $reasons = [];

        $level = 'ok';

        $escalate = static function (string $to) use (&$level): void {
            $order = ['ok' => 0, 'warn' => 1, 'critical' => 2];
            if ($order[$to] > $order[$level]) {
                $level = $to;
            }
        };

        $dead = (int) ($queue['dead'] ?? 0);
        $stuck = (int) ($queue['stuck_running'] ?? 0);
        $pending = (int) ($queue['pending'] ?? 0);
        $running = (int) ($queue['running'] ?? 0);
        $oldest = $queue['oldest_pending_age_seconds'] ?? null;
        $syncErrors = (int) ($snapshot['recent_failures'] ?? 0);
        $withoutJobs = (int) ($events['without_jobs'] ?? 0);

        if ($stuck > 0) {
            $escalate('critical');
            $reasons[] = "Зависших задач с истёкшим lease: {$stuck}";
        }

        if ($dead > 0) {
            $escalate('warn');
            $reasons[] = "Задач в DLQ: {$dead}";
        }

        if ($oldest !== null && (int) $oldest > 900) {
            $escalate('warn');
            $reasons[] = 'Самая старая задача ждёт ' . View::duration((int) $oldest);
        }

        if ($pending > 0 && $running === 0) {
            $escalate('critical');
            $reasons[] = 'Очередь не обрабатывается: есть pending, нет ни одного воркера в работе';
        }

        if ($withoutJobs > 0) {
            $escalate('warn');
            $reasons[] = "Событий без задач: {$withoutJobs}";
        }

        if ($syncErrors > 0) {
            $escalate('warn');
            $reasons[] = "Ошибок синхронизации: {$syncErrors}";
        }

        return [
            'level' => $level,
            'label' => $level === 'ok' ? 'Всё в порядке' : ($level === 'warn' ? 'Есть предупреждения' : 'Требуется внимание'),
            'reasons' => $reasons,
        ];
    }

    private function currentUser(): ?AdminUser
    {
        return $this->auth->verify((string) ($_COOKIE[AdminAuth::COOKIE] ?? ''));
    }

    private function loginRateAllowed(): bool
    {
        $dir = APP_ROOT . '/var/admin-ratelimit';
        $file = $dir . '/' . sha1($this->ip()) . '.txt';

        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            // Не блокируем вход из-за проблем с каталогом: это защита,
            // а не основной механизм.
            return true;
        }

        $now = time();
        $attempts = [];

        if (is_file($file)) {
            $raw = (string) @file_get_contents($file);
            foreach (explode("\n", $raw) as $line) {
                $ts = (int) trim($line);
                if ($ts > $now - 60) {
                    $attempts[] = $ts;
                }
            }
        }

        if (count($attempts) >= 10) {
            return false;
        }

        $attempts[] = $now;
        @file_put_contents($file, implode("\n", $attempts), LOCK_EX);

        return true;
    }

    private function setCookie(string $value, ?int $expires = null): void
    {
        $secure = $this->isSecure();
        $lifetime = $expires ?? time() + $this->auth->sessionSeconds();

        // Формат Expires + Max-Age вручную: самая широкая совместимость
        // (включая curl и прокси), без зависимости от версии setcookie().
        $header = 'Set-Cookie: ' . AdminAuth::COOKIE . '=' . rawurlencode($value)
            . '; Expires=' . gmdate('D, d M Y H:i:s', $lifetime) . ' GMT'
            . '; Max-Age=' . ($expires === null ? $this->auth->sessionSeconds() : 0)
            . '; Path=' . self::BASE
            . ($secure ? '; Secure' : '')
            . '; HttpOnly; SameSite=Strict';

        header($header);
    }

    private function isSecure(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    /**
     * Flash-сообщение без зависимости от сессии: кладём подписанный фрагмент
     * в cookie отдельно от сессии. Подпись защищает от подстановки текста.
     */
    private function flashRedirect(string $location, string $message, string $type): void
    {
        $payload = json_encode(['m' => mb_substr($message, 0, 500), 't' => $type], JSON_UNESCAPED_UNICODE);
        $encoded = rtrim(strtr(base64_encode((string) $payload), '+/', '-_'), '=');
        $sig = substr(hash_hmac('sha256', $encoded, $this->flashKey()), 0, 16);

        // Срок берём от момента, когда оператор откроет следующую страницу:
        // 60 секунд от выдачи cookie могут истечь раньше, чем браузер
        // запросит страницу после redirect.
        header('Set-Cookie: lastochka_admin_flash=' . rawurlencode($encoded . '.' . $sig)
            . '; Expires=' . gmdate('D, d M Y H:i:s', time() + 300) . ' GMT'
            . '; Max-Age=300; Path=' . self::BASE
            . ($this->isSecure() ? '; Secure' : '')
            . '; HttpOnly; SameSite=Strict');

        $this->redirect($location);
    }

    /**
     * Ключ подписи flash-cookie: тот же admin.secret, что и у сессии,
     * чтобы подстановка флеш-сообщения была невозможна без ключа.
     */
    private function flashKey(): string
    {
        return 'flash|' . (string) $this->config->get('admin.secret', '') . '|' . (string) $this->config->get('admin.users', '');
    }

    /**
     * @return array{message: string, type: string}|null
     */
    private function takeFlash(): ?array
    {
        $raw = (string) ($_COOKIE['lastochka_admin_flash'] ?? '');

        if ($raw === '') {
            return null;
        }

        header('Set-Cookie: lastochka_admin_flash=deleted'
            . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=' . self::BASE
            . ($this->isSecure() ? '; Secure' : '')
            . '; HttpOnly; SameSite=Strict');

        [$encoded, $sig] = array_pad(explode('.', $raw, 2), 2, '');
        $expected = substr(hash_hmac('sha256', $encoded, $this->flashKey()), 0, 16);

        if (!hash_equals($expected, $sig)) {
            return null;
        }

        $json = base64_decode(strtr($encoded, '-_', '+/'), true);
        $data = $json !== false ? json_decode($json, true) : null;

        if (!is_array($data)) {
            return null;
        }

        return ['message' => (string) ($data['m'] ?? ''), 'type' => (string) ($data['t'] ?? 'info')];
    }

    private function redirect(string $location): void
    {
        header('Location: ' . $location, true, 302);
    }

    private function ip(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    private function securityHeaders(): void
    {
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        header('Cache-Control: no-store');
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderView(string $view, array $data): void
    {
        $file = __DIR__ . '/views/' . $view . '.php';

        if (!is_file($file)) {
            $this->render(500, 'Шаблон не найден', ['base' => self::BASE]);

            return;
        }

        $data += [
            'title' => '',
            'subtitle' => '',
            'navKey' => '',
            'flash' => null,
            'user' => null,
            'csrf' => '',
            'base' => self::BASE,
            'brand' => 'Ласточка · Битрикс24',
        ];

        $this->echoHead($data);
        $this->partial($view, $data);
        $this->echoFoot();
    }

    /**
     * Подключение шаблона с локальной областью видимости: файлы используют
     * только явно переданные переменные.
     *
     * @param array<string, mixed> $data
     */
    private function partial(string $view, array $data): void
    {
        extract($data, EXTR_SKIP);
        require __DIR__ . '/views/' . $view . '.php';
    }

    private function render(int $status, string $message, array $data): void
    {
        http_response_code($status);
        $this->echoHead($data + ['title' => (string) $status, 'navKey' => 'login']);
        echo '<div class="login-wrap"><div class="login-card"><div class="flash error">'
            . View::e($message) . '</div><a class="btn" href="' . View::e(self::BASE) . '">На главную</a></div></div>';
        $this->echoFoot();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function echoHead(array $data): void
    {
        $title = (string) ($data['title'] ?? '') . ' · Панель интеграции';
        $base = self::BASE;
        // Страница входа без шапки и навигации — отдельный класс body.
        $bodyClass = (string) ($data['navKey'] ?? '') === 'login' ? 'login' : '';
        echo '<!doctype html><html lang="ru"><head><meta charset="utf-8">';
        echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
        echo '<title>' . View::e($title) . '</title>';
        echo '<link rel="stylesheet" href="' . View::e($base) . '/assets/admin.css">';
        echo '</head><body class="' . View::e($bodyClass) . '">';
    }

    private function echoFoot(): void
    {
        echo '</body></html>';
    }
}
