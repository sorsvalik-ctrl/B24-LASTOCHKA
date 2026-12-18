<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Admin;

/**
 * Экранирование и мелкие хелперы для PHP-шаблонов панели.
 * Шаблоны используют только эти функции для вывода, чтобы XSS не
 * просочился через ПДн из payload/сообщений об ошибках.
 */
final class View
{
    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Безопасный JSON внутри <script> или data-атрибута.
     */
    public static function json(mixed $value): string
    {
        return (string) json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /**
     * Компактное отображение UTC-времени из БД в локальном часовом поясе.
     */
    public static function time(?string $utc): string
    {
        if ($utc === null || $utc === '') {
            return '—';
        }

        $ts = strtotime($utc . (str_contains($utc, 'Z') || str_contains($utc, '+') ? '' : ' UTC'));

        if ($ts === false) {
            return (string) $utc;
        }

        return date('d.m.Y H:i:s', $ts);
    }

    /**
     * «5 мин назад» для списков очереди.
     */
    public static function ago(?string $utc): string
    {
        if ($utc === null || $utc === '') {
            return '—';
        }

        $ts = strtotime($utc . (str_contains($utc, 'Z') || str_contains($utc, '+') ? '' : ' UTC'));

        if ($ts === false) {
            return '—';
        }

        $diff = time() - $ts;

        if ($diff < 0) {
            return 'через ' . self::duration(-$diff);
        }

        if ($diff < 5) {
            return 'только что';
        }

        return self::duration($diff) . ' назад';
    }

    public static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' с';
        }

        if ($seconds < 3600) {
            return intdiv($seconds, 60) . ' мин';
        }

        if ($seconds < 86400) {
            return intdiv($seconds, 3600) . ' ч ' . intdiv($seconds % 3600, 60) . ' мин';
        }

        return intdiv($seconds, 86400) . ' д ' . intdiv($seconds % 86400, 3600) . ' ч';
    }

    public static function bytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' Б';
        }

        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' КБ';
        }

        return round($bytes / 1048576, 1) . ' МБ';
    }
}
