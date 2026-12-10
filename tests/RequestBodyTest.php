<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Support\RequestBody;
use Firmova\LastochkaB24\Support\RequestBodyTooLargeException;

/**
 * @return resource
 */
function requestBodyStream(string $body)
{
    $stream = fopen('php://memory', 'r+');

    if ($stream === false) {
        throw new RuntimeException('Не удалось создать тестовый поток');
    }

    fwrite($stream, $body);
    rewind($stream);

    return $stream;
}

test('RequestBody: тело ровно на границе лимита принимается', static function (): void {
    $body = '12345678';
    $stream = requestBodyStream($body);
    $_SERVER['CONTENT_LENGTH'] = (string) strlen($body);

    try {
        TestCase::assertSame($body, RequestBody::read(8, $stream));
    } finally {
        fclose($stream);
        unset($_SERVER['CONTENT_LENGTH']);
    }
});

test('RequestBody: тело на один байт больше лимита отклоняется', static function (): void {
    $body = 'SECRET-99';
    $stream = requestBodyStream($body);
    $_SERVER['CONTENT_LENGTH'] = (string) strlen($body);

    try {
        try {
            RequestBody::read(8, $stream);
            TestCase::assertTrue(false, 'Ожидалось исключение');
        } catch (RequestBodyTooLargeException $e) {
            TestCase::assertStringContains('8', $e->getMessage());
            TestCase::assertFalse(str_contains($e->getMessage(), 'SECRET'), 'Содержимое тела не должно попадать в ошибку');
        }
    } finally {
        fclose($stream);
        unset($_SERVER['CONTENT_LENGTH']);
    }
});

test('RequestBody: не читает больше лимита + 1 байт', static function (): void {
    $body = str_repeat('A', 1000);
    $stream = requestBodyStream($body);
    $_SERVER['CONTENT_LENGTH'] = (string) strlen($body);

    try {
        try {
            RequestBody::read(8, $stream);
            TestCase::assertTrue(false, 'Ожидалось исключение');
        } catch (RequestBodyTooLargeException) {
            TestCase::assertSame(9, ftell($stream), 'Из потока должно быть прочитано не более лимита + 1');
        }
    } finally {
        fclose($stream);
        unset($_SERVER['CONTENT_LENGTH']);
    }
});

test('RequestBody: отсутствующий CONTENT_LENGTH не мешает чтению', static function (): void {
    unset($_SERVER['CONTENT_LENGTH']);
    $body = '{"ok":true}';
    $stream = requestBodyStream($body);

    try {
        TestCase::assertSame($body, RequestBody::read(100, $stream));
    } finally {
        fclose($stream);
    }
});

test('RequestBody: некорректный CONTENT_LENGTH игнорируется', static function (): void {
    $body = '{"ok":true}';
    $stream = requestBodyStream($body);

    try {
        foreach (['abc', '-1', '1e3', ' 12x '] as $invalid) {
            $_SERVER['CONTENT_LENGTH'] = $invalid;
            rewind($stream);
            TestCase::assertSame($body, RequestBody::read(100, $stream), "CONTENT_LENGTH={$invalid}");
        }
    } finally {
        fclose($stream);
        unset($_SERVER['CONTENT_LENGTH']);
    }
});

test('RequestBody: поток больше заявленного CONTENT_LENGTH отклоняется по факту', static function (): void {
    $body = '123456789';
    $stream = requestBodyStream($body);
    $_SERVER['CONTENT_LENGTH'] = '3';

    try {
        TestCase::assertThrows(
            RequestBodyTooLargeException::class,
            static fn () => RequestBody::read(8, $stream)
        );
    } finally {
        fclose($stream);
        unset($_SERVER['CONTENT_LENGTH']);
    }
});

test('RequestBody: поток больше заголовка, но в пределах лимита принимается', static function (): void {
    $body = '12345678';
    $stream = requestBodyStream($body);
    $_SERVER['CONTENT_LENGTH'] = '1';

    try {
        TestCase::assertSame($body, RequestBody::read(8, $stream), 'Источник истины — фактический поток');
    } finally {
        fclose($stream);
        unset($_SERVER['CONTENT_LENGTH']);
    }
});

test('RequestBody: пустое тело возвращает пустую строку', static function (): void {
    $stream = requestBodyStream('');
    $_SERVER['CONTENT_LENGTH'] = '0';

    try {
        TestCase::assertSame('', RequestBody::read(8, $stream));
    } finally {
        fclose($stream);
        unset($_SERVER['CONTENT_LENGTH']);
    }
});

test('RequestBody: обычный корректный webhook читается без изменений', static function (): void {
    $body = json_encode([
        'event' => 'ONCRMCOMPANYUPDATE',
        'ts' => 1700000000,
        'data' => ['FIELDS' => ['ID' => '101', 'TITLE' => 'ООО «Ромашка»']],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    $stream = requestBodyStream($body);
    $_SERVER['CONTENT_LENGTH'] = (string) strlen($body);

    try {
        $raw = RequestBody::read(1048576, $stream);
        TestCase::assertSame($body, $raw);
        $decoded = json_decode($raw, true);
        TestCase::assertSame('ONCRMCOMPANYUPDATE', $decoded['event'] ?? null);
        TestCase::assertSame('101', $decoded['data']['FIELDS']['ID'] ?? null);
    } finally {
        fclose($stream);
        unset($_SERVER['CONTENT_LENGTH']);
    }
});
