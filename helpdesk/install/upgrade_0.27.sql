-- ============================================================
-- Helpdesk 0.27: markera beställda artiklar som beställda
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE order_lines ADD COLUMN ordered_at DATETIME NULL AFTER note;

ALTER TABLE order_lines ADD COLUMN ordered_by INT UNSIGNED NULL AFTER ordered_at;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.27')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
