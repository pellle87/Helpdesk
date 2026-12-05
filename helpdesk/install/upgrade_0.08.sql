-- ============================================================
-- Uppgradering till 0.08: att göra-listor för operatörer
-- Satserna kan köras flera gånger.
-- ============================================================

SET NAMES utf8mb4;

-- ------------------------------------------------------------
-- Att göra-listor för operatörer.
-- is_personal = 1: operatörens egen lista (bara ägaren är medlem).
-- Gemensamma listor har valfria operatörer som medlemmar.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS todo_lists (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name         VARCHAR(100) NOT NULL,
    owner_id     INT UNSIGNED NOT NULL,
    is_personal  TINYINT(1) NOT NULL DEFAULT 0,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_todo_lists_owner (owner_id),
    CONSTRAINT fk_todo_lists_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS todo_list_members (
    list_id     INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    PRIMARY KEY (list_id, user_id),
    KEY idx_todo_members_user (user_id),
    CONSTRAINT fk_todo_members_list FOREIGN KEY (list_id) REFERENCES todo_lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_todo_members_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS todo_items (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    list_id      INT UNSIGNED NOT NULL,
    title        VARCHAR(255) NOT NULL,
    due_date     DATE NULL,
    assigned_to  INT UNSIGNED NULL,
    ticket_id    INT UNSIGNED NULL,
    created_by   INT UNSIGNED NULL,
    done_at      DATETIME NULL,
    done_by      INT UNSIGNED NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_todo_items_list (list_id),
    KEY idx_todo_items_assigned (assigned_to),
    CONSTRAINT fk_todo_items_list     FOREIGN KEY (list_id)     REFERENCES todo_lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_todo_items_assigned FOREIGN KEY (assigned_to) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_todo_items_ticket   FOREIGN KEY (ticket_id)   REFERENCES tickets (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.08')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
