-- ============================================================
-- Helpdesk 0.39: inkorg för nya ärenden från användare
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE tickets
    ADD COLUMN IF NOT EXISTS inbox_at    DATETIME NULL AFTER last_activity_at,
    ADD COLUMN IF NOT EXISTS accepted_at DATETIME NULL AFTER inbox_at,
    ADD COLUMN IF NOT EXISTS accepted_by INT UNSIGNED NULL AFTER accepted_at,
    ADD INDEX IF NOT EXISTS idx_tickets_inbox (inbox_at);

INSERT INTO settings (k, v) VALUES ('schema_version', '0.39')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
