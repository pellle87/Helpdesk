-- ============================================================
-- Helpdesk 0.97: Allmänt REST-API med behörigheter per token
-- ============================================================

SET NAMES utf8mb4;

-- Befintliga tokens (larm från t.ex. VM Monitor) får behörigheten "alerts",
-- så att de fungerar precis som förut
ALTER TABLE api_tokens
    ADD COLUMN scopes      VARCHAR(500) NOT NULL DEFAULT 'alerts' AFTER auto_resolve,
    ADD COLUMN allowed_ips TEXT NULL AFTER scopes,
    ADD COLUMN expires_at  DATETIME NULL AFTER allowed_ips;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.97')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
