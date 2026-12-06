-- ============================================================
-- Uppgradering till 0.16: orsak och lösning vid löst/stängt
-- Satserna kan köras flera gånger (finns kolumnen redan hoppas den över).
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE tickets ADD COLUMN resolution_code VARCHAR(30) NULL AFTER status;

ALTER TABLE tickets ADD COLUMN resolution_text TEXT NULL AFTER resolution_code;

ALTER TABLE tickets ADD KEY idx_tickets_resolution (resolution_code);

ALTER TABLE tickets ADD KEY idx_tickets_created (created_at);

INSERT INTO settings (k, v) VALUES ('schema_version', '0.16')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
