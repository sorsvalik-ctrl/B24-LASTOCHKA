<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Lastochka;

/**
 * Разбор входящего события «Ласточки».
 *
 * Поддерживаются два семейства форматов:
 *
 * 1. Согласованный контракт полного снимка:
 *    {
 *      "entity_type": "company|contact|shipment",
 *      "event": "created|updated|deleted",
 *      "event_id": "<uuid>",
 *      "timestamp": "2026-12-10T07:08:00Z",
 *      "data": { ... полный снимок ... }
 *    }
 *
 * 2. Исторические варианты, где тип сущности и действие закодированы в
 *    строке события или отдельных полях:
 *    {"event":"shipment.updated","data":{"id":"..."}}
 *    {"type":"shipment.created","id":"..."}
 *    {"resource":"shipments","action":"update","id":"..."}
 *    {"entity":"shipment","event":"update","object_id":"..."}
 *
 * Контракт полного снимка валидируется отдельно методом validateEnvelope().
 * Исторические форматы сохраняются для обратной совместимости.
 */
final class EventNormalizer
{
    /** @var list<string> */
    private const CONTRACT_ENTITY_TYPES = ['company', 'contact', 'shipment'];

    /** @var list<string> */
    private const CONTRACT_EVENTS = ['created', 'updated', 'deleted'];

    /**
     * Описание полей снимка: [тип, обязательное, допускает null].
     *
     * @var array<string, array<string, array{0: string, 1: bool, 2: bool}>>
     */
    private const SNAPSHOT_FIELDS = [
        'company' => [
            'id' => ['string', true, false],
            'name' => ['string', true, false],
            'status' => ['string', false, true],
            'inn' => ['string', false, true],
            'kpp' => ['string', false, true],
            'contract' => ['string', false, true],
            'address' => ['string', false, true],
        ],
        'contact' => [
            'id' => ['string', true, false],
            'last_name' => ['string', true, false],
            'first_name' => ['string', true, false],
            'middle_name' => ['string', false, true],
            'position' => ['string', false, true],
            'phone' => ['string', true, false],
            'email' => ['string', true, false],
            'company_id' => ['string', true, false],
        ],
        'shipment' => [
            'id' => ['string', true, false],
            'number' => ['string', true, false],
            'client_id' => ['string', true, false],
            'batch_number' => ['int', true, false],
            'transport_company' => ['string', true, false],
            'route' => ['string', true, false],
            'weight' => ['number', true, false],
            'amount' => ['number', true, false],
            'currency' => ['string', true, false],
            'status' => ['string', true, false],
        ],
    ];

    /** @param array<string, string> $resourceMap */
    public function __construct(private readonly array $resourceMap = [])
    {
    }

    /**
     * Признак согласованного контракта полного снимка.
     *
     * @param array<string, mixed> $payload
     */
    public function isContractEnvelope(array $payload): bool
    {
        return array_key_exists('entity_type', $payload);
    }

