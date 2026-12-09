-- Схема для MySQL 8.0+. Используется, если DB_DSN начинается с mysql:.

CREATE TABLE IF NOT EXISTS events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    source VARCHAR(20) NOT NULL,
    event_key VARCHAR(191) NOT NULL,
    event_type VARCHAR(100) NOT NULL,
    entity_type VARCHAR(50) NULL,
    entity_id VARCHAR(100) NULL,
    payload LONGTEXT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'new',
    received_at VARCHAR(32) NOT NULL,
    processed_at VARCHAR(32) NULL,
    error TEXT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_events_key (event_key),
    KEY idx_events_status (status),
    KEY idx_events_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    queue VARCHAR(50) NOT NULL DEFAULT 'default',
    job_type VARCHAR(100) NOT NULL,
    payload LONGTEXT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    attempts INT NOT NULL DEFAULT 0,
    max_attempts INT NOT NULL DEFAULT 8,
    available_at VARCHAR(32) NOT NULL,
    reserved_at VARCHAR(32) NULL,
    finished_at VARCHAR(32) NULL,
    last_error TEXT NULL,
    created_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_jobs_queue (queue, status, available_at),
    KEY idx_jobs_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS entity_map (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entity_type VARCHAR(50) NOT NULL,
    b24_id VARCHAR(100) NULL,
    lastochka_id VARCHAR(100) NULL,
    b24_hash VARCHAR(64) NULL,
    lastochka_hash VARCHAR(64) NULL,
    last_direction VARCHAR(20) NULL,
    last_synced_at VARCHAR(32) NULL,
    created_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_map_b24 (entity_type, b24_id),
    UNIQUE KEY uniq_map_lastochka (entity_type, lastochka_id),
    KEY idx_map_b24 (entity_type, b24_id),
    KEY idx_map_lastochka (entity_type, lastochka_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cursors (
    name VARCHAR(191) NOT NULL,
    value LONGTEXT NOT NULL,
    updated_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS idempotency (
    `key` VARCHAR(191) NOT NULL,
    response LONGTEXT NOT NULL,
    created_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sync_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    correlation_id VARCHAR(64) NULL,
    direction VARCHAR(30) NOT NULL,
    entity_type VARCHAR(50) NOT NULL,
    b24_id VARCHAR(100) NULL,
    lastochka_id VARCHAR(100) NULL,
    action VARCHAR(50) NOT NULL,
    result VARCHAR(30) NOT NULL,
    message TEXT NULL,
    created_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_sync_log_created (created_at),
    KEY idx_sync_log_entity (entity_type, b24_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
