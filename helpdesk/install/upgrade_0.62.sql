-- ============================================================
-- Helpdesk 0.62: tvåstegsverifiering med TOTP
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS totp_secret     VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS totp_last       BIGINT NULL,
    ADD COLUMN IF NOT EXISTS totp_recovery   TEXT NULL,
    ADD COLUMN IF NOT EXISTS totp_enabled_at DATETIME NULL;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.62')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
