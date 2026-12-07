-- ============================================================
-- Helpdesk 0.24: flera kategorier per ärende
-- tickets.category_id finns kvar som huvudkategori (den första valda)
-- så att äldre kod och rapporter fungerar.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ticket_categories (
    ticket_id    INT UNSIGNED NOT NULL,
    category_id  INT UNSIGNED NOT NULL,
    PRIMARY KEY (ticket_id, category_id),
    KEY idx_ticket_categories_category (category_id),
    CONSTRAINT fk_tc_ticket   FOREIGN KEY (ticket_id)   REFERENCES tickets (id)    ON DELETE CASCADE,
    CONSTRAINT fk_tc_category FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO ticket_categories (ticket_id, category_id)
    SELECT id, category_id FROM tickets WHERE category_id IS NOT NULL;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.24')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
