<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Tests\Support;

use Firmova\LastochkaB24\Bitrix24\GatewayInterface;

/**
 * In-memory заглушка Битрикс24 для тестов синхронизации.
 */
final class FakeB24Gateway implements GatewayInterface
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $store = [];

    /** @var array<string, int> */
    private array $sequences = [];

    private int $version = 0;

    public function fetch(string $entityType, string $id): ?array
    {
        return $this->store[$entityType][$id] ?? null;
    }

    public function create(string $entityType, array $fields): string
    {
        $this->sequences[$entityType] = ($this->sequences[$entityType] ?? 0) + 1;
        $id = (string) $this->sequences[$entityType];

        $this->store[$entityType][$id] = array_merge($fields, [
            'ID' => $id,
            'DATE_MODIFY' => $this->nextTimestamp(),
        ]);

        return $id;
    }

    public function update(string $entityType, string $id, array $fields): void
    {
        $existing = $this->store[$entityType][$id] ?? [];
        $this->store[$entityType][$id] = array_merge($existing, $fields, [
            'ID' => $id,
            'DATE_MODIFY' => $this->nextTimestamp(),
        ]);
    }

    public function delete(string $entityType, string $id): void
    {
        unset($this->store[$entityType][$id]);
    }

    public function listChanged(string $entityType, string $since, array $select = [], int $limit = 50): array
    {
        $items = array_values($this->store[$entityType] ?? []);
        $sinceTs = strtotime($since) ?: 0;

        $items = array_values(array_filter(
            $items,
            static fn (array $item): bool => (strtotime((string) ($item['DATE_MODIFY'] ?? '')) ?: 0) > $sinceTs
        ));

        usort(
            $items,
            static fn (array $a, array $b): int => strcmp((string) $a['DATE_MODIFY'], (string) $b['DATE_MODIFY'])
        );

        return array_slice($items, 0, $limit);
    }

    public function findByFields(string $entityType, array $criteria): ?array
    {
        foreach (($this->store[$entityType] ?? []) as $item) {
            $matches = true;

            foreach ($criteria as $field => $value) {
                if ((string) ($item[$field] ?? '') !== (string) $value) {
                    $matches = false;
                    break;
                }
            }

            if ($matches) {
                return $item;
            }
        }

        return null;
    }

    public function ping(): bool
    {
        return true;
    }

    public function matchesScope(string $entityType, array $entity): bool
    {
        return true;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function seed(string $entityType, string $id, array $fields): void
    {
        $this->store[$entityType][$id] = array_merge($fields, [
            'ID' => $id,
            'DATE_MODIFY' => $fields['DATE_MODIFY'] ?? $this->nextTimestamp(),
        ]);
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function dump(): array
    {
        return $this->store;
    }

    private function nextTimestamp(): string
    {
        $this->version++;

        return gmdate('Y-m-d\TH:i:s') . sprintf('.%06dZ', $this->version);
    }
}
