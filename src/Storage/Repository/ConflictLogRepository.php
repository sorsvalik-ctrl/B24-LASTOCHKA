<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;
use Firmova\LastochkaB24\Support\PiiMasker;

/**
 * Журнал конфликтов полей: кто победил, почему и какие значения были.
 * Значения маскируются и усекаются, чтобы не хранить лишние ПДн.
 */
final class ConflictLogRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function add(
        ?string $correlationId,
        string $entityType,
        ?string $b24Id,
        ?string $lastochkaId,
        string $field,
        mixed $incoming,
        mixed $existing,
        string $winner,
        string $reason,
        string $source
    ): int {
        return $this->db->insert('conflict_log', [
            'correlation_id' => $correlationId,
            'entity_type' => $entityType,
            'b24_id' => $b24Id,
            'lastochka_id' => $lastochkaId,
            'field' => $field,
            'incoming_value' => $this->encodeValue($incoming, $field),
            'existing_value' => $this->encodeValue($existing, $field),
            'winner' => $winner,
            'reason' => $reason,
            'source' => $source,
            'created_at' => Clock::now(),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 50): array
    {
        return $this->db->fetchAll('SELECT * FROM conflict_log ORDER BY id DESC LIMIT ' . max(1, $limit));
    }

    public function count(): int
    {
        $row = $this->db->fetch('SELECT COUNT(*) AS cnt FROM conflict_log');

        return (int) ($row['cnt'] ?? 0);
    }

    private function encodeValue(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        if (PiiMasker::isSensitiveField($field)) {
            return '[redacted]';
        }

        if (is_array($value)) {
            $value = PiiMasker::mask($value);
        } elseif (is_string($value)) {
            $value = PiiMasker::maskString($value);
        }

        $encoded = is_string($value)
            ? $value
            : (json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: (string) $value);

        return mb_substr($encoded, 0, 500);
    }
}
