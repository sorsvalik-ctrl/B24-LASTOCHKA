<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Admin;

use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\Logger;

/**
 * Сессия панели: cookie с подписанным токеном, CSRF-токен и запоминание
 * «кто вошёл». Basic-пароль проверяется один раз, дальше работаем по
 * серверной сессии — пароль в каждом запросе не нужен.
 *
 * Правила изоляции:
 *  - cookie HttpOnly, SameSite=Strict, Secure при HTTPS;
 *  - токен подписан HMAC ключом из ADMIN_SECRET (или, если он пуст,
 *    производным от ADMIN_USERS) — подделка cookie без ключа невозможна;
 *  - /admin/ не разделяет cookie с публичными /webhook/ и /health.
 *
 * Пустой список пользователей означает полную блокировку панели:
 * это безопасный дефолт, а не «пустить всех».
 */
final class AdminAuth
{
    public const COOKIE = 'lastochka_admin';
    public const SESSION_SECONDS = 12 * 3600;

    private const FORMAT_VERSION = 'v1';

    public function __construct(
        private readonly AdminCredentials $credentials,
        private readonly string $secret,
        private readonly Logger $logger,
        private readonly int $sessionSeconds = self::SESSION_SECONDS
    ) {
    }

    public static function fromConfig(Config $config, Logger $logger): self
    {
        $raw = (string) $config->get('admin.users', '');
        $secret = (string) $config->get('admin.secret', '');

        if ($secret === '') {
            // Ключ должен переживать перезапуски, поэтому не random_bytes:
            // иначе все сессии слетали бы после каждого деплоя.
            $secret = hash('sha256', 'admin-session|' . $raw);
        }

        return new self(
            new AdminCredentials($raw),
            $secret,
            $logger,
            (int) $config->get('admin.session_seconds', self::SESSION_SECONDS)
        );
    }

    public function login(string $login, string $password): ?AdminUser
    {
        $user = $this->credentials->verify($login, $password);

        if ($user !== null) {
            $this->logger->info('admin: вход выполнен', ['login' => $login, 'role' => $user->role]);
        } else {
            $this->logger->warning('admin: неудачный вход', ['login' => mb_substr($login, 0, 64)]);
        }

        return $user;
    }

    /**
     * Строит значение cookie: base64(json{login,role,iat,exp}) + "." + HMAC.
     */
    public function issue(AdminUser $user): string
    {
        $payload = [
            'l' => $user->login,
            'r' => $user->role,
            'iat' => time(),
            'exp' => time() + $this->sessionSeconds,
        ];

        $encoded = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');

        return self::FORMAT_VERSION . '.' . $encoded . '.' . $this->sign($encoded);
    }

    public function verify(string $cookie): ?AdminUser
    {
        if ($cookie === '') {
            return null;
        }

        $parts = explode('.', $cookie);
        if (count($parts) !== 3 || $parts[0] !== self::FORMAT_VERSION) {
            return null;
        }

        [, $encoded, $signature] = $parts;

        if (!hash_equals($this->sign($encoded), $signature)) {
            return null;
        }

        $json = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }

        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            return null;
        }

        $login = (string) ($payload['l'] ?? '');
        $role = (string) ($payload['r'] ?? '');
        $exp = (int) ($payload['exp'] ?? 0);

        if ($exp < time() || !$this->credentials->has($login)) {
            return null;
        }

        if ($role !== AdminUser::ROLE_ADMIN && $role !== AdminUser::ROLE_INTEGRATION) {
            return null;
        }

        return new AdminUser($login, $role);
    }

    /**
     * CSRF-токен: привязан к логину и сессии, детерминирован для cookie.
     */
    public function csrfToken(AdminUser $user, string $cookie): string
    {
        return hash_hmac('sha256', 'csrf|' . $user->login . '|' . $cookie, $this->secret);
    }

    public function checkCsrf(AdminUser $user, string $cookie, string $provided): bool
    {
        if ($provided === '') {
            return false;
        }

        return hash_equals($this->csrfToken($user, $cookie), $provided);
    }

    public function sessionSeconds(): int
    {
        return $this->sessionSeconds;
    }

    private function sign(string $encoded): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $encoded, $this->secret, true)), '+/', '-_'), '=');
    }
}
