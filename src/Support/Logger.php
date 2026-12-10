<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

/**
 * Структурный JSON-логгер. Секреты и токены вырезаются из контекста,
 * чтобы они не попадали в файлы и системы сбора логов.
 */
final class Logger
{
    /** @var list<string> */
    private const REDACT_KEYS = [
        'token', 'secret', 'password', 'passwd', 'authorization', 'signature',
        'api_key', 'apikey', 'access_token', 'refresh_token', 'application_token',
        'webhook', 'cookie', 'private_key',
        'phone', 'email', 'last_name', 'first_name', 'middle_name', 'fio',
        'address', 'inn', 'kpp', 'ogrn', 'snils', 'passport', 'birth',
        'contract', 'client_name', 'contact_name', 'recipient',
        'client_id', 'client_external_id', 'clientb24id', 'clientlastochkaid', 'customer_id',
    ];

    public function __construct(
        private readonly string $channel,
        private readonly ?string $file = null,
        private readonly string $minLevel = 'info',
        private readonly bool $debug = false
    ) {
    }

    /** @param array<string, mixed> $context */
    public function debug(string $message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function log(string $level, string $message, array $context = []): void
    {
        $priority = ['debug' => 10, 'info' => 20, 'warning' => 30, 'error' => 40];
        $min = $priority[$this->minLevel] ?? 20;

        if (($priority[$level] ?? 20) < $min) {
            return;
        }

        $record = [
            'ts' => Clock::nowWithMicroseconds(),
            'level' => $level,
            'channel' => $this->channel,
            'pid' => getmypid(),
            'message' => $message,
            'context' => $this->redact($context),
        ];

        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;

        if ($this->file !== null && $this->file !== '') {
            $dir = dirname($this->file);

            try {
                if (!is_dir($dir)) {
                    RuntimePermissions::ensureDirectory($dir);
                } elseif (self::isRuntimeDirectory($dir)) {
                    // Не меняем права системных каталогов вне var/ (например,
                    // если LOG_FILE указывает в /var/log).
                    RuntimePermissions::restrictDirectory($dir);
                }
            } catch (\Throwable) {
                // Логгер не должен прерывать обработку запроса/задачи.
            }

            $handle = @fopen($this->file, 'ab');

            if ($handle === false) {
                @file_put_contents('php://stderr', $line, FILE_APPEND);

                return;
            }

            // Ограничиваем права до записи содержимого, а не после.
            RuntimePermissions::restrictFile($this->file);

            if (@flock($handle, LOCK_EX)) {
                @fwrite($handle, $line);
                @flock($handle, LOCK_UN);
            }

            @fclose($handle);

            return;
        }

        // STDERR не определён в web SAPI (FPM/Apache).
        file_put_contents('php://stderr', $line, FILE_APPEND);
    }

    private static function isRuntimeDirectory(string $dir): bool
    {
        if (!defined('APP_ROOT')) {
            return false;
        }

        $root = realpath(APP_ROOT . '/var');
        $real = realpath($dir);

        if ($root === false || $real === false) {
            return false;
        }

        return $real === $root || str_starts_with($real, $root . DIRECTORY_SEPARATOR);
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function redact(array $context): array
    {
        $result = [];

        foreach ($context as $key => $value) {
            $lower = strtolower((string) $key);

            foreach (self::REDACT_KEYS as $needle) {
                if (str_contains($lower, $needle)) {
                    $result[$key] = '[redacted]';
                    continue 2;
                }
            }

            if (is_array($value)) {
                $result[$key] = $this->redact($value);
            } elseif (is_string($value) && strlen($value) > 2000) {
                $result[$key] = substr($this->redactString($value), 0, 2000) . '…[truncated]';
            } elseif (is_string($value)) {
                $result[$key] = $this->redactString($value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function redactString(string $value): string
    {
        // URL входящего вебхука Битрикс24: /rest/<user_id>/<token>/
        $value = preg_replace('~(/rest/\d+/)[A-Za-z0-9._-]+~', '$1[redacted]', $value) ?? $value;

        // Токены в query string.
        $value = preg_replace(
            '~([?&](?:token|access_token|api_key|apikey|secret)=)[^&\s]+~i',
            '$1[redacted]',
            $value
        ) ?? $value;

        // Email и телефоны в тексте ошибок/тел запросов.
        $value = preg_replace(
            '~[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}~i',
            '[email]',
            $value
        ) ?? $value;

        $value = preg_replace(
            '~(?<![\dA-Za-z])\+?\d[\d\s().-]{8,}\d(?![\dA-Za-z])~u',
            '[phone]',
            $value
        ) ?? $value;

        return PiiMasker::maskString($value);
    }
}
