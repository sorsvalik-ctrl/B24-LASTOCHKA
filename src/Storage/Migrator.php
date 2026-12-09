<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage;

use Firmova\LastochkaB24\Support\Clock;

final class Migrator
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return list<string> применённые версии
     */
    public function migrate(string $directory): array
    {
        $this->ensureMigrationsTable();

        $files = glob(rtrim($directory, '/') . '/*.sql') ?: [];
        sort($files);

        $applied = [];
        $known = $this->appliedVersions();

        foreach ($files as $file) {
            $version = basename($file, '.sql');

            if (in_array($version, $known, true)) {
                continue;
            }

            $sql = (string) file_get_contents($file);

            $this->db->transaction(function () use ($sql): void {
                foreach ($this->splitStatements($sql) as $statement) {
                    $this->db->pdo()->exec($statement);
                }
            });

            $this->db->insert('schema_migrations', [
                'version' => $version,
                'applied_at' => Clock::now(),
            ]);

            $applied[] = $version;
        }

        return $applied;
    }

    private function ensureMigrationsTable(): void
    {
        $this->db->pdo()->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(191) NOT NULL PRIMARY KEY,
                applied_at VARCHAR(32) NOT NULL
            )'
        );
    }

    /**
     * @return list<string>
     */
    private function appliedVersions(): array
    {
        $rows = $this->db->fetchAll('SELECT version FROM schema_migrations');
        $versions = array_map(static fn (array $row): string => (string) $row['version'], $rows);

        return array_values($versions);
    }

    /**
     * @return list<string>
     */
    private function splitStatements(string $sql): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $sql) ?: [];
        $filtered = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }
            $filtered[] = $line;
        }

        $statements = [];
        foreach (explode(';', implode("\n", $filtered)) as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $statements[] = $statement;
            }
        }

        return $statements;
    }
}
