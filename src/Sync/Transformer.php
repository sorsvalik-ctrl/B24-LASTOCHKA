<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

/**
 * Преобразования значений при чтении/записи.
 *
 * Спецификация преобразования — строка или массив:
 *   'datetime'
 *   ['type' => 'datetime', 'format' => 'Y-m-d\TH:i:sP', 'timezone' => 'Europe/Moscow']
 *   ['type' => 'enum', 'map' => ['b24' => ['S' => 'won'], 'lastochka' => ['completed' => 'won']]]
 *
 * Для разных систем можно задать разные преобразования:
 *   'transform' => ['b24' => 'datetime', 'lastochka' => 'date']
 */
final class Transformer
{
    public function apply(mixed $value, mixed $spec, string $system, string $direction): mixed
    {
        if ($spec === null) {
            return $value;
        }

        if (is_array($spec) && !isset($spec['type']) && (isset($spec['b24']) || isset($spec['lastochka']))) {
            $spec = $spec[$system] ?? null;
            if ($spec === null) {
                return $value;
            }
        }

        if (is_string($spec)) {
            $spec = ['type' => $spec];
        }

        if (!is_array($spec) || !isset($spec['type'])) {
            return $value;
        }

        if ($value === null) {
            return null;
        }

        return match ((string) $spec['type']) {
            'string' => (string) $value,
            'trim' => trim((string) $value),
            'lower' => mb_strtolower(trim((string) $value)),
            'upper' => mb_strtoupper(trim((string) $value)),
            'digits' => preg_replace('/\D+/', '', (string) $value) ?? '',
            'phone' => $this->phone($value),
            'int' => (int) $value,
            'money' => round((float) str_replace(',', '.', (string) $value), 2),
            'bool' => $this->bool($value),
            'date' => $this->date($value, $spec, $direction),
            'datetime' => $this->datetime($value, $spec, $direction),
            'first' => $this->first($value),
            'multi' => $this->multi($value, $spec, $system, $direction),
            'json' => $this->json($value, $direction),
            'enum' => $this->enum($value, $spec, $system, $direction),
            default => $value,
        };
    }

    private function phone(mixed $value): string
    {
        if (is_array($value)) {
            $value = $this->first($value);
        }

        $digits = preg_replace('/[^\d+]/', '', (string) $value) ?? '';

        if (str_starts_with($digits, '8') && strlen($digits) === 11) {
            $digits = '+7' . substr($digits, 1);
        }

        return $digits;
    }

    private function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower((string) $value), ['1', 'true', 'y', 'yes', 'on', 'да'], true);
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function date(mixed $value, array $spec, string $direction): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $date = new \DateTimeImmutable((string) $value);
        } catch (\Throwable) {
            return (string) $value;
        }

        if ($direction === 'read') {
            return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        }

        $timezone = new \DateTimeZone((string) ($spec['timezone'] ?? date_default_timezone_get()));

        return $date->setTimezone($timezone)->format((string) ($spec['format'] ?? 'Y-m-d'));
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function datetime(mixed $value, array $spec, string $direction): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $date = new \DateTimeImmutable((string) $value);
        } catch (\Throwable) {
            return (string) $value;
        }

        if ($direction === 'read') {
            return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        }

        $timezone = new \DateTimeZone((string) ($spec['timezone'] ?? date_default_timezone_get()));

        return $date->setTimezone($timezone)->format((string) ($spec['format'] ?? 'Y-m-d\TH:i:sP'));
    }

    private function first(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $first = $value[0] ?? null;

        if (is_array($first)) {
            return $first['VALUE'] ?? $first['value'] ?? (reset($first) ?: null);
        }

        return $first;
    }

    /**
     * Поле-мультизначение Битрикс24: PHONE/EMAIL/WEB — массив объектов.
     * На чтении берём первое значение, на записи упаковываем скаляр обратно.
     *
     * @param array<string, mixed> $spec
     */
    private function multi(mixed $value, array $spec, string $system, string $direction): mixed
    {
        $inner = $spec['inner'] ?? null;

        if ($direction === 'read') {
            $scalar = is_array($value) ? $this->first($value) : $value;

            return $inner !== null ? $this->apply($scalar, $inner, $system, 'read') : $scalar;
        }

        $scalar = $inner !== null ? $this->apply($value, $inner, $system, 'write') : $value;

        if (is_array($scalar) || $scalar === null || $scalar === '') {
            return $scalar;
        }

        return [['VALUE' => (string) $scalar, 'VALUE_TYPE' => 'WORK']];
    }

    private function json(mixed $value, string $direction): mixed
    {
        if ($direction === 'read') {
            if (is_string($value)) {
                $decoded = json_decode($value, true);

                return is_array($decoded) ? $decoded : $value;
            }

            return $value;
        }

        return is_array($value)
            ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : $value;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function enum(mixed $value, array $spec, string $system, string $direction): mixed
    {
        $map = $spec['map'][$system] ?? [];

        if (!is_array($map) || $map === []) {
            return $value;
        }

        if ($direction === 'read') {
            return $map[(string) $value] ?? ($spec['default'] ?? $value);
        }

        $writeMap = $spec['write_map'][$system] ?? array_flip($map);

        return $writeMap[(string) $value] ?? ($spec['default'] ?? $value);
    }
}
