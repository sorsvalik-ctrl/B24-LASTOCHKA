<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;

final class SyncLogRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function add(
        ?string $correlationId,
        string $direction,
        string $entityType,
        ?string $b24Id,
        ?string $lastochkaId,
        string $action,
        string $result,
        ?string $message = null
    ): void {
        $this->db->insert('sync_log', [
            'correlation_id' => $correlationId,
            'direction' => $direction,
            'entity_type' => $entityType,
            'b24_id' => $b24Id,
            'lastochka_id' => $lastochkaId,
            'action' => $action,
            'result' => $result,
            'message' => $message !== null ? mb_substr($message, 0, 4000) : null,
            'created_at' => Clock::now(),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 50): array
    {
        return $this->db->fetchAll('SELECT * FROM sync_log ORDER BY id DESC LIMIT ' . max(1, $limit));
    }
}
