<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Lastochka;

/**
 * Гибкий разбор входящего события «Ласточки».
 *
 * Формат событий пока неизвестен, поэтому поддерживаются типовые варианты:
 *   {"event":"shipment.updated","data":{"id":"..."}}
 *   {"type":"shipment.created","id":"..."}
 *   {"resource":"shipments","action":"update","id":"..."}
 *   {"entity":"shipment","event":"update","object_id":"..."}
 *
 * Когда появится официальная схема, достаточно уточнить resource_map
 * и/или этот класс.
 */
final class EventNormalizer
{
    /** @param array<string, string> $resourceMap */
    public function __construct(private readonly array $resourceMap = [])
    {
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
        $event = (string) ($payload['event'] ?? $payload['type'] ?? '');
        $actionRaw = (string) ($payload['action'] ?? '');
        $resource = $payload['resource'] ?? $payload['entity'] ?? $payload['object'] ?? null;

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
