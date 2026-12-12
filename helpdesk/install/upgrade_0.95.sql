-- ============================================================
-- Helpdesk 0.95: Fler teman (extra mörkt, Monokai, Nord)
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE users MODIFY theme VARCHAR(20) NOT NULL DEFAULT 'auto';

INSERT INTO settings (k, v) VALUES ('schema_version', '0.95')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
