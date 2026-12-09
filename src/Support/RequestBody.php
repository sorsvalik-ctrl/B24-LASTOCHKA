<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

final class RequestBody
{
    public static function read(int $maxBytes = 0): string
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

        if ($maxBytes > 0 && $length > $maxBytes) {
            throw new RequestBodyTooLargeException("Тело запроса больше {$maxBytes} байт");
        }

        $raw = (string) file_get_contents('php://input');

        if ($maxBytes > 0 && strlen($raw) > $maxBytes) {
            throw new RequestBodyTooLargeException("Тело запроса больше {$maxBytes} байт");
        }

        return $raw;
    }
}
