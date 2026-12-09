<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

/**
 * Структурное маскирование персональных данных.
 *
 * Используется для безопасного логирования и (опционально) для хранения
 * входящих payload в усечённом виде. Маскирование выполняется по именам
 * полей на любой глубине, а также по типовым шаблонам email/телефона.
 */
final class PiiMasker
{
    /** @var list<string> */
    private const SENSITIVE_KEYS = [
        'fio', 'full_name', 'fullname', 'first_name', 'firstname', 'last_name', 'lastname',
        'middle_name', 'middlename', 'second_name', 'surname', 'patronymic',
        'phone', 'phone_number', 'mobile', 'email', 'e_mail',
        'address', 'postal_address', 'delivery_address',
        'inn', 'kpp', 'ogrn', 'ogrnip', 'snils', 'passport', 'passport_number',
        'birth_date', 'birthday', 'contract', 'contract_number',
        'client_name', 'contact_name', 'recipient', 'recipient_name',
        'client_id', 'client_external_id', 'clientb24id', 'clientlastochkaid', 'customer_id',
        'card_number', 'iban', 'account_number', 'bank_account',
    ];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function mask(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $lower = strtolower((string) $key);

            if (self::isSensitiveKey($lower)) {
                $result[$key] = '[redacted]';
                continue;
            }

            if (is_array($value)) {
                $result[$key] = self::mask($value);
                continue;
            }

            if (is_string($value)) {
                $result[$key] = self::maskString($value);
                continue;
            }

            $result[$key] = $value;
        }

        return $result;
    }

    public static function maskString(string $value): string
    {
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

        // Bearer/API-key в тексте исключений.
        $value = preg_replace(
            '~(Bearer\s+|X-API-Key:\s*|Api-Key:\s*)[A-Za-z0-9._\~+/-]+=*~i',
            '$1[redacted]',
            $value
        ) ?? $value;

        // Секреты в JSON/query-подобных строках.
        $value = preg_replace(
            '~("?(?:token|access_token|refresh_token|secret|password|api_key|apikey|application_token)"?\s*[:=]\s*"?)([^"\s,&}]+)~i',
            '$1[redacted]',
            $value
        ) ?? $value;

        return $value;
    }

    public static function isSensitiveField(string $key): bool
    {
        return self::isSensitiveKey(strtolower($key));
    }

    private static function isSensitiveKey(string $key): bool
    {
        foreach (self::SENSITIVE_KEYS as $needle) {
            if ($key === $needle || str_contains($key, $needle)) {
                return true;
            }
        }

        return false;
    }
}
