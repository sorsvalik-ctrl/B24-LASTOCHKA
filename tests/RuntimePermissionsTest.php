<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Support\Logger;
use Firmova\LastochkaB24\Support\RuntimePermissions;

function runtimePermissionsTempBase(): string
{
    $path = sys_get_temp_dir() . '/lastochka-perm-' . bin2hex(random_bytes(6));

    if (!mkdir($path, 0777, true) && !is_dir($path)) {
        throw new RuntimeException('Не удалось создать временный каталог');
    }

    return $path;
}

function runtimePermissionsRemove(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }

        if ($item->isLink()) {
            @unlink($item->getPathname());
            continue;
        }

        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($path);
}

function runtimePermissionsMode(string $path): int
{
    clearstatcache(true, $path);
    $mode = @fileperms($path);

    if ($mode === false) {
        throw new RuntimeException("Не удалось получить права: {$path}");
    }

    return $mode & 0777;
}

test('Права: создаваемые runtime-каталоги имеют 0750', static function (): void {
    $oldUmask = umask(0);
    $base = runtimePermissionsTempBase();

    try {
        $logs = $base . '/var/logs';
        RuntimePermissions::ensureDirectory($logs);

        TestCase::assertSame(0750, runtimePermissionsMode($logs));
        TestCase::assertSame(0750, runtimePermissionsMode($base . '/var'));
        TestCase::assertTrue((runtimePermissionsMode($logs) & 0050) === 0050, 'Группа должна иметь r-x');
    } finally {
        umask($oldUmask);
        runtimePermissionsRemove($base);
    }
});

test('Права: существующий каталог с 0777 ограничивается до 0750', static function (): void {
    $base = runtimePermissionsTempBase();
    $dir = $base . '/var';

    try {
        mkdir($dir, 0777, true);
        chmod($dir, 0777);
        TestCase::assertSame(0777, runtimePermissionsMode($dir));

        RuntimePermissions::ensureDirectory($dir);

        TestCase::assertSame(0750, runtimePermissionsMode($dir));
    } finally {
        runtimePermissionsRemove($base);
    }
});

test('Права: создаваемый файл получает 0640, владелец не меняется', static function (): void {
    $oldUmask = umask(0);
    $base = runtimePermissionsTempBase();
    $file = $base . '/app.log';

    try {
        file_put_contents($file, 'x');
        TestCase::assertSame(0666, runtimePermissionsMode($file), 'umask 0 создаёт широкие права');

        $ownerBefore = fileowner($file);
        RuntimePermissions::restrictFile($file);

        TestCase::assertSame(0640, runtimePermissionsMode($file));
        TestCase::assertSame($ownerBefore, fileowner($file), 'Владелец не должен меняться');
    } finally {
        umask($oldUmask);
        runtimePermissionsRemove($base);
    }
});

test('Права: существующий файл с 0666 ограничивается до 0640', static function (): void {
    $base = runtimePermissionsTempBase();
    $file = $base . '/data.log';

    try {
        file_put_contents($file, 'x');
        chmod($file, 0666);

        RuntimePermissions::restrictFile($file);

        TestCase::assertSame(0640, runtimePermissionsMode($file));
    } finally {
        runtimePermissionsRemove($base);
    }
});

test('Права: более строгие права существующего файла не расширяются', static function (): void {
    $base = runtimePermissionsTempBase();
    $file = $base . '/private.log';

    try {
        file_put_contents($file, 'x');
        chmod($file, 0600);

        RuntimePermissions::restrictFile($file);

        TestCase::assertSame(0600, runtimePermissionsMode($file));
    } finally {
        runtimePermissionsRemove($base);
    }
});

test('Права: временный файл остаётся не шире 0640', static function (): void {
    $base = runtimePermissionsTempBase();
    $file = tempnam($base, 'tmp-');

    try {
        TestCase::assertNotNull($file);
        RuntimePermissions::restrictFile($file);
        $mode = runtimePermissionsMode($file);

        TestCase::assertSame(0, $mode & ~0640, 'Временный файл не должен быть шире 0640');
        TestCase::assertSame(0600, $mode & 0600, 'Владелец должен иметь rw');
    } finally {
        if (is_string($file) && is_file($file)) {
            @unlink($file);
        }

        runtimePermissionsRemove($base);
    }
});

