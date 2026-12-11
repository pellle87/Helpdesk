-- ============================================================
-- Helpdesk 0.80: tidrapportering
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS time_entries (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ticket_id   INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NULL,
    work_date   DATE NOT NULL,
    minutes     SMALLINT UNSIGNED NOT NULL,
    note        VARCHAR(500) NOT NULL DEFAULT '',
    company     VARCHAR(190) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_time_ticket (ticket_id),
    KEY idx_time_date (work_date),
    CONSTRAINT fk_time_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_time_user   FOREIGN KEY (user_id)   REFERENCES users (id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.80')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
