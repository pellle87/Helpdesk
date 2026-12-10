-- ============================================================
-- Helpdesk 0.71: gruppmedlemskap från fält i Entra ID
-- ============================================================

SET NAMES utf8mb4;

-- manual = tillagd för hand, entra = tillagd av en regel
ALTER TABLE user_group_members
    ADD COLUMN IF NOT EXISTS source VARCHAR(10) NOT NULL DEFAULT 'manual';

CREATE TABLE IF NOT EXISTS group_attribute_rules (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    attribute  VARCHAR(40) NOT NULL,
    value      VARCHAR(255) NOT NULL,
    group_id   INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY idx_attribute_rules_group (group_id),
    CONSTRAINT fk_attribute_rules_group FOREIGN KEY (group_id) REFERENCES user_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.71')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
