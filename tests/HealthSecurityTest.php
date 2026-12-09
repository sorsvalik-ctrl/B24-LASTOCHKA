<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Bitrix24\EventNormalizer as B24EventNormalizer;
use Firmova\LastochkaB24\Bitrix24\WebhookVerificationException;
use Firmova\LastochkaB24\Bitrix24\WebhookVerifier as B24WebhookVerifier;
use Firmova\LastochkaB24\Http\B24WebhookController;
use Firmova\LastochkaB24\Http\HealthController;
use Firmova\LastochkaB24\Http\LastochkaWebhookController;
use Firmova\LastochkaB24\Lastochka\EventNormalizer as LastochkaEventNormalizer;
use Firmova\LastochkaB24\Lastochka\Signature;
use Firmova\LastochkaB24\Lastochka\WebhookVerificationException as LastochkaWebhookException;
use Firmova\LastochkaB24\Lastochka\WebhookVerifier as LastochkaWebhookVerifier;
use Firmova\LastochkaB24\Storage\Repository\CursorRepository;
use Firmova\LastochkaB24\Storage\Repository\EventRepository;
use Firmova\LastochkaB24\Storage\Repository\JobRepository;
use Firmova\LastochkaB24\Storage\Repository\MapRepository;
use Firmova\LastochkaB24\Storage\Repository\SyncLogRepository;
use Firmova\LastochkaB24\Support\Config;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Support\PiiMasker;

/**
 * @return array{0: HealthController, 1: \Firmova\LastochkaB24\Storage\Database}
 */
function makeHealthController(string $token): array
{
    $db = freshTestDb();
    $config = new Config([
        'app' => [
            'name' => 'test',
            'env' => 'test',
            'health_token' => $token,
            'health_allow_query_token' => false,
        ],
    ]);

    return [
        new HealthController(
            $db,
            new EventRepository($db),
            new JobRepository($db),
            new MapRepository($db),
            new CursorRepository($db),
            new SyncLogRepository($db),
            $config,
            new Logger('test', null, 'error')
        ),
        $db,
    ];
}

test('Health: без токена диагностика запрещена', static function (): void {
    [$controller] = makeHealthController('');
    unset($_SERVER['HTTP_X_HEALTH_TOKEN']);

    TestCase::assertFalse($controller->authorized());
});

test('Health: неверный токен запрещён', static function (): void {
    [$controller] = makeHealthController('correct-token');
    $_SERVER['HTTP_X_HEALTH_TOKEN'] = 'wrong-token';

    try {
        TestCase::assertFalse($controller->authorized());
    } finally {
        unset($_SERVER['HTTP_X_HEALTH_TOKEN']);
    }
});

test('Health: правильный токен разрешает диагностику', static function (): void {
    [$controller] = makeHealthController('correct-token');
    $_SERVER['HTTP_X_HEALTH_TOKEN'] = 'correct-token';

    try {
        TestCase::assertTrue($controller->authorized());
        $data = $controller->detailedData();
        TestCase::assertSame('ok', $data['status']);
        TestCase::assertArrayHasKey('queue', $data);
        TestCase::assertArrayHasKey('events', $data);
    } finally {
        unset($_SERVER['HTTP_X_HEALTH_TOKEN']);
    }
});

test('Health: публичный liveness не раскрывает очередь, ID и курсоры', static function (): void {
    [$controller, $db] = makeHealthController('secret');
    $db->insert('cursors', ['name' => 'b24:shipment', 'value' => 'secret-cursor', 'updated_at' => gmdate('c')]);

    $data = $controller->livenessData();

    TestCase::assertSame('ok', $data['status']);
    TestCase::assertFalse(array_key_exists('queue', $data));
    TestCase::assertFalse(array_key_exists('events', $data));
    TestCase::assertFalse(array_key_exists('cursors', $data));
    TestCase::assertFalse(str_contains(json_encode($data) ?: '', 'secret-cursor'));
});

test('Health: токен в query string не принимается по умолчанию', static function (): void {
    [$controller] = makeHealthController('correct-token');
    $_GET['token'] = 'correct-token';
    unset($_SERVER['HTTP_X_HEALTH_TOKEN']);

    try {
        TestCase::assertFalse($controller->authorized());
    } finally {
        unset($_GET['token']);
    }
});

test('PII: вложенный JSON маскируется структурно', static function (): void {
    $masked = PiiMasker::mask([
        'event' => 'contact.updated',
        'data' => [
            'first_name' => 'Иван',
            'last_name' => 'Иванов',
            'phone' => '+375291234567',
            'email' => 'ivanov@example.by',
            'address' => 'г. Минск, ул. Тестовая, 1',
            'inn' => '7701234567',
            'kpp' => '770101001',
            'contract' => 'Д-2026/1',
            'client_name' => 'ООО «Ромашка»',
            'nested' => [
                'phone_number' => '+375291234567',
            ],
        ],
    ]);

    $json = json_encode($masked, JSON_UNESCAPED_UNICODE) ?: '';

    TestCase::assertFalse(str_contains($json, 'Иван'));
    TestCase::assertFalse(str_contains($json, '+375291234567'));
    TestCase::assertFalse(str_contains($json, 'ivanov@example.by'));
    TestCase::assertFalse(str_contains($json, '7701234567'));
    TestCase::assertFalse(str_contains($json, 'Д-2026/1'));
    TestCase::assertStringContains('[redacted]', $json);
});

