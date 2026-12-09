-- Общий rate limiter для всех процессов интеграции.
CREATE TABLE IF NOT EXISTS rate_limits (
    name VARCHAR(64) NOT NULL,
    next_at_ms BIGINT NOT NULL,
    updated_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
