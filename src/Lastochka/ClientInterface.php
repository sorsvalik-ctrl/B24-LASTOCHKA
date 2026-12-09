<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Lastochka;

interface ClientInterface
{
    public function ping(): bool;

    /**
     * @param array<string, scalar|null> $query
     * @return array{items: list<array<string, mixed>>, next: ?string}
     */
    public function list(string $resource, array $query = []): array;

    /**
     * @return array<string, mixed>
     */
    public function get(string $resource, string $id): array;

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(string $resource, array $data, ?string $idempotencyKey = null): array;

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function update(string $resource, string $id, array $data, ?string $idempotencyKey = null): array;

    public function delete(string $resource, string $id): void;

    /**
     * @return array{items: list<array<string, mixed>>, next: ?string}
     */
    public function changes(string $resource, ?string $cursor = null, int $limit = 100): array;
}
