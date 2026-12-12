-- ============================================================
-- Helpdesk 0.82: Krypterade e-postadresser
-- ============================================================

SET NAMES utf8mb4;

-- Adressen sparas krypterad (längre värde) med en sökbar hash för uppslag.
-- Själva krypteringen görs av cron direkt efter uppgraderingen (kräver nyckeln i PHP).
ALTER TABLE users
    MODIFY email VARCHAR(512) NOT NULL,
    ADD COLUMN IF NOT EXISTS email_hash CHAR(64) NULL AFTER email;

ALTER TABLE users DROP INDEX IF EXISTS uq_users_email;

ALTER TABLE users ADD UNIQUE KEY IF NOT EXISTS uq_users_email_hash (email_hash);

-- Inloggningsförsök sparas nu som hash. Gamla rader innehåller adresser i klartext.
DELETE FROM login_attempts;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.82')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
