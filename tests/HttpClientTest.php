<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Lastochka\ApiException;
use Firmova\LastochkaB24\Lastochka\HttpApiClient;
use Firmova\LastochkaB24\Support\HttpClient;
use Firmova\LastochkaB24\Support\HttpException;
use Firmova\LastochkaB24\Support\Logger;

function httpCounterPath(string $url): string
{
    $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
    $query = parse_url($url, PHP_URL_QUERY);
    $uri = $path . ($query !== null ? '?' . $query : '');

    return sys_get_temp_dir() . '/lastochka-http-' . md5($uri);
}

function httpCount(string $url): int
{
    $file = httpCounterPath($url);

    return is_file($file) ? (int) file_get_contents($file) : 0;
}

test('HTTP: GET повторяется после 5xx и в итоге успешен', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient($logger, 5, 3);
    $url = $server['base_url'] . '/flaky-get?case=' . bin2hex(random_bytes(4));

    try {
        $response = $client->request('GET', $url, ['retries' => 3, 'max_retry_seconds' => 10]);
        TestCase::assertSame(200, $response->status);
        TestCase::assertSame(3, httpCount($url));
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: POST без Idempotency-Key не повторяется после 5xx', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient($logger, 5, 3);
    $url = $server['base_url'] . '/always-500?case=' . bin2hex(random_bytes(4));

    try {
        $client->request('POST', $url, [
            'json' => ['name' => 'test'],
            'retries' => 3,
            'retry_mode' => 'auto',
        ]);
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (HttpException $e) {
        TestCase::assertSame(500, $e->status);
        TestCase::assertTrue($e->isAmbiguous(), '5xx на POST считается неоднозначным');
        TestCase::assertSame(1, httpCount($url), 'POST не должен повторяться автоматически');
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: 429 с Retry-After повторяется для POST с подтверждённым Idempotency-Key', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient($logger, 5, 2);
    $url = $server['base_url'] . '/rate-limit?case=' . bin2hex(random_bytes(4));

    try {
        $response = $client->request('POST', $url, [
            'json' => ['name' => 'test'],
            'retries' => 1,
            'idempotency_supported' => true,
            'idempotency_key' => 'confirmed-key-1',
            'max_retry_seconds' => 10,
        ]);
        TestCase::assertSame(200, $response->status);
        TestCase::assertSame(2, httpCount($url));
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: POST 429 без Idempotency-Key не повторяется', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient($logger, 5, 2);
    $url = $server['base_url'] . '/rate-limit?case=' . bin2hex(random_bytes(4));

    try {
        $client->request('POST', $url, [
            'json' => ['name' => 'test'],
            'retries' => 2,
            'max_retry_seconds' => 10,
        ]);
        TestCase::assertTrue(false, 'Ожидалось исключение 429');
    } catch (HttpException $e) {
        TestCase::assertSame(429, $e->status);
        TestCase::assertSame(1, httpCount($url), 'Без ключа мутацию повторять нельзя');
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: PATCH 429 без Idempotency-Key не повторяется', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient($logger, 5, 2);
    $url = $server['base_url'] . '/rate-limit?case=' . bin2hex(random_bytes(4));

    try {
        $client->request('PATCH', $url, [
            'json' => ['name' => 'test'],
            'retries' => 2,
            'max_retry_seconds' => 10,
        ]);
        TestCase::assertTrue(false, 'Ожидалось исключение 429');
    } catch (HttpException $e) {
        TestCase::assertSame(429, $e->status);
        TestCase::assertSame(1, httpCount($url), 'Без ключа PATCH повторять нельзя');
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: POST 425 без Idempotency-Key не повторяется', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient($logger, 5, 2);
    $url = $server['base_url'] . '/rate-limit-425?case=' . bin2hex(random_bytes(4));

    try {
        $client->request('POST', $url, [
            'json' => ['name' => 'test'],
            'retries' => 2,
            'max_retry_seconds' => 10,
        ]);
        TestCase::assertTrue(false, 'Ожидалось исключение 425');
    } catch (HttpException $e) {
        TestCase::assertSame(425, $e->status);
        TestCase::assertSame(1, httpCount($url), 'Без ключа мутацию повторять нельзя');
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: POST 425 с подтверждённым Idempotency-Key повторяется', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient($logger, 5, 2);
    $url = $server['base_url'] . '/rate-limit-425?case=' . bin2hex(random_bytes(4));

    try {
        $response = $client->request('POST', $url, [
            'json' => ['name' => 'test'],
            'retries' => 1,
            'idempotency_supported' => true,
            'idempotency_key' => 'confirmed-key-425',
            'max_retry_seconds' => 10,
        ]);
        TestCase::assertSame(200, $response->status);
        TestCase::assertSame(2, httpCount($url));
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: явная гарантия API разрешает повтор POST после 429', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient($logger, 5, 2);
    $url = $server['base_url'] . '/rate-limit?case=' . bin2hex(random_bytes(4));

    try {
        $response = $client->request('POST', $url, [
            'json' => ['name' => 'test'],
            'retries' => 1,
            'retry_rate_limited_mutations' => true,
            'max_retry_seconds' => 10,
        ]);
        TestCase::assertSame(200, $response->status);
        TestCase::assertSame(2, httpCount($url));
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: Retry-After в формате HTTP-date учитывается', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient($logger, 5, 2);
    $url = $server['base_url'] . '/rate-limit-date?case=' . bin2hex(random_bytes(4));

    try {
        $response = $client->request('GET', $url, ['retries' => 1, 'max_retry_seconds' => 10]);
        TestCase::assertSame(200, $response->status);
        TestCase::assertSame(2, httpCount($url));
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: таймаут POST помечается как неоднозначный', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient($logger, 1, 0);
    $url = $server['base_url'] . '/slow?case=' . bin2hex(random_bytes(4));

    try {
        $client->request('POST', $url, ['json' => ['x' => 1], 'retries' => 0, 'timeout' => 1]);
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (HttpException $e) {
        TestCase::assertSame(0, $e->status);
        TestCase::assertTrue($e->isAmbiguous());
        TestCase::assertSame(1, httpCount($url));
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: таймаут GET не считается неоднозначным', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $client = new HttpClient($logger, 1, 0);
    $url = $server['base_url'] . '/slow?case=' . bin2hex(random_bytes(4));

    try {
        $client->request('GET', $url, ['retries' => 0, 'timeout' => 1]);
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (HttpException $e) {
        TestCase::assertFalse($e->isAmbiguous());
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: QUERY_LIMIT_EXCEEDED повторяется с паузой', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $rest = new \Firmova\LastochkaB24\Bitrix24\RestClient(
        $server['base_url'],
        new HttpClient($logger, 5, 0),
        $logger,
        0.0
    );

    $url = $server['base_url'] . '/crm.deal.list.json';
    @unlink(httpCounterPath($url));

    try {
        $result = $rest->result('crm.deal.list', ['select' => ['ID']]);
        TestCase::assertSame([['ID' => '1']], $result);
        TestCase::assertSame(2, httpCount($url));
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: частичные ошибки batch не маскируются под успех', static function (): void {
    $server = startTestHttpServer();
    $logger = new Logger('test', null, 'error');
    $rest = new \Firmova\LastochkaB24\Bitrix24\RestClient(
        $server['base_url'],
        new HttpClient($logger, 5, 0),
        $logger,
        0.0
    );

    try {
        $result = $rest->batch([
            'ok' => ['method' => 'crm.deal.get', 'params' => ['ID' => 1]],
            'bad' => ['method' => 'crm.deal.get', 'params' => ['ID' => 2]],
        ]);

        TestCase::assertSame(['result' => 1], $result['ok']);
        TestCase::assertSame('ERROR_BAD', $result['bad']['error']['error']);
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('HTTP: чувствительное тело ошибки не попадает в лог', static function (): void {
    $server = startTestHttpServer();
    $logFile = tempnam(sys_get_temp_dir(), 'lastochka-http-log-');
    TestCase::assertNotNull($logFile);
    $logger = new Logger('test', $logFile, 'debug');

    $client = new HttpApiClient(
        $server['base_url'],
        [
            'paths' => ['counterparty' => '/sensitive-error'],
            'timeout' => 5,
            'retries' => 0,
        ],
        new HttpClient($logger, 5, 0),
        $logger
    );

    try {
        $client->get('counterparty', '');
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (ApiException $e) {
        TestCase::assertSame(500, $e->status);
    } finally {
        stopTestHttpServer($server['proc']);
    }

    $content = (string) file_get_contents($logFile);
    @unlink($logFile);

    TestCase::assertFalse(str_contains($content, 'ivanov@example.by'));
    TestCase::assertFalse(str_contains($content, '+375291234567'));
    TestCase::assertFalse(str_contains($content, 'super-secret-token'));
    TestCase::assertStringContains('[email]', $content);
});
