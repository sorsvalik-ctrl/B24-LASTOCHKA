-- Панель администратора: аудит действий оператора и снимки метрик.
--
-- admin_audit — каждое действие из панели (retry, DLQ, release lock) с
-- результатом. Нужен, чтобы разбирать «кто и когда отпустил задачу» и
-- отвечать на вопросы при передаче доступа специалистам «Ласточки».
--
-- metrics_snapshots — компактные снимки агрегатов раз в несколько минут.
-- Графиков в первой версии нет, но история собирается заранее, чтобы к
-- моменту появления графиков не начинать с нуля.

CREATE TABLE IF NOT EXISTS admin_audit (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    actor VARCHAR(100) NOT NULL,
    role VARCHAR(30) NOT NULL,
    action VARCHAR(100) NOT NULL,
    target VARCHAR(191),
    result VARCHAR(30) NOT NULL,
    message TEXT,
    ip VARCHAR(64),
    created_at VARCHAR(32) NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_admin_audit_created ON admin_audit (created_at);
CREATE INDEX IF NOT EXISTS idx_admin_audit_actor ON admin_audit (actor);

CREATE TABLE IF NOT EXISTS metrics_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    captured_at VARCHAR(32) NOT NULL,
    jobs_pending INTEGER NOT NULL DEFAULT 0,
    jobs_running INTEGER NOT NULL DEFAULT 0,
    jobs_done INTEGER NOT NULL DEFAULT 0,
    jobs_dead INTEGER NOT NULL DEFAULT 0,
    jobs_stuck_running INTEGER NOT NULL DEFAULT 0,
    oldest_pending_age_seconds INTEGER NULL,
    events_new INTEGER NOT NULL DEFAULT 0,
    events_queued INTEGER NOT NULL DEFAULT 0,
    events_processed INTEGER NOT NULL DEFAULT 0,
    events_skipped INTEGER NOT NULL DEFAULT 0,
    events_failed INTEGER NOT NULL DEFAULT 0,
    events_without_jobs INTEGER NOT NULL DEFAULT 0,
    conflicts INTEGER NOT NULL DEFAULT 0,
    sync_errors INTEGER NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS idx_metrics_snapshots_at ON metrics_snapshots (captured_at);
