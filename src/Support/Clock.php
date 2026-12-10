<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

/**
 * Единая точка получения времени. Все отметки хранятся в UTC ISO-8601,
 * чтобы их можно было сравнивать как строки и не зависеть от таймзоны
 * сервера.
 *
 * Для детерминированных тестов TTL/lease время можно «заморозить» через
 * freeze()/advance()/unfreeze(). В production эти методы не вызываются, и
 * поведение остаётся прежним.
 */
final class Clock
{
    private static ?\DateTimeImmutable $frozenNow = null;

    public static function now(): string
    {
        return self::reference()->format('Y-m-d\TH:i:s\Z');
    }

    public static function nowWithMicroseconds(): string
    {
        if (self::$frozenNow !== null) {
            return self::$frozenNow->format('Y-m-d\TH:i:s') . '.000000Z';
        }

        $micro = microtime(true);
        $seconds = (int) $micro;
        $fraction = (int) round(($micro - $seconds) * 1_000_000);

        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%06dZ', $fraction);
    }

    public static function plusSeconds(int $seconds): string
    {
        return self::reference()
            ->modify(($seconds >= 0 ? '+' : '') . $seconds . ' seconds')
            ->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Фиксирует «сейчас» на указанном моменте (или на текущем реальном
     * времени, если $at === null).
     */
    public static function freeze(?string $at = null): void
    {
        self::$frozenNow = $at === null
            ? new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
            : new \DateTimeImmutable($at, new \DateTimeZone('UTC'));
    }

    /**
     * Сдвигает замороженное время. Если время не было заморожено, сначала
     * фиксируется текущий момент.
     */
    public static function advance(int $seconds): void
    {
        self::$frozenNow ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        self::$frozenNow = self::$frozenNow->modify(
            ($seconds >= 0 ? '+' : '') . $seconds . ' seconds'
        );
    }

    public static function unfreeze(): void
    {
        self::$frozenNow = null;
    }

    public static function isFrozen(): bool
    {
        return self::$frozenNow !== null;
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
     * Нормализует метку времени события в UTC с микросекундами.
     * Такой формат сохраняет порядок событий, пришедших в одну секунду,
     * и остаётся лексикографически сравнимым.
     */
    public static function toUtcMicro(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.u\Z');
        } catch (\Throwable) {
            return null;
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

    private static function reference(): \DateTimeImmutable
    {
        return self::$frozenNow ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
