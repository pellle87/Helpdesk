-- ============================================================
-- Helpdesk 0.94: Påminnelser om gemensamma kalenderhändelser
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE calendar_events
    ADD COLUMN IF NOT EXISTS notify_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS notify_mail TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS notified_at DATETIME NULL;

ALTER TABLE calendar_events ADD KEY IF NOT EXISTS idx_calendar_events_notify (notify_at, notified_at);

-- Notiser kan nu gälla en kalenderhändelse i stället för ett ärende
ALTER TABLE notifications
    MODIFY ticket_id INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS event_id INT UNSIGNED NULL AFTER schedule_id;

ALTER TABLE notifications DROP FOREIGN KEY IF EXISTS fk_notif_event;
ALTER TABLE notifications ADD CONSTRAINT fk_notif_event FOREIGN KEY (event_id) REFERENCES calendar_events (id) ON DELETE CASCADE;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.94')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
