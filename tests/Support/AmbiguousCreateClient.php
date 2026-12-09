<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Tests\Support;

use Firmova\LastochkaB24\Lastochka\ApiException;
use Firmova\LastochkaB24\Lastochka\ClientInterface;
use Firmova\LastochkaB24\Lastochka\MockApiClient;

/**
 * Клиент «Ласточки», который имитирует потерю ответа на CREATE:
 * сущность может быть создана, но клиент получает таймаут.
 */
final class AmbiguousCreateClient implements ClientInterface
{
    public function __construct(
        private readonly MockApiClient $inner,
        private int $ambiguousCreates = 1,
        private readonly bool $storeBeforeThrow = true
    ) {
    }

    public function ping(): bool
    {
        return $this->inner->ping();
    }

    public function list(string $resource, array $query = []): array
    {
        return $this->inner->list($resource, $query);
    }

    public function get(string $resource, string $id): array
    {
        return $this->inner->get($resource, $id);
    }

    public function create(string $resource, array $data, ?string $idempotencyKey = null): array
    {
        if ($this->ambiguousCreates > 0) {
            $this->ambiguousCreates--;

            if ($this->storeBeforeThrow) {
                $this->inner->create($resource, $data, $idempotencyKey);
            }

            throw new ApiException('Таймаут CREATE', 0, 'TIMEOUT', '', true);
        }

        return $this->inner->create($resource, $data, $idempotencyKey);
    }

    public function update(string $resource, string $id, array $data, ?string $idempotencyKey = null): array
    {
        return $this->inner->update($resource, $id, $data, $idempotencyKey);
    }

    public function delete(string $resource, string $id): void
    {
        $this->inner->delete($resource, $id);
    }

    public function changes(string $resource, ?string $cursor = null, int $limit = 100): array
    {
        return $this->inner->changes($resource, $cursor, $limit);
    }

    public function dump(): array
    {
        return $this->inner->dump();
    }

    public function calls(): array
    {
        return $this->inner->calls();
    }
}
