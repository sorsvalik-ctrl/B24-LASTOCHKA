<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

final class DateWindow
{
    public static function subtractSeconds(string $iso, int $seconds): string
    {
        try {
            $date = new \DateTimeImmutable($iso);

            return $date->sub(new \DateInterval('PT' . max(0, $seconds) . 'S'))->format('Y-m-d\TH:i:sP');
        } catch (\Throwable) {
            return $iso;
        }
    }

    public static function initialSince(int $days): string
    {
        return (new \DateTimeImmutable('-' . max(1, $days) . ' days'))->format('Y-m-d\TH:i:sP');
    }

    public static function max(?string $a, ?string $b): ?string
    {
        if ($a === null || $a === '') {
            return $b;
        }

        if ($b === null || $b === '') {
            return $a;
        }

        try {
            $da = new \DateTimeImmutable($a);
            $db = new \DateTimeImmutable($b);

            return $da >= $db ? $a : $b;
        } catch (\Throwable) {
            return strcmp($a, $b) >= 0 ? $a : $b;
        }
    }
}
