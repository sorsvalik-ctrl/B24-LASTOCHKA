<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Lastochka;

/**
 * In-memory реализация API «Ласточки» для тестов и локальной разработки.
 * Позволяет прогнать весь сценарий обмена до появления реального API.
 */
final class MockApiClient implements ClientInterface
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $store = [];

    /** @var array<string, int> */
    private array $sequences = [];

    /** @var list<array<string, mixed>> */
    private array $calls = [];

    private int $version = 0;

    public function ping(): bool
    {
        return true;
    }

    public function list(string $resource, array $query = []): array
    {
        $this->calls[] = ['method' => 'list', 'resource' => $resource, 'query' => $query];

        $items = array_values($this->store[$resource] ?? []);
        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['updated_at'], (string) $b['updated_at']));

        if (isset($query['updated_since'])) {
            $since = (string) $query['updated_since'];
            $items = array_values(array_filter($items, static fn (array $item): bool => (string) $item['updated_at'] > $since));
        }

        $limit = isset($query['limit']) ? max(1, (int) $query['limit']) : 100;
        $items = array_slice($items, 0, $limit);

        return ['items' => $items, 'next' => null];
    }

    public function get(string $resource, string $id): array
    {
        $this->calls[] = ['method' => 'get', 'resource' => $resource, 'id' => $id];

        if (!isset($this->store[$resource][$id])) {
            throw new ApiException("Не найдено: {$resource}/{$id}", 404, 'NOT_FOUND');
        }

        return $this->store[$resource][$id];
    }

    public function create(string $resource, array $data, ?string $idempotencyKey = null): array
    {
        $this->calls[] = [
            'method' => 'create',
            'resource' => $resource,
            'data' => $data,
            'idempotency_key' => $idempotencyKey,
        ];

        $this->sequences[$resource] = ($this->sequences[$resource] ?? 0) + 1;
        $id = 'LO-' . strtoupper(substr($resource, 0, 3)) . '-' . $this->sequences[$resource];
        $now = $this->nextTimestamp();

        $entity = array_merge($data, [
            'id' => $id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->store[$resource][$id] = $entity;

        return $entity;
    }

    public function update(string $resource, string $id, array $data, ?string $idempotencyKey = null): array
    {
        $this->calls[] = [
            'method' => 'update',
            'resource' => $resource,
            'id' => $id,
            'data' => $data,
            'idempotency_key' => $idempotencyKey,
        ];

        if (!isset($this->store[$resource][$id])) {
            throw new ApiException("Не найдено: {$resource}/{$id}", 404, 'NOT_FOUND');
        }

        $entity = array_merge($this->store[$resource][$id], $data, [
            'id' => $id,
            'updated_at' => $this->nextTimestamp(),
        ]);

        $this->store[$resource][$id] = $entity;

        return $entity;
    }

    public function delete(string $resource, string $id): void
    {
        $this->calls[] = ['method' => 'delete', 'resource' => $resource, 'id' => $id];
        unset($this->store[$resource][$id]);
    }

    public function changes(string $resource, ?string $cursor = null, int $limit = 100): array
    {
        $this->calls[] = ['method' => 'changes', 'resource' => $resource, 'cursor' => $cursor, 'limit' => $limit];

        $items = array_values($this->store[$resource] ?? []);
        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['updated_at'], (string) $b['updated_at']));

        if ($cursor !== null && $cursor !== '') {
            $items = array_values(array_filter($items, static fn (array $item): bool => (string) $item['updated_at'] > $cursor));
        }

        $items = array_slice($items, 0, $limit);
        $next = $items !== [] ? (string) end($items)['updated_at'] : $cursor;

        return ['items' => $items, 'next' => $next];
    }

    /**
     * @param array<string, mixed> $entity
     * @return array<string, mixed>
     */
    public function seed(string $resource, array $entity): array
    {
        $id = (string) ($entity['id'] ?? '');
        if ($id === '') {
            $id = $this->create($resource, $entity)['id'];
            return $this->store[$resource][$id];
        }

        $now = $this->nextTimestamp();
        $entity['created_at'] = $entity['created_at'] ?? $now;
        $entity['updated_at'] = $entity['updated_at'] ?? $now;
        $this->store[$resource][$id] = $entity;

        return $entity;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function calls(): array
    {
        return $this->calls;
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
