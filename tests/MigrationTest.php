<?php

declare(strict_types=1);

use Firmova\LastochkaB24\Storage\Database;
use Firmova\LastochkaB24\Storage\Migrator;

test('Миграции: обновление существующей SQLite-базы до 008', static function (): void {
    $path = sys_get_temp_dir() . '/lastochka-migrate-' . bin2hex(random_bytes(6)) . '.sqlite';
    $dir = sys_get_temp_dir() . '/lastochka-migrations-' . bin2hex(random_bytes(6));
    mkdir($dir, 0775, true);

    $source = APP_ROOT . '/migrations/sqlite';
    $files = glob($source . '/*.sql') ?: [];
    sort($files);

    foreach ($files as $file) {
        if (preg_match('/(005|006|007|008)_/', basename($file)) === 1) {
            continue;
        }

        copy($file, $dir . '/' . basename($file));
    }

    $db = new Database('sqlite:' . $path);
    $migrator = new Migrator($db);

    $first = $migrator->migrate($dir);
    TestCase::assertCount(4, $first);

    // Добавляем новые миграции и применяем поверх существующей базы.
    copy($source . '/005_inbox_outbox_and_fencing.sql', $dir . '/005_inbox_outbox_and_fencing.sql');
    copy($source . '/006_lastochka_event_at.sql', $dir . '/006_lastochka_event_at.sql');
    copy($source . '/007_admin.sql', $dir . '/007_admin.sql');
    copy($source . '/008_mapping.sql', $dir . '/008_mapping.sql');
    $second = $migrator->migrate($dir);
    TestCase::assertSame(['005_inbox_outbox_and_fencing', '006_lastochka_event_at', '007_admin', '008_mapping'], $second);

    $jobColumns = array_column($db->fetchAll('PRAGMA table_info(jobs)'), 'name');
    TestCase::assertTrue(in_array('event_id', $jobColumns, true));
    TestCase::assertTrue(in_array('dedupe_key', $jobColumns, true));
    TestCase::assertTrue(in_array('lease_token', $jobColumns, true));

    $eventColumns = array_column($db->fetchAll('PRAGMA table_info(events)'), 'name');
    TestCase::assertTrue(in_array('queued_at', $eventColumns, true));

    $mapColumns = array_column($db->fetchAll('PRAGMA table_info(entity_map)'), 'name');
    TestCase::assertTrue(in_array('lastochka_event_at', $mapColumns, true));

    $tables = array_column(
        $db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name"),
        'name'
    );
    TestCase::assertTrue(in_array('sync_locks', $tables, true));
    TestCase::assertTrue(in_array('conflict_log', $tables, true));
    TestCase::assertTrue(in_array('admin_audit', $tables, true));
    TestCase::assertTrue(in_array('metrics_snapshots', $tables, true));
    TestCase::assertTrue(in_array('mapping_fields', $tables, true));
    TestCase::assertTrue(in_array('mapping_entities', $tables, true));
    TestCase::assertTrue(in_array('mapping_statuses', $tables, true));

    // Повторный запуск ничего не применяет.
    TestCase::assertSame([], $migrator->migrate($dir));

    @unlink($path);
    @unlink($path . '-wal');
    @unlink($path . '-shm');

    foreach (glob($dir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);
});

test('Миграции: для MySQL есть парная миграция 005', static function (): void {
    $sql = (string) file_get_contents(APP_ROOT . '/migrations/mysql/005_inbox_outbox_and_fencing.sql');

    TestCase::assertStringContains('dedupe_key', $sql);
    TestCase::assertStringContains('lease_token', $sql);
    TestCase::assertStringContains('sync_locks', $sql);
    TestCase::assertStringContains('conflict_log', $sql);
});

test('Миграции: для MySQL есть парная миграция 006', static function (): void {
    $sql = (string) file_get_contents(APP_ROOT . '/migrations/mysql/006_lastochka_event_at.sql');

    TestCase::assertStringContains('lastochka_event_at', $sql);
});

test('Миграции: для MySQL есть парная миграция 007', static function (): void {
    $sql = (string) file_get_contents(APP_ROOT . '/migrations/mysql/007_admin.sql');

    TestCase::assertStringContains('admin_audit', $sql);
    TestCase::assertStringContains('metrics_snapshots', $sql);
    TestCase::assertStringContains('ENGINE=InnoDB', $sql);
});

test('Миграции: для MySQL есть парная миграция 008', static function (): void {
    $sql = (string) file_get_contents(APP_ROOT . '/migrations/mysql/008_mapping.sql');

    TestCase::assertStringContains('mapping_fields', $sql);
    TestCase::assertStringContains('mapping_statuses', $sql);
    TestCase::assertStringContains('ENGINE=InnoDB', $sql);
});
