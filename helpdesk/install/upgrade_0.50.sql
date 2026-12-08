-- ============================================================
-- Helpdesk 0.50: rollen Chef, grupper, behörigheter och godkännande av beställningar
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE users MODIFY role ENUM('user', 'manager', 'operator', 'admin') NOT NULL DEFAULT 'user';

-- Användarens närmaste chef
ALTER TABLE users ADD COLUMN IF NOT EXISTS manager_id INT UNSIGNED NULL;

-- Grupper i helpdesken. Inställningarna gäller gruppens medlemmar och chefer.
CREATE TABLE IF NOT EXISTS user_groups (
    id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name                 VARCHAR(100) NOT NULL,
    description          VARCHAR(255) NULL,
    order_approval       TINYINT(1) NOT NULL DEFAULT 0,
    managers_see_tickets TINYINT(1) NOT NULL DEFAULT 0,
    created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_groups_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Medlemmar. is_manager = gruppens chef.
CREATE TABLE IF NOT EXISTS user_group_members (
    group_id   INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    is_manager TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (group_id, user_id),
    KEY idx_group_members_user (user_id),
    CONSTRAINT fk_group_members_group FOREIGN KEY (group_id) REFERENCES user_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_group_members_user  FOREIGN KEY (user_id)  REFERENCES users (id)       ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Behörigheter (t.ex. order, reports) till grupper eller enskilda användare
CREATE TABLE IF NOT EXISTS access_grants (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    permission VARCHAR(30) NOT NULL,
    group_id   INT UNSIGNED NULL,
    user_id    INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_access_permission (permission),
    CONSTRAINT fk_access_group FOREIGN KEY (group_id) REFERENCES user_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_access_user  FOREIGN KEY (user_id)  REFERENCES users (id)       ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Instruktioner som bara vissa grupper får se. Ingen rad = alla.
CREATE TABLE IF NOT EXISTS kb_article_groups (
    article_id INT UNSIGNED NOT NULL,
    group_id   INT UNSIGNED NOT NULL,
    PRIMARY KEY (article_id, group_id),
    CONSTRAINT fk_kb_groups_article FOREIGN KEY (article_id) REFERENCES kb_articles (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_groups_group   FOREIGN KEY (group_id)   REFERENCES user_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Beställningar som väntar på chefens godkännande
ALTER TABLE tickets
    ADD COLUMN IF NOT EXISTS approval_status VARCHAR(20) NULL AFTER accepted_by,
    ADD COLUMN IF NOT EXISTS approval_by     INT UNSIGNED NULL AFTER approval_status,
    ADD COLUMN IF NOT EXISTS approval_at     DATETIME NULL AFTER approval_by;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.50')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
