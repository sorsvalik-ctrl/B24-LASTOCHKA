<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Bitrix24\RestClient;
use Firmova\LastochkaB24\Bitrix24\RestException;
use Firmova\LastochkaB24\Support\Clock;
use Firmova\LastochkaB24\Support\HttpClient;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Support\RateLimiter;
use Firmova\LastochkaB24\Support\RateLimitTimeoutException;

/**
 * @return array{0: RateLimiter, 1: object, 2: object}
 */
function rateLimiterWithFakeTime(): array
{
    $db = freshTestDb();
    $clock = new class {
        public float $now = 1000.0;
    };
    $counter = new class {
        public float $slept = 0.0;
    };
    $sleeper = static function (float $seconds) use ($counter, $clock): void {
        $counter->slept += $seconds;
        $clock->now += $seconds;
    };
    $limiter = new RateLimiter($db, $sleeper, static fn (): float => $clock->now);

    return [$limiter, $clock, $counter];
}

test('RateLimiter deadline: ожидание укладывается в оставшийся бюджет', static function (): void {
    [$limiter, $clock, $counter] = rateLimiterWithFakeTime();

    $limiter->acquire('b24', 1000, 1002.0);
    $limiter->acquire('b24', 1000, 1002.0);

    TestCase::assertTrue($counter->slept >= 1.0, 'Ожидание должно произойти');
    TestCase::assertTrue($clock->now < 1002.0, 'Deadline не должен быть превышен');
});

test('RateLimiter deadline: ожидание больше остатка бюджета отклоняется', static function (): void {
    [$limiter, $clock, $counter] = rateLimiterWithFakeTime();

    $limiter->acquire('b24', 1000, 1002.0);

    TestCase::assertThrows(
        RateLimitTimeoutException::class,
        static fn () => $limiter->acquire('b24', 1000, 1000.5)
    );
    TestCase::assertSame(0.0, $counter->slept, 'Спать за пределами бюджета нельзя');
    TestCase::assertSame(1000.0, $clock->now);
});

test('RateLimiter deadline: deadline истекает во время ожидания', static function (): void {
    [$limiter, $clock, $counter] = rateLimiterWithFakeTime();

    $limiter->acquire('b24', 1000, 1002.0);

    TestCase::assertThrows(
        RateLimitTimeoutException::class,
        static fn () => $limiter->acquire('b24', 1000, 1001.0)
    );
    TestCase::assertSame(1.0, $counter->slept, 'Ожидание должно было начаться');
    TestCase::assertTrue($clock->now >= 1001.0, 'Deadline истёк во время сна');
});

test('RateLimiter deadline: после истечения бюджетa HTTP-запрос не отправляется', static function (): void {
    $server = startTestHttpServer();
    $db = freshTestDb();
    $clock = new class {
        public float $now = 1000.0;
    };
    $slept = 0.0;
    $sleeper = static function (float $seconds) use (&$slept, $clock): void {
        $slept += $seconds;
        $clock->now += $seconds;
    };
    $clockFn = static fn (): float => $clock->now;
    $logger = new Logger('test', null, 'error');

    // Слот rate limiter на 5 секунд вперёд, бюджет вызова — 1 секунда.
    $db->insert('rate_limits', [
        'name' => 'b24',
        'next_at_ms' => 1000 * 1000 + 5000,
        'updated_at' => Clock::now(),
    ]);

    $limiter = new RateLimiter($db, $sleeper, $clockFn);
    $http = new HttpClient($logger, 5, 0, 10, 10, 60, $sleeper, $clockFn);
    $rest = new RestClient(
        $server['base_url'],
        $http,
        $logger,
        1.0,
        $limiter,
        5,
        1,
        3,
        $sleeper,
        $clockFn
    );
    $url = $server['base_url'] . '/crm.deal.list.json';
    @unlink(httpCounterPath($url));

    try {
        try {
            $rest->result('crm.deal.list', ['select' => ['ID']]);
            TestCase::assertTrue(false, 'Ожидалось исчерпание бюджета');
        } catch (RestException $e) {
            TestCase::assertSame('RETRY_BUDGET_EXHAUSTED', $e->errorCode);
        }

        TestCase::assertSame(0, httpCount($url), 'HTTP-запрос не должен отправляться');
        TestCase::assertSame(0.0, $slept, 'Ожидание не должно начинаться');
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('RateLimiter deadline: Retry-After и limiter не превышают общий бюджет', static function (): void {
    $server = startTestHttpServer();
    $db = freshTestDb();
    $clock = new class {
        public float $now = 1000.0;
    };
    $slept = 0.0;
    $sleeper = static function (float $seconds) use (&$slept, $clock): void {
        $slept += $seconds;
        $clock->now += $seconds;
    };
    $clockFn = static fn (): float => $clock->now;
    $logger = new Logger('test', null, 'error');

    // Первый слот limiter ждёт 0.5 секунды.
    $db->insert('rate_limits', [
        'name' => 'b24',
        'next_at_ms' => 1000 * 1000 + 500,
        'updated_at' => Clock::now(),
    ]);

    $limiter = new RateLimiter($db, $sleeper, $clockFn);
    $http = new HttpClient($logger, 5, 0, 10, 10, 60, $sleeper, $clockFn);
    $rest = new RestClient(
        $server['base_url'],
        $http,
        $logger,
        0.5,
        $limiter,
        5,
        3,
        3,
        $sleeper,
        $clockFn
    );
    $url = $server['base_url'] . '/crm.deal.list.json';
    @unlink(httpCounterPath($url));

    try {
        $result = $rest->result('crm.deal.list', ['select' => ['ID']]);
        TestCase::assertSame([['ID' => '1']], $result);
        TestCase::assertSame(2, httpCount($url));
        TestCase::assertTrue($slept >= 1.5, 'Должны быть limiter 0.5 с и Retry-After 1 с');
        TestCase::assertTrue($slept <= 3.0, 'Суммарное ожидание не должно превышать бюджет');
        TestCase::assertTrue($clock->now - 1000.0 <= 3.0 + 5.0, 'timeout + бюджет');
    } finally {
        stopTestHttpServer($server['proc']);
    }
});

test('RateLimiter deadline: throttle без limiter тоже не выходит за бюджет', static function (): void {
    $server = startTestHttpServer();
    $clock = new class {
        public float $now = 0.0;
    };
    $slept = 0.0;
    $sleeper = static function (float $seconds) use (&$slept, $clock): void {
        $slept += $seconds;
        $clock->now += $seconds;
    };
    $clockFn = static fn (): float => $clock->now;
    $logger = new Logger('test', null, 'error');
    $http = new HttpClient($logger, 5, 0, 10, 10, 60, $sleeper, $clockFn);
    $rest = new RestClient(
        $server['base_url'],
        $http,
        $logger,
        5.0,
        null,
        5,
        1,
        3,
        $sleeper,
        $clockFn
    );
    $url = $server['base_url'] . '/crm.deal.list.json';
    @unlink(httpCounterPath($url));

    try {
        try {
            $rest->result('crm.deal.list', ['select' => ['ID']]);
            TestCase::assertTrue(false, 'Ожидалось исчерпание бюджета');
        } catch (RestException $e) {
            TestCase::assertSame('RETRY_BUDGET_EXHAUSTED', $e->errorCode);
        }

        TestCase::assertSame(0, httpCount($url));
        TestCase::assertSame(0.0, $slept);
    } finally {
        stopTestHttpServer($server['proc']);
    }
});
