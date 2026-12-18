-- Маппинг полей в БД. См. комментарии в migrations/sqlite/008_mapping.sql.
--
-- JSON-поля храним как LONGTEXT: MySQL 5.7 с JSON тоже подошёл бы,
-- но текстовый тип не навязывает схему и одинаков с SQLite.

CREATE TABLE IF NOT EXISTS mapping_entities (
    entity_type VARCHAR(50) NOT NULL,
    b24_entity VARCHAR(100) NOT NULL,
    b24_id_field VARCHAR(100) NOT NULL,
    lastochka_resource VARCHAR(100) NOT NULL,
    lastochka_id_field VARCHAR(100) NOT NULL,
    match_b24 TEXT NOT NULL,
    match_lastochka TEXT NOT NULL,
    updated_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (entity_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mapping_fields (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entity_type VARCHAR(50) NOT NULL,
    canonical VARCHAR(100) NOT NULL,
    b24 TEXT NULL,
    lastochka TEXT NULL,
    transform TEXT NOT NULL,
    write_b24 TINYINT(1) NOT NULL DEFAULT 1,
    write_lastochka TINYINT(1) NOT NULL DEFAULT 1,
    write_null_b24 TINYINT(1) NOT NULL DEFAULT 0,
    write_null_lastochka TINYINT(1) NOT NULL DEFAULT 0,
    null_value_b24 TEXT NULL,
    null_value_lastochka TEXT NULL,
    position INT NOT NULL DEFAULT 0,
    updated_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_mapping_field (entity_type, canonical),
    KEY idx_mapping_fields_entity (entity_type, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mapping_statuses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind VARCHAR(30) NOT NULL,
    source VARCHAR(100) NOT NULL,
    canonical VARCHAR(100) NOT NULL,
    position INT NOT NULL DEFAULT 0,
    updated_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_mapping_status (kind, source),
    KEY idx_mapping_statuses_kind (kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
