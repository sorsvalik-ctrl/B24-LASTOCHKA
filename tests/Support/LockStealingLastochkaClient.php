<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Tests\Support;

use Firmova\LastochkaB24\Lastochka\ClientInterface;
use Firmova\LastochkaB24\Lastochka\MockApiClient;

/**
 * Клиент «Ласточки», который после успешного update вызывает тестовый
 * callback. Нужен, чтобы детерминированно потерять entity lock уже после
 * внешней мутации и проверить, что следующая мутация не выполняется.
 */
final class LockStealingLastochkaClient implements ClientInterface
{
    /** @var callable(): void */
    private $onUpdate;

    public function __construct(
        private readonly MockApiClient $inner,
        callable $onUpdate
    ) {
        $this->onUpdate = $onUpdate;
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
        return $this->inner->create($resource, $data, $idempotencyKey);
    }

    public function update(string $resource, string $id, array $data, ?string $idempotencyKey = null): array
    {
        $result = $this->inner->update($resource, $id, $data, $idempotencyKey);
        ($this->onUpdate)();

        return $result;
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
}
