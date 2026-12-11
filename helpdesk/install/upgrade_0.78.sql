-- ============================================================
-- Helpdesk 0.78: Väntar på svar med påminnelser
-- ============================================================

SET NAMES utf8mb4;

-- När ärendet började vänta på svar och hur många påminnelser som skickats
ALTER TABLE tickets
    ADD COLUMN IF NOT EXISTS pending_since DATETIME NULL,
    ADD COLUMN IF NOT EXISTS pending_reminders TINYINT UNSIGNED NOT NULL DEFAULT 0;

-- Ärenden som redan väntar räknas från nu
UPDATE tickets SET pending_since = NOW() WHERE status = 'pending' AND pending_since IS NULL;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.78')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
