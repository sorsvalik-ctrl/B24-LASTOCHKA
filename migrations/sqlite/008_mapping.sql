-- Маппинг полей в БД.
--
-- config/mapping.php остаётся фолбэком: если таблицы пусты или база
-- недоступна, модуль работает по файлу. Источник правды после импорта —
-- БД; изменения из панели пишутся сюда.
--
-- Пути к полям храним как JSON-массив, чтобы не плодить таблицу
-- синонимов: порядок важен (первое найденное значение побеждает).
-- Для одиночного поля — массив из одного элемента.

CREATE TABLE IF NOT EXISTS mapping_entities (
    entity_type VARCHAR(50) NOT NULL PRIMARY KEY,
    b24_entity VARCHAR(100) NOT NULL,
    b24_id_field VARCHAR(100) NOT NULL,
    lastochka_resource VARCHAR(100) NOT NULL,
    lastochka_id_field VARCHAR(100) NOT NULL,
    match_b24 TEXT NOT NULL,
    match_lastochka TEXT NOT NULL,
    updated_at VARCHAR(32) NOT NULL
);

CREATE TABLE IF NOT EXISTS mapping_fields (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    entity_type VARCHAR(50) NOT NULL,
    canonical VARCHAR(100) NOT NULL,
    b24 TEXT NULL,
    lastochka TEXT NULL,
    transform TEXT NOT NULL,
    write_b24 INTEGER NOT NULL DEFAULT 1,
    write_lastochka INTEGER NOT NULL DEFAULT 1,
    write_null_b24 INTEGER NOT NULL DEFAULT 0,
    write_null_lastochka INTEGER NOT NULL DEFAULT 0,
    null_value_b24 TEXT NULL,
    null_value_lastochka TEXT NULL,
    position INTEGER NOT NULL DEFAULT 0,
    updated_at VARCHAR(32) NOT NULL,
    UNIQUE (entity_type, canonical)
);

CREATE INDEX IF NOT EXISTS idx_mapping_fields_entity ON mapping_fields (entity_type, position);

-- Карта статусов. kind: b24 (стадия B24 -> канонический),
-- lastochka (статус «Ласточки» -> канонический),
-- lastochka_write (канонический -> статус для записи обратно).
CREATE TABLE IF NOT EXISTS mapping_statuses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    kind VARCHAR(30) NOT NULL,
    source VARCHAR(100) NOT NULL,
    canonical VARCHAR(100) NOT NULL,
    position INTEGER NOT NULL DEFAULT 0,
    updated_at VARCHAR(32) NOT NULL,
    UNIQUE (kind, source)
);

CREATE INDEX IF NOT EXISTS idx_mapping_statuses_kind ON mapping_statuses (kind);
