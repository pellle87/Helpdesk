-- ============================================================
-- Helpdesk 0.47: leveransadress vid beställning
-- ============================================================

SET NAMES utf8mb4;

-- Senast använda adressen fylls i automatiskt vid nästa beställning
ALTER TABLE users ADD COLUMN IF NOT EXISTS delivery_address VARCHAR(500) NULL;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.47')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
