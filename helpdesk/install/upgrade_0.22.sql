-- ============================================================
-- Helpdesk 0.22: språkval per användare
-- NULL betyder att standardspråket (Administration -> System) används.
-- ============================================================

ALTER TABLE users ADD COLUMN language VARCHAR(5) NULL DEFAULT NULL AFTER theme;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.22')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
