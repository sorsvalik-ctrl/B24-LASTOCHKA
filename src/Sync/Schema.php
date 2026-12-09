<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

/**
 * Каноническая модель по согласованному списку данных.
 *
 * Отправка  → сделка Битрикс24 / shipment в «Ласточке»
 * Клиент    → компания Битрикс24 / counterparty в «Ласточке»
 * Контакт   → контакт Битрикс24 / contact в «Ласточке»
 */
final class Schema
{
    /** @var array<string, array<string, array{type: string, required?: bool}>> */
    private const FIELDS = [
        EntityType::COUNTERPARTY => [
            'name' => ['type' => 'string', 'required' => true],
            'clientStatus' => ['type' => 'string'],
            'inn' => ['type' => 'string'],
            'kpp' => ['type' => 'string'],
            'contract' => ['type' => 'string'],
            'address' => ['type' => 'string'],
            'b24Id' => ['type' => 'string'],
            'lastochkaId' => ['type' => 'string'],
            'createdAt' => ['type' => 'string'],
            'updatedAt' => ['type' => 'string'],
            'deleted' => ['type' => 'bool'],
            'raw' => ['type' => 'array'],
        ],
        EntityType::CONTACT => [
            'lastName' => ['type' => 'string'],
            'firstName' => ['type' => 'string'],
            'middleName' => ['type' => 'string'],
            'position' => ['type' => 'string'],
            'phone' => ['type' => 'string'],
            'email' => ['type' => 'string'],
            'companyB24Id' => ['type' => 'string'],
            'companyLastochkaId' => ['type' => 'string'],
            'b24Id' => ['type' => 'string'],
            'lastochkaId' => ['type' => 'string'],
            'createdAt' => ['type' => 'string'],
            'updatedAt' => ['type' => 'string'],
            'deleted' => ['type' => 'bool'],
            'raw' => ['type' => 'array'],
        ],
        EntityType::SHIPMENT => [
            'shipmentId' => ['type' => 'string'],
            'number' => ['type' => 'string'],
            'clientB24Id' => ['type' => 'string'],
            'clientLastochkaId' => ['type' => 'string'],
            'batchNumber' => ['type' => 'string'],
            'carrierId' => ['type' => 'string'],
            'route' => ['type' => 'string'],
            'weightKg' => ['type' => 'float'],
            'amount' => ['type' => 'float'],
            'currency' => ['type' => 'string'],
            'status' => ['type' => 'string'],
            'relatedShipmentId' => ['type' => 'string'],
            'b24Id' => ['type' => 'string'],
            'lastochkaId' => ['type' => 'string'],
            'createdAt' => ['type' => 'string'],
            'updatedAt' => ['type' => 'string'],
            'deleted' => ['type' => 'bool'],
            'raw' => ['type' => 'array'],
        ],
        EntityType::PAYMENT => [
            'number' => ['type' => 'string'],
            'shipmentB24Id' => ['type' => 'string'],
            'shipmentLastochkaId' => ['type' => 'string'],
            'amount' => ['type' => 'float'],
            'currency' => ['type' => 'string'],
            'status' => ['type' => 'string'],
            'paidAt' => ['type' => 'string'],
            'method' => ['type' => 'string'],
            'purpose' => ['type' => 'string'],
            'b24Id' => ['type' => 'string'],
            'lastochkaId' => ['type' => 'string'],
            'createdAt' => ['type' => 'string'],
            'updatedAt' => ['type' => 'string'],
            'deleted' => ['type' => 'bool'],
            'raw' => ['type' => 'array'],
        ],
    ];

    /**
     * Поля, которые не участвуют в сравнении версий.
     *
     * @var list<string>
     */
    private const VOLATILE_FIELDS = [
        'b24Id', 'lastochkaId', 'createdAt', 'updatedAt', 'raw', 'deleted',
    ];

    /**
     * @return array<string, array{type: string, required?: bool}>
     */
    public static function fields(string $entityType): array
    {
        if (!isset(self::FIELDS[$entityType])) {
            throw new \InvalidArgumentException("Неизвестный тип сущности: {$entityType}");
        }

        return self::FIELDS[$entityType];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function filter(string $entityType, array $data): array
    {
        $known = array_keys(self::fields($entityType));
        $result = [];

        foreach ($data as $key => $value) {
            if (in_array($key, $known, true)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    public static function validate(string $entityType, array $data): array
    {
        $errors = [];

        foreach (self::fields($entityType) as $field => $rules) {
            $value = $data[$field] ?? null;

            if (($rules['required'] ?? false) && ($value === null || $value === '')) {
                $errors[] = "Поле '{$field}' обязательно";
                continue;
            }

            if ($value === null) {
                continue;
            }

            $valid = match ($rules['type']) {
                'string' => is_string($value) || is_numeric($value),
                'float' => is_numeric($value),
                'int' => is_int($value) || (is_string($value) && ctype_digit($value)),
                'bool' => is_bool($value) || in_array($value, [0, 1, '0', '1'], true),
                'array' => is_array($value),
                default => true,
            };

            if (!$valid) {
                $errors[] = "Поле '{$field}' имеет неверный тип (ожидается {$rules['type']})";
            }
        }

        return $errors;
    }

    /**
     * Стабильный хеш бизнес-полей.
     *
     * @param array<string, mixed> $data
     */
    public static function hash(string $entityType, array $data): string
    {
        $payload = [];

        foreach (array_keys(self::fields($entityType)) as $field) {
            if (in_array($field, self::VOLATILE_FIELDS, true)) {
                continue;
            }

            $value = $data[$field] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $payload[$field] = self::normalize($value);
        }

        ksort($payload);

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::normalize(...), $value);
        }

        ksort($value);

        return array_map(self::normalize(...), $value);
    }
}
