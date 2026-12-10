<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Storage;

use Firmova\LastochkaB24\Support\RuntimePermissions;
use PDO;
use PDOStatement;

final class Database
{
    private PDO $pdo;
    private string $driver;

    public function __construct(
        private readonly string $dsn,
        private readonly ?string $username = null,
        private readonly ?string $password = null
    ) {
        $this->pdo = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($this->driver === 'sqlite') {
            $path = $this->sqliteFilePath();

            if ($path !== null) {
                // PDO мог создать файл с правами из umask. Ограничиваем до
                // 0640 до включения WAL, чтобы и -wal/-shm наследовали
                // безопасный режим.
                RuntimePermissions::restrictSqliteDatabase($path);
            }

            $this->pdo->exec('PRAGMA journal_mode = WAL');
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->pdo->exec('PRAGMA synchronous = NORMAL');

            if ($path !== null) {
                RuntimePermissions::restrictSqliteDatabase($path);
            }
        }
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function dsn(): string
    {
        return $this->dsn;
    }

    /**
     * Новое подключение к той же БД. Нужно после pcntl_fork: дочерний
     * процесс не должен использовать PDO-соединение родителя.
     */
    public function reconnect(): self
    {
        return new self($this->dsn, $this->username, $this->password);
    }

    /**
     * @param array<string, scalar|null> $params
     */
    public function execute(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    /**
     * @param array<string, scalar|null> $params
     * @return array<string, mixed>|null
     */
    public function fetch(string $sql, array $params = []): ?array
    {
        $row = $this->execute($sql, $params)->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, scalar|null> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->execute($sql, $params)->fetchAll();

        return $rows;
    }

    /**
     * @param array<string, scalar|null> $data
     */
    public function insert(string $table, array $data): int
    {
        $columns = array_keys($data);
        $placeholders = array_map(static fn (string $column): string => ':' . $column, $columns);

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $columns),
            implode(', ', $placeholders)
        );

        $this->execute($sql, $data);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $this->pdo->beginTransaction();

        try {
            $result = $callback();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    public function insertIgnorePrefix(): string
    {
        return $this->driver === 'mysql' ? 'INSERT IGNORE' : 'INSERT';
    }

    public function conflictSuffix(string $columns): string
    {
        return $this->driver === 'mysql' ? '' : " ON CONFLICT({$columns}) DO NOTHING";
    }

    /**
     * Путь к файлу SQLite. Для :memory: и URI-DSN возвращает null: менять
     * права там нечего или нельзя однозначно определить путь.
     */
    private function sqliteFilePath(): ?string
    {
        if (!str_starts_with($this->dsn, 'sqlite:')) {
            return null;
        }

        $path = substr($this->dsn, strlen('sqlite:'));

        if ($path === '' || $path === ':memory:' || str_starts_with($path, 'file:')) {
            return null;
        }

        return $path;
    }
}
