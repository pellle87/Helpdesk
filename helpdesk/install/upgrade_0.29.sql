-- ============================================================
-- Helpdesk 0.29: kolumnordning i ärendelistan per användare
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE users ADD COLUMN list_columns TEXT NULL AFTER language;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.29')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
