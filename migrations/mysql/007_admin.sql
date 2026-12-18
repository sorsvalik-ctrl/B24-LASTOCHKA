-- Панель администратора: аудит действий оператора и снимки метрик.
-- См. комментарий в migrations/sqlite/007_admin.sql.

CREATE TABLE IF NOT EXISTS admin_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor VARCHAR(100) NOT NULL,
    role VARCHAR(30) NOT NULL,
    action VARCHAR(100) NOT NULL,
    target VARCHAR(191) NULL,
    result VARCHAR(30) NOT NULL,
    message TEXT NULL,
    ip VARCHAR(64) NULL,
    created_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_admin_audit_created (created_at),
    KEY idx_admin_audit_actor (actor)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS metrics_snapshots (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    captured_at VARCHAR(32) NOT NULL,
    jobs_pending INT NOT NULL DEFAULT 0,
    jobs_running INT NOT NULL DEFAULT 0,
    jobs_done INT NOT NULL DEFAULT 0,
    jobs_dead INT NOT NULL DEFAULT 0,
    jobs_stuck_running INT NOT NULL DEFAULT 0,
    oldest_pending_age_seconds INT NULL,
    events_new INT NOT NULL DEFAULT 0,
    events_queued INT NOT NULL DEFAULT 0,
    events_processed INT NOT NULL DEFAULT 0,
    events_skipped INT NOT NULL DEFAULT 0,
    events_failed INT NOT NULL DEFAULT 0,
    events_without_jobs INT NOT NULL DEFAULT 0,
    conflicts INT NOT NULL DEFAULT 0,
    sync_errors INT NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_metrics_snapshots_at (captured_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
