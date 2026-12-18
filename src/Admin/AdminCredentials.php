<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Admin;

/**
 * Разбор списка операторов из ADMIN_USERS.
 *
 * Формат: `login:hash:role` через запятую, где hash — вывод
 * password_hash() и одновременно валидная htpasswd-запись, чтобы тот же
 * файл можно было отдать nginx basic auth. Если хеш выглядит как обычный
 * пароль (не начинается с `$`), он хешируется при первом разборе — это
 * удобно для быстрого старта, но в проде лучше хранить хеш.
 *
 * Пример:
 *   ADMIN_USERS=ilya:$2y$10$...:admin,lastochka:$2y$10$...:integration
 */
final class AdminCredentials
{
    /** @var array<string, array{hash: string, role: string}> */
    private array $users = [];

    public function __construct(string $raw)
    {
        foreach (explode(',', $raw) as $entry) {
            $entry = trim($entry);

            if ($entry === '') {
                continue;
            }

            $parts = explode(':', $entry, 3);
            $login = trim($parts[0] ?? '');

            if ($login === '') {
                continue;
            }

            $secret = $parts[1] ?? '';
            $role = trim($parts[2] ?? AdminUser::ROLE_INTEGRATION);

            if ($role !== AdminUser::ROLE_ADMIN && $role !== AdminUser::ROLE_INTEGRATION) {
                $role = AdminUser::ROLE_INTEGRATION;
            }

            $this->users[$login] = [
                'hash' => $this->normalizeHash($secret),
                'role' => $role,
            ];
        }
    }

    public function has(string $login): bool
    {
        return isset($this->users[$login]);
    }

    /**
     * Проверяет пароль. Возвращает null при неверной паре — в том числе
     * для несуществующего логина, чтобы не давать подсказку «такой логин
     * есть / нет».
     */
    public function verify(string $login, string $password): ?AdminUser
    {
        $user = $this->users[$login] ?? null;

        if ($user === null) {
            // Выравниваем время ответа на несуществующий логин. Эталонный
            // хеш строится один раз и гарантированно валиден для bcrypt.
            password_verify($password, $this->dummyHash());

            return null;
        }

        if (!password_verify($password, $user['hash'])) {
            return null;
        }

        return new AdminUser($login, $user['role']);
    }

    /**
     * @return list<string>
     */
    public function logins(): array
    {
        return array_keys($this->users);
    }

    private function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= password_hash('timing-equalization-only', PASSWORD_BCRYPT);
    }

    private function normalizeHash(string $secret): string
    {
        if ($secret === '') {
            return '';
        }

        // Уже bcrypt/argon/htpasswd → используем как есть.
        if (str_starts_with($secret, '$')) {
            return $secret;
        }

        return password_hash($secret, PASSWORD_BCRYPT);
    }
}
