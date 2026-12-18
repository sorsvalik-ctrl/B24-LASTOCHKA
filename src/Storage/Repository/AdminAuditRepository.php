<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;

/**
 * Журнал действий оператора из панели администратора.
 * Пишется на каждое действие: кто, что, над чем, с каким результатом.
 */
final class AdminAuditRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function add(
        string $actor,
        string $role,
        string $action,
        ?string $target,
        string $result,
        ?string $message = null,
        ?string $ip = null
    ): int {
        return $this->db->insert('admin_audit', [
            'actor' => mb_substr($actor, 0, 100),
            'role' => mb_substr($role, 0, 30),
            'action' => mb_substr($action, 0, 100),
            'target' => $target !== null ? mb_substr($target, 0, 191) : null,
            'result' => mb_substr($result, 0, 30),
            'message' => $message !== null ? mb_substr($message, 0, 4000) : null,
            'ip' => $ip !== null ? mb_substr($ip, 0, 64) : null,
            'created_at' => Clock::now(),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 50): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM admin_audit ORDER BY id DESC LIMIT ' . max(1, $limit)
        );
    }
}
