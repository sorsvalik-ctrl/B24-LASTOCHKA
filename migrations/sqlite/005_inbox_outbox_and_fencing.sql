-- Атомарный inbox/outbox: событие и задача создаются в одной транзакции.
-- event_id связывает задачу с событием, dedupe_key не даёт создать вторую
-- задачу для той же доставки, lease_token защищает от «старых» воркеров.
ALTER TABLE events ADD COLUMN queued_at VARCHAR(32) NULL;

ALTER TABLE jobs ADD COLUMN event_id INTEGER NULL;
ALTER TABLE jobs ADD COLUMN dedupe_key VARCHAR(191) NULL;
ALTER TABLE jobs ADD COLUMN lease_token VARCHAR(64) NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uniq_jobs_dedupe ON jobs (dedupe_key);
CREATE INDEX IF NOT EXISTS idx_jobs_event ON jobs (event_id);

ALTER TABLE entity_map ADD COLUMN last_source VARCHAR(20) NULL;

CREATE TABLE IF NOT EXISTS sync_locks (
    name VARCHAR(191) NOT NULL PRIMARY KEY,
    owner VARCHAR(100) NOT NULL,
    expires_at VARCHAR(32) NOT NULL,
    acquired_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_sync_locks_expires ON sync_locks (expires_at);

CREATE TABLE IF NOT EXISTS conflict_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    correlation_id VARCHAR(64),
    entity_type VARCHAR(50) NOT NULL,
    b24_id VARCHAR(100),
    lastochka_id VARCHAR(100),
    field VARCHAR(100) NOT NULL,
    incoming_value TEXT,
    existing_value TEXT,
    winner VARCHAR(20) NOT NULL,
    reason VARCHAR(50) NOT NULL,
    source VARCHAR(20) NOT NULL,
    created_at VARCHAR(32) NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_conflict_log_created ON conflict_log (created_at);
CREATE INDEX IF NOT EXISTS idx_conflict_log_entity ON conflict_log (entity_type, b24_id);
