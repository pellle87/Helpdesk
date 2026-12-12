-- ============================================================
-- Helpdesk 0.92: Gemensamma kalenderhändelser
-- ============================================================

SET NAMES utf8mb4;

-- Gemensamma kalenderhändelser (t.ex. patchdagar) som alla ser
CREATE TABLE IF NOT EXISTS calendar_events (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title       VARCHAR(200) NOT NULL,
    description TEXT NULL,
    starts_at   DATETIME NOT NULL,
    ends_at     DATETIME NULL,
    all_day     TINYINT(1) NOT NULL DEFAULT 0,
    import_id   VARCHAR(40) NULL,
    uid         VARCHAR(40) NOT NULL,
    created_by  INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_calendar_events_uid (uid),
    KEY idx_calendar_events_start (starts_at),
    KEY idx_calendar_events_import (import_id),
    CONSTRAINT fk_calendar_events_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.92')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
