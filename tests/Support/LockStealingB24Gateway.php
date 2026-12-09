<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Tests\Support;

use Firmova\LastochkaB24\Bitrix24\GatewayInterface;

/**
 * B24 gateway, который перед возвратом данных вызывает тестовый callback.
 * Нужен, чтобы детерминированно имитировать «долгий» внешний вызов и потерю
 * entity lock другим процессом.
 */
final class LockStealingB24Gateway implements GatewayInterface
{
    /** @var callable(): void */
    private $onFetch;

    /** @var callable(): void|null */
    private $onUpdate;

    public function __construct(
        private readonly FakeB24Gateway $inner,
        callable $onFetch,
        ?callable $onUpdate = null
    ) {
        $this->onFetch = $onFetch;
        $this->onUpdate = $onUpdate;
    }

    public function fetch(string $entityType, string $id): ?array
    {
        ($this->onFetch)();

        return $this->inner->fetch($entityType, $id);
    }

    public function create(string $entityType, array $fields): string
    {
        return $this->inner->create($entityType, $fields);
    }

    public function update(string $entityType, string $id, array $fields): void
    {
        $this->inner->update($entityType, $id, $fields);

        if ($this->onUpdate !== null) {
            ($this->onUpdate)();
        }
    }

    public function delete(string $entityType, string $id): void
    {
        $this->inner->delete($entityType, $id);
    }

    public function listChanged(
        string $entityType,
        string $since,
        array $select = [],
        int $limit = 50,
        ?string $afterId = null
    ): array {
        return $this->inner->listChanged($entityType, $since, $select, $limit, $afterId);
    }

    public function findByFields(string $entityType, array $criteria): ?array
    {
        return $this->inner->findByFields($entityType, $criteria);
    }

    public function ping(): bool
    {
        return $this->inner->ping();
    }

    public function matchesScope(string $entityType, array $entity): bool
    {
        return $this->inner->matchesScope($entityType, $entity);
    }

    public function seed(string $entityType, string $id, array $fields): void
    {
        $this->inner->seed($entityType, $id, $fields);
    }
}
