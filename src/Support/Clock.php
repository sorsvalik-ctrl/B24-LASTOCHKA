<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

/**
 * Единая точка получения времени. Все отметки хранятся в UTC ISO-8601,
 * чтобы их можно было сравнивать как строки и не зависеть от таймзоны сервера.
 */
final class Clock
{
    public static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    public static function nowWithMicroseconds(): string
    {
        $micro = microtime(true);
        $seconds = (int) $micro;
        $fraction = (int) round(($micro - $seconds) * 1_000_000);

        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%06dZ', $fraction);
    }

    public static function plusSeconds(int $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', time() + $seconds);
    }

    public static function toUtc(string $value): string
    {
        if ($value === '') {
            return self::now();
        }

        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));

            return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return self::now();
        }
    }

    /**
     * Парсит дату Битрикс24 (обычно с офсетом портала) и возвращает UTC.
     */
    public static function fromBitrix(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return self::toUtc($value);
    }
}
