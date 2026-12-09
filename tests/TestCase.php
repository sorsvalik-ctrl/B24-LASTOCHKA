<?php

declare(strict_types=1);

final class AssertionFailed extends RuntimeException
{
}

final class TestCase
{
    /** @var list<array{name: string, fn: callable}> */
    private static array $tests = [];

    public static function add(string $name, callable $fn): void
    {
        self::$tests[] = ['name' => $name, 'fn' => $fn];
    }

    public static function run(): int
    {
        $passed = 0;
        $failed = 0;

        foreach (self::$tests as $test) {
            try {
                ($test['fn'])();
                $passed++;
                fwrite(STDOUT, "  ✓ {$test['name']}\n");
            } catch (Throwable $e) {
                $failed++;
                fwrite(STDOUT, "  ✗ {$test['name']}\n");
                fwrite(STDOUT, "      {$e->getMessage()}\n");
                if ($e->getFile() !== '') {
                    fwrite(STDOUT, "      {$e->getFile()}:{$e->getLine()}\n");
                }
            }
        }

        fwrite(STDOUT, "\nВсего: " . count(self::$tests) . ", успешно: {$passed}, ошибок: {$failed}\n");

        return $failed === 0 ? 0 : 1;
    }

    public static function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailed(
                ($message !== '' ? $message . ': ' : '')
                . 'ожидалось ' . self::dump($expected) . ', получено ' . self::dump($actual)
            );
        }
    }

    public static function assertTrue(mixed $actual, string $message = ''): void
    {
        if ($actual !== true) {
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '') . 'ожидалось true');
        }
    }

    public static function assertFalse(mixed $actual, string $message = ''): void
    {
        if ($actual !== false) {
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '') . 'ожидалось false');
        }
    }

    public static function assertNull(mixed $actual, string $message = ''): void
    {
        if ($actual !== null) {
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '') . 'ожидалось null, получено ' . self::dump($actual));
        }
    }

    public static function assertNotNull(mixed $actual, string $message = ''): void
    {
        if ($actual === null) {
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '') . 'ожидалось не null');
        }
    }

    public static function assertCount(int $expected, array $actual, string $message = ''): void
    {
        if (count($actual) !== $expected) {
            throw new AssertionFailed(
                ($message !== '' ? $message . ': ' : '')
                . "ожидалось {$expected} элементов, получено " . count($actual)
            );
        }
    }

    public static function assertArrayHasKey(string|int $key, array $array, string $message = ''): void
    {
        if (!array_key_exists($key, $array)) {
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '') . "нет ключа '{$key}'");
        }
    }

    public static function assertStringContains(string $needle, string $haystack, string $message = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new AssertionFailed(
                ($message !== '' ? $message . ': ' : '')
                . "строка не содержит '{$needle}': {$haystack}"
            );
        }
    }

    /**
     * @param class-string<Throwable> $expected
     */
    public static function assertThrows(string $expected, callable $fn, string $message = ''): Throwable
    {
        try {
            $fn();
        } catch (Throwable $e) {
            if (!$e instanceof $expected) {
                throw new AssertionFailed(
                    ($message !== '' ? $message . ': ' : '')
                    . 'ожидалось исключение ' . $expected . ', получено ' . $e::class
                    . ': ' . $e->getMessage()
                );
            }

            return $e;
        }

        throw new AssertionFailed(
            ($message !== '' ? $message . ': ' : '') . 'ожидалось исключение ' . $expected
        );
    }

    private static function dump(mixed $value): string
    {
        if (is_string($value)) {
            return "'" . $value . "'";
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return 'null';
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: (string) $value;
    }
}

function test(string $name, callable $fn): void
{
    TestCase::add($name, $fn);
}