    /**
     * Проверяет конверт и полный снимок согласованного контракта.
     *
     * Возвращает код ошибки или null. Для исторических форматов (без
     * entity_type) проверка не выполняется — они обрабатываются как раньше.
     *
     * @param array<string, mixed> $payload
     */
    public function validateEnvelope(array $payload): ?string
    {
        if (!$this->isContractEnvelope($payload)) {
            return null;
        }

        $type = $payload['entity_type'] ?? null;

        if (!is_string($type) || !in_array($type, self::CONTRACT_ENTITY_TYPES, true)) {
            return 'invalid_entity_type';
        }

        $event = $payload['event'] ?? null;

        if (!is_string($event) || !in_array($event, self::CONTRACT_EVENTS, true)) {
            return 'invalid_event';
        }

        if (array_key_exists('event_id', $payload)
            && (!is_string($payload['event_id']) || trim($payload['event_id']) === '')
        ) {
            return 'invalid_event_id';
        }

        $timestamp = $payload['timestamp'] ?? null;

        if (!is_string($timestamp) || !$this->isTimestamp($timestamp)) {
            return 'invalid_timestamp';
        }

        $data = $payload['data'] ?? null;

        if (!is_array($data) || array_is_list($data)) {
            return 'invalid_data';
        }

        return $this->validateSnapshot($type, $event, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function validateSnapshot(string $type, string $event, array $data): ?string
    {
        if (!isset($data['id']) || !is_string($data['id']) || $data['id'] === '') {
            return 'missing_field:id';
        }

        // Для deleted полный снимок не требуется: достаточно идентификатора.
        if ($event === 'deleted') {
            return null;
        }

        foreach (self::SNAPSHOT_FIELDS[$type] as $field => [$expected, $required, $nullable]) {
            $exists = array_key_exists($field, $data);
            $value = $exists ? $data[$field] : null;

            if (!$exists || $value === null) {
                if ($required) {
                    return 'missing_field:' . $field;
                }

                if ($value === null && !$nullable && $exists) {
                    return 'invalid_field_type:' . $field;
                }

                continue;
            }

            $valid = match ($expected) {
                'string' => is_string($value),
                'int' => is_int($value),
                'number' => is_int($value) || is_float($value),
                default => false,
            };

            if (!$valid) {
                return 'invalid_field_type:' . $field;
            }
        }

        return null;
    }

    private function isTimestamp(string $value): bool
    {
        // Требуется ISO 8601 с явным часовым поясом: Z или ±hh:mm.
        if (preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/', $value) !== 1) {
            return false;
        }

        try {
            new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{
     *     event: string,
     *     entity_type: string,
     *     action: string,
     *     entity_id: ?string,
     *     occurred_at: string,
     *     event_id: ?string,
     *     version: ?int
     * }|null
     */
    public function normalize(array $payload): ?array
    {
        $declaredType = $payload['entity_type'] ?? null;
        $event = (string) ($payload['event'] ?? $payload['type'] ?? '');
        $actionRaw = (string) ($payload['action'] ?? '');
        $resource = $payload['resource'] ?? $payload['entity'] ?? $payload['object'] ?? null;

        if (is_string($declaredType) && $declaredType !== '') {
            $resource = $declaredType;

            if ($actionRaw === '' && in_array($event, self::CONTRACT_EVENTS, true)) {
                $actionRaw = $event;
            }
        }

        if ($resource === null && $event !== '' && str_contains($event, '.')) {
            [$resource, $actionRaw] = explode('.', $event, 2);
        }

        if (!is_string($resource) || $resource === '') {
            return null;
        }

        $entityType = $this->resourceMap[$resource] ?? $this->singularize($resource);

        if ($entityType === '') {
            return null;
        }

        $id = $payload['id']
            ?? $payload['object_id']
            ?? $payload['data']['id']
            ?? $payload['payload']['id']
            ?? $payload['record']['id']
            ?? null;

        $action = $this->action($actionRaw !== '' ? $actionRaw : $event);
        $ts = $payload['timestamp'] ?? $payload['ts'] ?? null;
        $occurredAt = is_numeric($ts)
            ? gmdate('Y-m-d\TH:i:s\Z', (int) $ts)
            : (is_string($ts) && $ts !== '' ? $ts : gmdate('Y-m-d\TH:i:s\Z'));

        return [
            'event' => $event !== '' ? $event : $resource . '.' . $action,
            'entity_type' => $entityType,
            'action' => $action,
            'entity_id' => $id !== null ? (string) $id : null,
            'occurred_at' => $occurredAt,
            'event_id' => $this->eventId($payload),
            'version' => $this->version($payload),
        ];
    }

    /**
     * Стабильный ID доставки. Нужен для дедупликации повторов.
     * Поле `id` намеренно не используется: это ID сущности, а не события.
     *
     * @param array<string, mixed> $payload
     */
    private function eventId(array $payload): ?string
    {
        $keys = ['event_id', 'eventId', 'event_uuid', 'eventUuid', 'delivery_id', 'deliveryId', 'message_id', 'messageId'];

        foreach ([$payload, $this->nestedObject($payload)] as $source) {
            foreach ($keys as $key) {
                $value = $source[$key] ?? null;

                if (is_string($value) && $value !== '') {
                    return $value;
                }

                if (is_int($value)) {
                    return (string) $value;
                }
            }
        }

        return null;
    }

    /**
     * Монотонная версия сущности для отбрасывания запоздавших событий.
     *
     * @param array<string, mixed> $payload
     */
    private function version(array $payload): ?int
    {
        $keys = ['version', 'revision', 'seq', 'sequence'];

        foreach ([$payload, $this->nestedObject($payload)] as $source) {
            foreach ($keys as $key) {
                $value = $source[$key] ?? null;

                if (is_int($value)) {
                    return $value;
                }

                if (is_string($value) && $value !== '' && ctype_digit($value)) {
                    return (int) $value;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function nestedObject(array $payload): array
    {
        foreach (['data', 'payload', 'object', 'record', 'item'] as $key) {
            $candidate = $payload[$key] ?? null;

            if (is_array($candidate) && !array_is_list($candidate)) {
                return $candidate;
            }
        }

        return [];
    }

    private function action(string $value): string
    {
        $value = strtolower($value);

        if (str_contains($value, 'delete') || str_contains($value, 'remove')) {
            return 'delete';
        }

        if (str_contains($value, 'create') || str_contains($value, 'add') || str_contains($value, 'new')) {
            return 'add';
        }

        return 'update';
    }

    private function singularize(string $resource): string
    {
        $resource = strtolower(trim($resource));

        return match ($resource) {
            'counterparties', 'companies', 'company', 'contractors' => 'counterparty',
            'contacts', 'persons', 'people' => 'contact',
            'orders', 'deals', 'shipments', 'requests' => 'shipment',
            'payments', 'invoices' => 'payment',
            default => rtrim($resource, 's'),
        };
    }
}
