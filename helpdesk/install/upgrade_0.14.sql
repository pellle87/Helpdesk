-- ============================================================
-- Uppgradering till 0.14: avsluta inloggningar vid lösenordsbyte
-- Satserna kan köras flera gånger.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE users
    ADD COLUMN session_epoch INT UNSIGNED NOT NULL DEFAULT 0 AFTER theme;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.14')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
