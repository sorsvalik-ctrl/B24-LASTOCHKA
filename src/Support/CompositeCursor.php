<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

/**
 * Составной курсор (DATE_MODIFY, ID) для pull-синхронизации Битрикс24.
 *
 * Хранится как JSON в таблице cursors. Старое значение (просто ISO-дата)
 * читается как дата без ID — это обеспечивает обратную совместимость.
 */
final class CompositeCursor
{
    /**
     * @return array{date: ?string, id: ?string}
     */
    public static function parse(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return ['date' => null, 'id' => null];
        }

        $decoded = json_decode($value, true);

        if (is_array($decoded) && isset($decoded['date']) && is_string($decoded['date'])) {
            return [
                'date' => $decoded['date'],
                'id' => isset($decoded['id']) && $decoded['id'] !== null ? (string) $decoded['id'] : null,
            ];
        }

        return ['date' => $value, 'id' => null];
    }

    public static function encode(?string $date, ?string $id): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        return json_encode(
            ['date' => $date, 'id' => $id],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '';
    }

    /**
     * @return -1|0|1
     */
    public static function compare(?string $dateA, ?string $idA, ?string $dateB, ?string $idB): int
    {
        if ($dateA === null && $dateB === null) {
            return 0;
        }

        if ($dateA === null) {
            return -1;
        }

        if ($dateB === null) {
            return 1;
        }

        $ta = self::timestamp($dateA);
        $tb = self::timestamp($dateB);

        if ($ta !== $tb) {
            return $ta <=> $tb;
        }

        return self::compareIds($idA, $idB);
    }

    /**
     * @return -1|0|1
     */
    public static function compareIds(?string $idA, ?string $idB): int
    {
        if ($idA === null || $idA === '') {
            return ($idB === null || $idB === '') ? 0 : -1;
        }

        if ($idB === null || $idB === '') {
            return 1;
        }

        if (ctype_digit($idA) && ctype_digit($idB)) {
            return (int) $idA <=> (int) $idB;
        }

        return strcmp($idA, $idB) <=> 0;
    }

    private static function timestamp(string $value): int
    {
        try {
            return (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Throwable) {
            return 0;
        }
    }
}