test('Права: SQLite-файл и его служебные файлы ограничены', static function (): void {
    $oldUmask = umask(0);
    $base = runtimePermissionsTempBase();
    $path = $base . '/data.sqlite';

    try {
        $db = new Database('sqlite:' . $path);
        $db->execute('CREATE TABLE IF NOT EXISTS t (id INTEGER PRIMARY KEY, v TEXT)');
        $db->execute('INSERT INTO t (v) VALUES (:v)', ['v' => 'x']);

        foreach ([$path, $path . '-wal', $path . '-shm', $path . '-journal'] as $file) {
            if (!is_file($file)) {
                continue;
            }

            $mode = runtimePermissionsMode($file);
            TestCase::assertSame(0, $mode & ~0640, "Служебный файл SQLite шире 0640: {$file}");
            TestCase::assertSame(0600, $mode & 0600, "Нет owner rw: {$file}");
        }

        TestCase::assertSame(0640, runtimePermissionsMode($path));
    } finally {
        umask($oldUmask);
        runtimePermissionsRemove($base);
    }
});

test('Права: Logger создаёт каталог 0750 и файл 0640', static function (): void {
    $oldUmask = umask(0);
    $base = runtimePermissionsTempBase();
    $file = $base . '/logs/app.log';

    try {
        $logger = new Logger('test', $file, 'debug');
        $logger->info('permissions check', ['secret' => 'must-not-leak']);

        TestCase::assertSame(0750, runtimePermissionsMode(dirname($file)));
        TestCase::assertSame(0640, runtimePermissionsMode($file));

        $content = (string) file_get_contents($file);
        TestCase::assertFalse(str_contains($content, 'must-not-leak'), 'Секреты не должны попадать в лог');
    } finally {
        umask($oldUmask);
        runtimePermissionsRemove($base);
    }
});

test('Права: restrictTree исправляет существующие файлы и каталоги', static function (): void {
    $base = runtimePermissionsTempBase();
    $var = $base . '/var';
    $logs = $var . '/logs';
    $file = $logs . '/app.log';

    try {
        mkdir($logs, 0777, true);
        file_put_contents($file, 'x');
        chmod($var, 0777);
        chmod($logs, 0777);
        chmod($file, 0666);

        RuntimePermissions::restrictTree($var);

        TestCase::assertSame(0750, runtimePermissionsMode($var));
        TestCase::assertSame(0750, runtimePermissionsMode($logs));
        TestCase::assertSame(0640, runtimePermissionsMode($file));
    } finally {
        runtimePermissionsRemove($base);
    }
});

test('Права: restrictTree не переходит по символическим ссылкам', static function (): void {
    $base = runtimePermissionsTempBase();
    $var = $base . '/var';
    $outside = $base . '/outside.log';
    $link = $var . '/link.log';

    try {
        mkdir($var, 0750, true);
        file_put_contents($outside, 'x');
        chmod($outside, 0666);

        if (!@symlink($outside, $link)) {
            return;
        }

        RuntimePermissions::restrictTree($var);

        TestCase::assertSame(0666, runtimePermissionsMode($outside), 'Симлинк не должен менять внешний файл');
    } finally {
        runtimePermissionsRemove($base);
    }
});

test('Права: другой CLI-процесс читает runtime-файл в той же группе', static function (): void {
    if (!function_exists('posix_getegid')) {
        return;
    }

    $base = runtimePermissionsTempBase();
    $file = $base . '/logs/app.log';

    try {
        $logger = new Logger('test', $file, 'debug');
        $logger->info('worker-readable');

        $mode = runtimePermissionsMode($file);
        TestCase::assertSame(0040, $mode & 0040, 'Группа должна иметь r');
        TestCase::assertSame(posix_getegid(), posix_getgid(), 'Тест выполняется в одной группе');

        $command = [PHP_BINARY, '-r', 'echo file_get_contents($argv[1]);', $file];
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($command, $descriptors, $pipes);
        TestCase::assertTrue(is_resource($proc), 'Не удалось запустить дочерний процесс');

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        TestCase::assertSame(0, $code, 'Дочерний процесс завершился ошибкой: ' . $stderr);
        TestCase::assertStringContains('worker-readable', $stdout);
    } finally {
        runtimePermissionsRemove($base);
    }
});
