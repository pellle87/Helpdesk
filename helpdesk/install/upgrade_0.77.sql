-- ============================================================
-- Helpdesk 0.77: slå ihop ärenden
-- ============================================================

SET NAMES utf8mb4;

-- Ärendet som det här slogs ihop med
ALTER TABLE tickets
    ADD COLUMN IF NOT EXISTS merged_into INT UNSIGNED NULL;

-- Kommentarer som flyttats hit från ett annat ärende (det ärendets nummer)
ALTER TABLE comments
    ADD COLUMN IF NOT EXISTS merged_from INT UNSIGNED NULL;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.77')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
