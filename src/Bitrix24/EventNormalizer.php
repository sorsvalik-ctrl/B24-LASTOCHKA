<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Bitrix24;

use Firmova\LastochkaB24\Support\Clock;

/**
 * Приводит событие Битрикс24 к внутреннему виду:
 * entity_type + action + entity_id.
 */
final class EventNormalizer
{
    /** @var array<string, string> */
    private const ENTITY_PREFIXES = [
        'ONCRMCOMPANY' => 'counterparty',
        'ONCRMCONTACT' => 'contact',
        'ONCRMDEAL' => 'shipment',
        'ONCRMPAYMENT' => 'payment',
        'ONCRMINVOICE' => 'payment',
        'ONCRMDYNAMICITEM' => 'shipment',
    ];

    /**
     * @param array<string, mixed> $payload
     * @return array{event: string, entity_type: string, action: string, entity_id: ?string, occurred_at: string}|null
     */
    public function normalize(array $payload): ?array
    {
        $event = (string) ($payload['event'] ?? '');

        if ($event === '') {
            return null;
        }

        $entityType = null;

        foreach (self::ENTITY_PREFIXES as $prefix => $type) {
            if (str_starts_with($event, $prefix)) {
                $entityType = $type;
                break;
            }
        }

        if ($entityType === null) {
            return null;
        }

        $action = 'update';

        if (str_ends_with($event, 'ADD')) {
            $action = 'add';
        } elseif (str_ends_with($event, 'DELETE')) {
            $action = 'delete';
        }

        $data = $payload['data'] ?? [];
        $fields = is_array($data) && is_array($data['FIELDS'] ?? null) ? $data['FIELDS'] : [];
        $entityId = $fields['ID'] ?? ($data['ID'] ?? null);

        $ts = $payload['ts'] ?? null;

        return [
            'event' => $event,
            'entity_type' => $entityType,
            'action' => $action,
            'entity_id' => $entityId !== null ? (string) $entityId : null,
            'occurred_at' => is_numeric($ts) ? gmdate('Y-m-d\TH:i:s\Z', (int) $ts) : Clock::now(),
        ];
    }
}
