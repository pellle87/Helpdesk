-- ============================================================
-- Helpdesk 0.38: checklista på ärenden
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ticket_checklist (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ticket_id   INT UNSIGNED NOT NULL,
    title       VARCHAR(255) NOT NULL,
    sort_order  INT NOT NULL DEFAULT 0,
    done_at     DATETIME NULL,
    done_by     INT UNSIGNED NULL,
    created_by  INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_checklist_ticket (ticket_id),
    CONSTRAINT fk_checklist_ticket  FOREIGN KEY (ticket_id)  REFERENCES tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_checklist_done_by FOREIGN KEY (done_by)    REFERENCES users (id)   ON DELETE SET NULL,
    CONSTRAINT fk_checklist_creator FOREIGN KEY (created_by) REFERENCES users (id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
