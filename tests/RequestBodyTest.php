<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Support\RequestBody;
use Firmova\LastochkaB24\Support\RequestBodyTooLargeException;

test('RequestBody отклоняет тело больше лимита', static function (): void {
    $_SERVER['CONTENT_LENGTH'] = '2000';

    try {
        RequestBody::read(1000);
        TestCase::assertTrue(false, 'Ожидалось исключение');
    } catch (RequestBodyTooLargeException $e) {
        TestCase::assertStringContains('1000', $e->getMessage());
    } finally {
        unset($_SERVER['CONTENT_LENGTH']);
    }
});
