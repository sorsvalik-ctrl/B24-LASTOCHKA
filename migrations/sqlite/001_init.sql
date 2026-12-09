-- Схема для SQLite. Все временные метки — UTC ISO-8601 в VARCHAR(32),
-- чтобы их можно было сравнивать лексикографически.

CREATE TABLE IF NOT EXISTS events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source VARCHAR(20) NOT NULL,
    event_key VARCHAR(191) NOT NULL UNIQUE,
    event_type VARCHAR(100) NOT NULL,
    entity_type VARCHAR(50),
    entity_id VARCHAR(100),
    payload TEXT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'new',
    received_at VARCHAR(32) NOT NULL,
    processed_at VARCHAR(32),
    error TEXT
);

CREATE INDEX IF NOT EXISTS idx_events_status ON events (status);
CREATE INDEX IF NOT EXISTS idx_events_entity ON events (entity_type, entity_id);

CREATE TABLE IF NOT EXISTS jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    queue VARCHAR(50) NOT NULL DEFAULT 'default',
    job_type VARCHAR(100) NOT NULL,
    payload TEXT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 8,
    available_at VARCHAR(32) NOT NULL,
    reserved_at VARCHAR(32),
    finished_at VARCHAR(32),
    last_error TEXT,
    created_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_jobs_queue ON jobs (queue, status, available_at);
CREATE INDEX IF NOT EXISTS idx_jobs_status ON jobs (status);

CREATE TABLE IF NOT EXISTS entity_map (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    entity_type VARCHAR(50) NOT NULL,
    b24_id VARCHAR(100),
    lastochka_id VARCHAR(100),
    b24_hash VARCHAR(64),
    lastochka_hash VARCHAR(64),
    last_direction VARCHAR(20),
    last_synced_at VARCHAR(32),
    created_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL,
    UNIQUE (entity_type, b24_id),
    UNIQUE (entity_type, lastochka_id)
);

CREATE INDEX IF NOT EXISTS idx_map_b24 ON entity_map (entity_type, b24_id);
CREATE INDEX IF NOT EXISTS idx_map_lastochka ON entity_map (entity_type, lastochka_id);

CREATE TABLE IF NOT EXISTS cursors (
    name VARCHAR(191) NOT NULL PRIMARY KEY,
    value TEXT NOT NULL,
    updated_at VARCHAR(32) NOT NULL
);

CREATE TABLE IF NOT EXISTS idempotency (
    key VARCHAR(191) NOT NULL PRIMARY KEY,
    response TEXT NOT NULL,
    created_at VARCHAR(32) NOT NULL
);

CREATE TABLE IF NOT EXISTS sync_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    correlation_id VARCHAR(64),
    direction VARCHAR(30) NOT NULL,
    entity_type VARCHAR(50) NOT NULL,
    b24_id VARCHAR(100),
    lastochka_id VARCHAR(100),
    action VARCHAR(50) NOT NULL,
    result VARCHAR(30) NOT NULL,
    message TEXT,
    created_at VARCHAR(32) NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_sync_log_created ON sync_log (created_at);
CREATE INDEX IF NOT EXISTS idx_sync_log_entity ON sync_log (entity_type, b24_id);
