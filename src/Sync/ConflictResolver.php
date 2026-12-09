<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

/**
 * Разрешение конфликтов при двусторонней синхронизации.
 *
 * Стратегии:
 *   newest_wins  — побеждает более поздний updatedAt (по умолчанию);
 *   source_wins  — побеждает система-источник события;
 *   target_wins  — побеждает система-приёмник.
 *
 * Владельцы полей (field_owners) имеют приоритет над стратегией: например,
 * статус отправки может быть собственностью «Ласточки», а сумма — Битрикс24.
 */
final class ConflictResolver
{
    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config)
    {
    }

    /**
     * @param array<string, mixed> $incoming канонические данные из источника
     * @param array<string, mixed> $existing канонические данные из приёмника
     * @return array<string, mixed>
     */
    public function resolve(string $entityType, array $incoming, array $existing, string $source): array
    {
        if ($existing === []) {
            return $incoming;
        }

        $settings = $this->config[$entityType] ?? [];
        $strategy = (string) ($settings['strategy'] ?? 'newest_wins');
        $owners = is_array($settings['field_owners'] ?? null) ? $settings['field_owners'] : [];

        $result = $existing;

        foreach (array_keys(Schema::fields($entityType)) as $field) {
            if ($field === 'raw') {
                continue;
            }

            $hasIncoming = array_key_exists($field, $incoming);
            $hasExisting = array_key_exists($field, $existing);

            if (!$hasIncoming && !$hasExisting) {
                continue;
            }

            $owner = $owners[$field] ?? null;

            if ($owner !== null) {
                if ($owner === $source && $hasIncoming) {
                    $result[$field] = $incoming[$field];
                }

                continue;
            }

            $result[$field] = match ($strategy) {
                'source_wins' => $hasIncoming ? $incoming[$field] : $existing[$field],
                'target_wins' => $hasExisting ? $existing[$field] : $incoming[$field],
                default => $this->newest($incoming, $existing, $field),
            };
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $incoming
     * @param array<string, mixed> $existing
     */
    private function newest(array $incoming, array $existing, string $field): mixed
    {
        $incomingAt = $this->timestamp($incoming['updatedAt'] ?? null);
        $existingAt = $this->timestamp($existing['updatedAt'] ?? null);

        if ($incomingAt === null) {
            return $existing[$field] ?? null;
        }

        if ($existingAt === null || $incomingAt >= $existingAt) {
            return $incoming[$field] ?? ($existing[$field] ?? null);
        }

        return $existing[$field] ?? null;
    }

    private function timestamp(mixed $value): ?int
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }
}
