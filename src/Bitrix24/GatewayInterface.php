<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Bitrix24;

interface GatewayInterface
{
    /**
     * @return array<string, mixed>|null null, если сущность не найдена
     */
    public function fetch(string $entityType, string $id): ?array;

    /**
     * @param array<string, mixed> $fields
     */
    public function create(string $entityType, array $fields): string;

    /**
     * @param array<string, mixed> $fields
     */
    public function update(string $entityType, string $id, array $fields): void;

    public function delete(string $entityType, string $id): void;

    /**
     * @param list<string> $select
     * @return list<array<string, mixed>>
     */
    public function listChanged(
        string $entityType,
        string $since,
        array $select = [],
        int $limit = 50,
        ?string $afterId = null
    ): array;

    /**
     * Поиск по точному совпадению полей (для первичного сопоставления).
     *
     * @param array<string, scalar|null> $criteria
     * @return array<string, mixed>|null
     */
    public function findByFields(string $entityType, array $criteria): ?array;

    public function ping(): bool;

    /**
     * Проверяет, относится ли сущность к нашей области синхронизации
     * (например, к отдельной воронке сделок).
     *
     * @param array<string, mixed> $entity
     */
    public function matchesScope(string $entityType, array $entity): bool;
}
