-- ============================================================
-- Helpdesk 0.35: planerade tider på ärenden, påminnelser och kalender
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ticket_schedules (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ticket_id   INT UNSIGNED NOT NULL,
    title       VARCHAR(200) NULL,
    starts_at   DATETIME NOT NULL,
    ends_at     DATETIME NULL,
    note        VARCHAR(1000) NULL,
    created_by  INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_schedules_ticket (ticket_id),
    KEY idx_schedules_start (starts_at),
    CONSTRAINT fk_sched_ticket  FOREIGN KEY (ticket_id)  REFERENCES tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_sched_creator FOREIGN KEY (created_by) REFERENCES users (id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Vilka som är med (får påminnelser och ser tiden i sin kalender)
CREATE TABLE IF NOT EXISTS schedule_users (
    schedule_id  INT UNSIGNED NOT NULL,
    user_id      INT UNSIGNED NOT NULL,
    PRIMARY KEY (schedule_id, user_id),
    KEY idx_schedule_users_user (user_id),
    CONSTRAINT fk_su_schedule FOREIGN KEY (schedule_id) REFERENCES ticket_schedules (id) ON DELETE CASCADE,
    CONSTRAINT fk_su_user     FOREIGN KEY (user_id)     REFERENCES users (id)            ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Påminnelser: minuter före start, och när den skickades
CREATE TABLE IF NOT EXISTS schedule_reminders (
    schedule_id     INT UNSIGNED NOT NULL,
    minutes_before  INT UNSIGNED NOT NULL,
    sent_at         DATETIME NULL,
    PRIMARY KEY (schedule_id, minutes_before),
    CONSTRAINT fk_sr_schedule FOREIGN KEY (schedule_id) REFERENCES ticket_schedules (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Notiser kan gälla en planerad tid
ALTER TABLE notifications ADD COLUMN schedule_id INT UNSIGNED NULL AFTER comment_id;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.35')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
