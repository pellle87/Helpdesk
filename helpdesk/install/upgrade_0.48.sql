-- ============================================================
-- Helpdesk 0.48: bolag vid beställning
-- ============================================================

SET NAMES utf8mb4;

-- Senast valda bolaget förväljs vid nästa beställning
ALTER TABLE users ADD COLUMN IF NOT EXISTS order_company VARCHAR(150) NULL;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.48')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
