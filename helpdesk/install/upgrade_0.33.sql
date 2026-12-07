-- ============================================================
-- Helpdesk 0.33: formaterad text och inklistrade bilder
-- ============================================================

SET NAMES utf8mb4;

-- Formaterad text (rensad HTML). body innehåller alltid ren text för sökning och mail.
ALTER TABLE comments ADD COLUMN body_html MEDIUMTEXT NULL AFTER body;

-- Inklistrade bilder sparas innan ärendet eller kommentaren finns
ALTER TABLE attachments MODIFY ticket_id INT UNSIGNED NULL;

ALTER TABLE attachments ADD COLUMN is_inline TINYINT(1) NOT NULL DEFAULT 0 AFTER uploaded_by;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.33')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
