-- ============================================================
-- Helpdesk 0.42: redigera kommentarer
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE comments ADD COLUMN IF NOT EXISTS edited_at DATETIME NULL AFTER body_html;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.42')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
