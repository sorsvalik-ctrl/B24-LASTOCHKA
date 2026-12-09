-- Атомарный inbox/outbox: событие и задача создаются в одной транзакции.
ALTER TABLE events ADD COLUMN queued_at VARCHAR(32) NULL;

ALTER TABLE jobs ADD COLUMN event_id BIGINT UNSIGNED NULL;
ALTER TABLE jobs ADD COLUMN dedupe_key VARCHAR(191) NULL;
ALTER TABLE jobs ADD COLUMN lease_token VARCHAR(64) NULL;

CREATE UNIQUE INDEX uniq_jobs_dedupe ON jobs (dedupe_key);
CREATE INDEX idx_jobs_event ON jobs (event_id);

ALTER TABLE entity_map ADD COLUMN last_source VARCHAR(20) NULL;

CREATE TABLE IF NOT EXISTS sync_locks (
    name VARCHAR(191) NOT NULL,
    owner VARCHAR(100) NOT NULL,
    expires_at VARCHAR(32) NOT NULL,
    acquired_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (name),
    KEY idx_sync_locks_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS conflict_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    correlation_id VARCHAR(64) NULL,
    entity_type VARCHAR(50) NOT NULL,
    b24_id VARCHAR(100) NULL,
    lastochka_id VARCHAR(100) NULL,
    field VARCHAR(100) NOT NULL,
    incoming_value TEXT NULL,
    existing_value TEXT NULL,
    winner VARCHAR(20) NOT NULL,
    reason VARCHAR(50) NOT NULL,
    source VARCHAR(20) NOT NULL,
    created_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_conflict_log_created (created_at),
    KEY idx_conflict_log_entity (entity_type, b24_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