test('PII: секрет в JSON-сообщении исключения маскируется логгером', static function (): void {
    $file = tempnam(sys_get_temp_dir(), 'lastochka-secret-');
    TestCase::assertNotNull($file);
    $logger = new Logger('test', $file, 'debug');

    $logger->error('Ошибка', [
        'error' => 'response={"token":"super-secret-token","email":"ivanov@example.by"}',
    ]);

    $content = (string) file_get_contents($file);
    @unlink($file);

    TestCase::assertFalse(str_contains($content, 'super-secret-token'));
    TestCase::assertFalse(str_contains($content, 'ivanov@example.by'));
});

test('Вебхук B24: отсутствующий member_id при обязательной настройке отклоняется', static function (): void {
    $verifier = new B24WebhookVerifier('token', null, 'member-1');

    try {
        $verifier->verify(['auth' => ['application_token' => 'token']]);
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (WebhookVerificationException $e) {
        TestCase::assertStringContains('member_id', $e->getMessage());
    }
});

test('Вебхук B24: отсутствующий домен при обязательной настройке отклоняется', static function (): void {
    $verifier = new B24WebhookVerifier('token', 'portal.bitrix24.ru');

    try {
        $verifier->verify(['auth' => ['application_token' => 'token']]);
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (WebhookVerificationException $e) {
        TestCase::assertStringContains('домена', $e->getMessage());
    }
});

test('Вебхук B24: отсутствующий timestamp отклоняется при включённой защите', static function (): void {
    $verifier = new B24WebhookVerifier('token', null, null, null, 300, true);

    try {
        $verifier->verify(['auth' => ['application_token' => 'token']]);
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (WebhookVerificationException $e) {
        TestCase::assertStringContains('timestamp', $e->getMessage());
    }
});

test('Вебхук B24: просроченный и будущий timestamp отклоняются', static function (): void {
    $verifier = new B24WebhookVerifier('token', null, null, null, 300, true);

    foreach ([time() - 1000, time() + 1000] as $ts) {
        try {
            $verifier->verify(['auth' => ['application_token' => 'token'], 'ts' => $ts]);
            TestCase::assertTrue(false, 'Ожидалось исключение');
        } catch (WebhookVerificationException $e) {
            TestCase::assertStringContains('Timestamp', $e->getMessage());
        }
    }

    $verifier->verify(['auth' => ['application_token' => 'token'], 'ts' => time()]);
    TestCase::assertTrue(true);
});

test('Вебхук «Ласточки»: отсутствующий timestamp отклоняется', static function (): void {
    $verifier = new LastochkaWebhookVerifier('secret');
    $body = '{}';
    $signature = Signature::compute('secret', (string) time(), $body);

    try {
        $verifier->verify(['X-Lastochka-Signature' => $signature], $body);
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (LastochkaWebhookException $e) {
        TestCase::assertStringContains('timestamp', $e->getMessage());
    }
});

test('Вебхук «Ласточки»: отсутствующая подпись отклоняется', static function (): void {
    $verifier = new LastochkaWebhookVerifier('secret');

    try {
        $verifier->verify(['X-Lastochka-Timestamp' => (string) time()], '{}');
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (LastochkaWebhookException $e) {
        TestCase::assertStringContains('подпись', $e->getMessage());
    }
});

test('Вебхук B24: два изменения в одну секунду не схлопываются в дубль', static function (): void {
    [$engine, , , $db] = makeSyncEngine();
    $controller = new B24WebhookController(
        new B24WebhookVerifier('token'),
        new B24EventNormalizer(),
        new EventRepository($db),
        $engine,
        new Logger('test', null, 'error')
    );

    $event = [
        'event' => 'ONCRMCOMPANYUPDATE',
        'entity_type' => 'counterparty',
        'action' => 'update',
        'entity_id' => '101',
        'occurred_at' => gmdate('c'),
    ];

    $first = ['ts' => 1000, 'data' => ['FIELDS' => ['ID' => '101', 'TITLE' => 'A']]];
    $second = ['ts' => 1000, 'data' => ['FIELDS' => ['ID' => '101', 'TITLE' => 'B']]];

    $key1 = $controller->eventKeyFor($first, $event, json_encode($first) ?: '');
    $key2 = $controller->eventKeyFor($second, $event, json_encode($second) ?: '');
    $key1Repeat = $controller->eventKeyFor($first, $event, json_encode($first) ?: '');

    TestCase::assertTrue($key1 !== $key2, 'разные изменения должны иметь разные ключи');
    TestCase::assertSame($key1, $key1Repeat, 'повторная доставка должна иметь тот же ключ');
});

test('Вебхук B24: недопустимый Content-Type отклоняется', static function (): void {
    [$engine, , , $db] = makeSyncEngine();
    $controller = new B24WebhookController(
        new B24WebhookVerifier('token'),
        new B24EventNormalizer(),
        new EventRepository($db),
        $engine,
        new Logger('test', null, 'error')
    );

    $_SERVER['CONTENT_TYPE'] = 'text/plain';

    try {
        TestCase::assertFalse($controller->isContentTypeAllowed());
        $_SERVER['CONTENT_TYPE'] = 'application/json; charset=utf-8';
        TestCase::assertTrue($controller->isContentTypeAllowed());
    } finally {
        unset($_SERVER['CONTENT_TYPE']);
    }
});

test('Вебхук «Ласточки»: принимает только JSON', static function (): void {
    [$engine, , , $db] = makeSyncEngine();
    $controller = new LastochkaWebhookController(
        new LastochkaWebhookVerifier('secret'),
        new LastochkaEventNormalizer(),
        new EventRepository($db),
        $engine,
        new Logger('test', null, 'error')
    );

    $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';

    try {
        TestCase::assertFalse($controller->isContentTypeAllowed());
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        TestCase::assertTrue($controller->isContentTypeAllowed());
    } finally {
        unset($_SERVER['CONTENT_TYPE']);
    }
});
