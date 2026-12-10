<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

/**
 * Чтение тела входящего HTTP-запроса с жёстким ограничением размера.
 *
 * Тело читается из потока порциями и никогда не читается больше
 * `$maxBytes + 1` байт. `CONTENT_LENGTH` не является источником истины:
 * заголовок может отсутствовать, быть некорректным или расходиться с
 * фактическим потоком. Поэтому превышение фиксируется по реально
 * прочитанным байтам.
 */
final class RequestBody
{
    private const CHUNK_BYTES = 8192;

    /**
     * @param resource|null $stream Поток для тестов; по умолчанию php://input.
     */
    public static function read(int $maxBytes = 0, mixed $stream = null): string
    {
        $handle = $stream;
        $opened = false;

        if ($handle === null) {
            $handle = @fopen('php://input', 'rb');

            if ($handle === false) {
                throw new \RuntimeException('Не удалось открыть поток тела запроса');
            }

            $opened = true;
        }

        if (!is_resource($handle)) {
            throw new \InvalidArgumentException('Ожидался ресурс потока тела запроса');
        }

        // Заголовок используется только как подсказка для размера порции.
        // Ограничение и решение о 413 принимаются по фактически прочитанным
        // байтам.
        $declared = self::declaredContentLength();
        $chunkSize = $declared !== null
            ? min(self::CHUNK_BYTES, max(1024, $declared))
            : self::CHUNK_BYTES;

        $limit = $maxBytes > 0 ? $maxBytes + 1 : null;
        $buffer = '';

        try {
            while (true) {
                $readSize = $chunkSize;

                if ($limit !== null) {
                    $remaining = $limit - strlen($buffer);

                    if ($remaining <= 0) {
                        break;
                    }

                    $readSize = min($chunkSize, $remaining);
                }

                $chunk = fread($handle, $readSize);

                if ($chunk === false) {
                    throw new \RuntimeException('Ошибка чтения тела запроса');
                }

                if ($chunk === '') {
                    break;
                }

                $buffer .= $chunk;

                if ($maxBytes > 0 && strlen($buffer) > $maxBytes) {
                    // Содержимое тела намеренно не попадает ни в исключение,
                    // ни в лог.
                    throw new RequestBodyTooLargeException("Тело запроса больше {$maxBytes} байт");
                }
            }
        } finally {
            if ($opened) {
                @fclose($handle);
            }
        }

        return $buffer;
    }

    private static function declaredContentLength(): ?int
    {
        $value = $_SERVER['CONTENT_LENGTH'] ?? null;

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || !ctype_digit($value)) {
            return null;
        }

        return (int) $value;
    }
}
