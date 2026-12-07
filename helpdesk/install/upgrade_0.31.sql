-- ============================================================
-- Helpdesk 0.31: kategorier (grupper) i beställningskatalogen
-- med egen ordning. Befintliga grupper flyttas hit i den ordning
-- de visas i dag.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS catalog_groups (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(100) NOT NULL,
    sort_order  INT NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_catalog_groups_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO catalog_groups (name, sort_order)
    SELECT group_name, MIN(sort_order) FROM catalog_items GROUP BY group_name;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.31')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
