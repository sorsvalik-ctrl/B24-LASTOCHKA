<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Support\RateLimiter;

test('RateLimiter: два экземпляра делят один общий лимит', static function (): void {
    $db = freshTestDb();

    $first = new RateLimiter($db);
    $second = new RateLimiter($db);

    $wait1 = $first->reserve('b24', 2000);
    $wait2 = $second->reserve('b24', 2000);

    TestCase::assertSame(0, $wait1);
    TestCase::assertTrue($wait2 > 0, 'Второй слот должен ждать');
    TestCase::assertTrue($wait2 <= 2000);
});

test('RateLimiter: нулевой интервал не создаёт запись', static function (): void {
    $db = freshTestDb();
    $limiter = new RateLimiter($db);

    TestCase::assertSame(0, $limiter->reserve('b24', 0));
    TestCase::assertCount(0, $db->fetchAll('SELECT * FROM rate_limits'));
});
