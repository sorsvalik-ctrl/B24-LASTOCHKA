<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage\Repository;

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Clock;

final class CursorRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $name): ?string
    {
        $row = $this->db->fetch('SELECT value FROM cursors WHERE name = :name', ['name' => $name]);

        return $row !== null ? (string) $row['value'] : null;
    }

    public function set(string $name, string $value): void
    {
        $existing = $this->db->fetch('SELECT name FROM cursors WHERE name = :name', ['name' => $name]);

        if ($existing === null) {
            $this->db->insert('cursors', [
                'name' => $name,
                'value' => $value,
                'updated_at' => Clock::now(),
            ]);

            return;
        }

        $this->db->execute(
            'UPDATE cursors SET value = :value, updated_at = :updated_at WHERE name = :name',
            ['value' => $value, 'updated_at' => Clock::now(), 'name' => $name]
        );
    }

    /**
     * @return array<string, array{value: string, updated_at: string}>
     */
    public function allWithUpdatedAt(): array
    {
        $rows = $this->db->fetchAll('SELECT name, value, updated_at FROM cursors ORDER BY name');
        $result = [];

        foreach ($rows as $row) {
            $result[(string) $row['name']] = [
                'value' => (string) $row['value'],
                'updated_at' => (string) $row['updated_at'],
            ];
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        $rows = $this->db->fetchAll('SELECT name, value FROM cursors ORDER BY name');
        $result = [];

        foreach ($rows as $row) {
            $result[(string) $row['name']] = (string) $row['value'];
        }

        return $result;
    }
}
