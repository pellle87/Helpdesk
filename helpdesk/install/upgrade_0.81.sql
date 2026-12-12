-- ============================================================
-- Helpdesk 0.81: Svarstider (SLA)
-- ============================================================

SET NAMES utf8mb4;

-- Första svar och deadlines för första svar och lösning.
-- Deadlines räknas fram av cron efter uppgraderingen (kontorstid kräver PHP).
ALTER TABLE tickets
    ADD COLUMN IF NOT EXISTS first_response_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS sla_first_due DATETIME NULL,
    ADD COLUMN IF NOT EXISTS sla_resolve_due DATETIME NULL,
    ADD COLUMN IF NOT EXISTS sla_paused_seconds INT UNSIGNED NOT NULL DEFAULT 0;

-- Första publika svaret från en operatör i befintliga ärenden
UPDATE tickets t
   SET t.first_response_at = (
        SELECT MIN(cm.created_at)
          FROM comments cm
          JOIN users u ON u.id = cm.user_id
         WHERE cm.ticket_id = t.id
           AND cm.is_internal = 0
           AND u.role IN ('operator', 'admin')
           AND cm.user_id <> t.requester_id
   )
 WHERE t.first_response_at IS NULL;

DELETE FROM settings WHERE k = 'sla_backfilled';

INSERT INTO settings (k, v) VALUES ('schema_version', '0.81')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
