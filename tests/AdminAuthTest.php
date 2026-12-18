<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Admin\AdminUser;

/**
 * Простая проверка маршрута панели: авторизация, CSRF, права на действия.
 * HTTP-слой не поднимаем — логику проверяем напрямую.
 */
TestCase::add('admin: неверный пароль не пускает', function (): void {
    $cred = new Firmova\LastochkaB24\Admin\AdminCredentials('admin:' . password_hash('secret-pass', PASSWORD_BCRYPT) . ':admin');

    TestCase::assertSame(null, $cred->verify('admin', 'wrong'));
    TestCase::assertSame('admin', $cred->verify('admin', 'secret-pass')?->role);
});

TestCase::add('admin: неизвестный логин не раскрывает существование пользователя', function (): void {
    $cred = new Firmova\LastochkaB24\Admin\AdminCredentials('admin:' . password_hash('secret-pass', PASSWORD_BCRYPT) . ':admin');

    TestCase::assertSame(null, $cred->verify('nobody', 'secret-pass'));
});

TestCase::add('admin: пароль в открытом виде хешируется при разборе', function (): void {
    $cred = new Firmova\LastochkaB24\Admin\AdminCredentials('lastochka:plain-secret:integration');

    TestCase::assertSame('integration', $cred->verify('lastochka', 'plain-secret')?->role);
});

TestCase::add('admin: подпись сессии не подделывается без ключа', function (): void {
    $logger = new Firmova\LastochkaB24\Support\Logger('test', null, 'error');
    $config = new Firmova\LastochkaB24\Support\Config([
        'admin' => [
            'users' => 'admin:' . password_hash('p', PASSWORD_BCRYPT) . ':admin',
            'secret' => 'k1',
            'session_seconds' => 3600,
        ],
    ]);

    $auth = Firmova\LastochkaB24\Admin\AdminAuth::fromConfig($config, $logger);
    $cookie = $auth->issue(new AdminUser('admin', AdminUser::ROLE_ADMIN));

    TestCase::assertSame('admin', $auth->verify($cookie)?->login);

    // Подмена в полезной нагрузке ломает подпись.
    $tampered = preg_replace('/^v1\.[^.]+\./', 'v1.' . rtrim(strtr(base64_encode('{"l":"admin","r":"admin","exp":9999999999}'), '+/', '-_'), '=') . '.', $cookie);
    TestCase::assertSame(null, $auth->verify((string) $tampered));

    // Другой ключ не валидирует чужую cookie.
    $config2 = new Firmova\LastochkaB24\Support\Config([
        'admin' => [
            'users' => 'admin:' . password_hash('p', PASSWORD_BCRYPT) . ':admin',
            'secret' => 'k2',
            'session_seconds' => 3600,
        ],
    ]);
    $other = Firmova\LastochkaB24\Admin\AdminAuth::fromConfig($config2, $logger);
    TestCase::assertSame(null, $other->verify($cookie));
});

TestCase::add('admin: CSRF привязан к сессии и пользователю', function (): void {
    $logger = new Firmova\LastochkaB24\Support\Logger('test', null, 'error');
    $config = new Firmova\LastochkaB24\Support\Config([
        'admin' => [
            'users' => 'admin:' . password_hash('p', PASSWORD_BCRYPT) . ':admin',
            'secret' => 'secret',
        ],
    ]);
    $auth = Firmova\LastochkaB24\Admin\AdminAuth::fromConfig($config, $logger);
    $user = new AdminUser('admin', AdminUser::ROLE_ADMIN);

    $token = $auth->csrfToken($user, 'cookie-a');

    TestCase::assertTrue($auth->checkCsrf($user, 'cookie-a', $token));
    TestCase::assertSame(false, $auth->checkCsrf($user, 'cookie-b', $token));
    TestCase::assertSame(false, $auth->checkCsrf($user, 'cookie-a', ''));
});

TestCase::add('admin: роль integration не может force и киллить running', function (): void {
    $integration = new AdminUser('spec', AdminUser::ROLE_INTEGRATION);

    TestCase::assertTrue($integration->canAct());
    TestCase::assertSame(false, $integration->canForce());
});
