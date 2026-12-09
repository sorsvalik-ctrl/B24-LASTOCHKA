<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Lastochka;

/**
 * Подпись запросов и событий «Ласточки» по схеме HMAC-SHA256.
 *
 * Подписывается строка "{timestamp}.{raw_body}". Это позволяет:
 *  - проверить целостность тела;
 *  - отсечь повторные запросы по временному окну;
 *  - не передавать секрет в каждом запросе.
 */
final class Signature
{
    public static function compute(string $secret, string $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public static function verify(
        string $secret,
        string $timestamp,
        string $body,
        string $signature,
        int $toleranceSeconds = 300
    ): bool {
        if ($secret === '' || $timestamp === '' || $signature === '') {
            return false;
        }

        if (!ctype_digit($timestamp)) {
            return false;
        }

        $now = time();
        $ts = (int) $timestamp;

        if (abs($now - $ts) > $toleranceSeconds) {
            return false;
        }

        $expected = self::compute($secret, $timestamp, $body);

        return hash_equals($expected, strtolower($signature));
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public static function signRequest(
        array $headers,
        string $secret,
        string $timestamp,
        string $body,
        string $signatureHeader = 'X-Lastochka-Signature',
        string $timestampHeader = 'X-Lastochka-Timestamp'
    ): array {
        $headers[$timestampHeader] = $timestamp;
        $headers[$signatureHeader] = self::compute($secret, $timestamp, $body);

        return $headers;
    }
}
