<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Sync;

/**
 * Разрешение конфликтов при двусторонней синхронизации.
 *
 * Стратегии:
 *   newest_wins  — побеждает более поздний updatedAt;
 *   source_wins  — побеждает система-источник события;
 *   target_wins  — побеждает система-приёмник.
 *
 * Владельцы полей (field_owners) имеют приоритет над стратегией.
 * При равных/близких метках времени сохраняется существующее значение:
 * это защищает от перезаписи более актуальных данных устаревшим событием
 * и от расхождения часов между системами.
 */
final class ConflictResolver
{
    /** @var list<string> */
    private const NON_CONFLICT_FIELDS = ['raw', 'b24Id', 'lastochkaId', 'createdAt', 'updatedAt'];

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly array $config,
        private readonly int $clockSkewSeconds = 2
    ) {
    }

    /**
     * @param array<string, mixed> $incoming канонические данные из источника
     * @param array<string, mixed> $existing канонические данные из приёмника
     * @return array<string, mixed>
     */
    public function resolve(string $entityType, array $incoming, array $existing, string $source): array
    {
        return $this->resolveWithReport($entityType, $incoming, $existing, $source)['data'];
    }

    /**
     * @param array<string, mixed> $incoming
     * @param array<string, mixed> $existing
     * @return array{
     *   data: array<string, mixed>,
     *   conflicts: list<array{field: string, incoming: mixed, existing: mixed, winner: string, reason: string}>
     * }
     */
    public function resolveWithReport(
        string $entityType,
        array $incoming,
        array $existing,
        string $source,
        ?string $strategyOverride = null
    ): array {
        if ($existing === []) {
            return ['data' => $incoming, 'conflicts' => []];
        }

        $settings = $this->config[$entityType] ?? [];
        $strategy = $strategyOverride ?? (string) ($settings['strategy'] ?? 'newest_wins');
        $owners = is_array($settings['field_owners'] ?? null) ? $settings['field_owners'] : [];
        $skew = isset($settings['clock_skew_seconds'])
            ? max(0, (int) $settings['clock_skew_seconds'])
            : $this->clockSkewSeconds;

        $result = $existing;
        $conflicts = [];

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
                    $winner = 'incoming';
                    $reason = 'field_owner';
                } else {
                    $result[$field] = $hasExisting ? $existing[$field] : ($incoming[$field] ?? null);
                    $winner = 'existing';
                    $reason = 'field_owner_other';
                }
            } else {
                [$winner, $reason] = $this->choose($strategy, $incoming, $existing, $hasIncoming, $hasExisting, $skew);

                if ($winner === 'incoming') {
                    // Явный null — это очистка поля. Нельзя подменять его
                    // существующим значением через ??.
                    $result[$field] = $hasIncoming
                        ? $incoming[$field]
                        : ($existing[$field] ?? null);
                } else {
                    $result[$field] = $hasExisting
                        ? $existing[$field]
                        : ($incoming[$field] ?? null);
                }
            }

            if ($hasIncoming && $hasExisting
                && !in_array($field, self::NON_CONFLICT_FIELDS, true)
                && $incoming[$field] !== $existing[$field]
            ) {
                $conflicts[] = [
                    'field' => $field,
                    'incoming' => $incoming[$field],
                    'existing' => $existing[$field],
                    'winner' => $winner,
                    'reason' => $reason,
                ];
            }
        }

        return ['data' => $result, 'conflicts' => $conflicts];
    }

    /**
     * @param array<string, mixed> $incoming
     * @param array<string, mixed> $existing
     * @return array{0: 'incoming'|'existing', 1: string}
     */
    private function choose(
        string $strategy,
        array $incoming,
        array $existing,
        bool $hasIncoming,
        bool $hasExisting,
        int $skew
    ): array {
        if ($strategy === 'source_wins') {
            return $hasIncoming ? ['incoming', 'source_wins'] : ['existing', 'source_wins'];
        }

        if ($strategy === 'target_wins') {
            return $hasExisting ? ['existing', 'target_wins'] : ['incoming', 'target_wins'];
        }

        $incomingAt = $this->timestamp($incoming['updatedAt'] ?? null);
        $existingAt = $this->timestamp($existing['updatedAt'] ?? null);

        if ($incomingAt === null) {
            return ['existing', 'no_incoming_timestamp'];
        }

        if ($existingAt === null) {
            return ['incoming', 'no_existing_timestamp'];
        }

        // Окно расхождения часов применяем только к «грубым» меткам
        // (секундная точность). Если обе метки содержат доли секунды,
        // порядок достоверен и сравниваем точно.
        if ($skew > 0
            && !$this->hasSubsecond((string) ($incoming['updatedAt'] ?? ''))
            && !$this->hasSubsecond((string) ($existing['updatedAt'] ?? ''))
            && abs($incomingAt - $existingAt) <= $skew
        ) {
            // При равных метках побеждает источник события: это прямое
            // изменение, а не эхо (эхо отсекается по хешу раньше).
            return $incomingAt >= $existingAt
                ? ['incoming', 'tie_source_wins']
                : ['existing', 'clock_skew_keep_existing'];
        }

        return $incomingAt > $existingAt
            ? ['incoming', 'newer']
            : ['existing', 'older'];
    }

    private function hasSubsecond(string $value): bool
    {
        return preg_match('~\.\d+~', $value) === 1;
    }

    private function timestamp(mixed $value): ?float
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return (float) (new \DateTimeImmutable($value))->format('U.u');
        } catch (\Throwable) {
            return null;
        }
    }
}
