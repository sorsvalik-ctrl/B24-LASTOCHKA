<?php

declare(strict_types=1);

namespace Firmova\LastochkaB24\Support;

/**
 * Безопасные права runtime-каталогов и файлов.
 *
 * Каталоги: 0750, файлы: 0640. Более строгие существующие права не
 * расширяются. Владелец файлов не меняется. Группа должна быть общей для
 * PHP-FPM, CLI и Worker; это настраивается администратором, а не кодом.
 *
 * umask не считается гарантией: после создания/записи права явно
 * ограничиваются. Символические ссылки при рекурсивной проверке
 * пропускаются, чтобы не менять права за пределами runtime-каталога.
 */
final class RuntimePermissions
{
    public const DIRECTORY_MODE = 0750;
    public const FILE_MODE = 0640;

    public static function ensureDirectory(string $path): void
    {
        if (!is_dir($path)) {
            if (!@mkdir($path, self::DIRECTORY_MODE, true) && !is_dir($path)) {
                throw new \RuntimeException("Не удалось создать каталог: {$path}");
            }
        }

        self::restrictDirectory($path);
    }

    public static function restrictDirectory(string $path): void
    {
        $mode = self::mode($path);

        if ($mode === null) {
            return;
        }

        // Любые биты вне 0750 (group write, доступ для остальных)
        // снимаем. Более строгие права, например 0700, не расширяем.
        if (($mode & ~self::DIRECTORY_MODE) !== 0) {
            @chmod($path, self::DIRECTORY_MODE);
        }
    }

    public static function restrictFile(string $path): void
    {
        $mode = self::mode($path);

        if ($mode === null) {
            return;
        }

        // Любые биты вне 0640 (group write, доступ для остальных, execute)
        // снимаем. Более строгие права, например 0600, не расширяем.
        if (($mode & ~self::FILE_MODE) !== 0) {
            @chmod($path, self::FILE_MODE);
        }
    }

    /**
     * SQLite создаёт рядом с основной БД файлы -wal/-shm/-journal.
     * Ограничиваем и их, если они уже существуют.
     */
    public static function restrictSqliteDatabase(string $path): void
    {
        self::restrictFile($path);

        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            self::restrictFile($path . $suffix);
        }
    }

    /**
     * Рекурсивно ограничивает права внутри runtime-каталога, не меняя
     * владельца и не переходя по символическим ссылкам.
     */
    public static function restrictTree(string $root): void
    {
        if (!is_dir($root) || is_link($root)) {
            return;
        }

        self::restrictDirectory($root);

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo || $item->isLink()) {
                continue;
            }

            if ($item->isDir()) {
                self::restrictDirectory($item->getPathname());
            } elseif ($item->isFile()) {
                self::restrictFile($item->getPathname());
            }
        }
    }

    public static function mode(string $path): ?int
    {
        $stat = @stat($path);

        if ($stat === false) {
            return null;
        }

        return $stat['mode'] & 07777;
    }
}
