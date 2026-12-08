-- ============================================================
-- Helpdesk 0.45: länk och produktbild på artiklar i beställningskatalogen
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE catalog_items
    ADD COLUMN IF NOT EXISTS product_url VARCHAR(1000) NULL AFTER description,
    ADD COLUMN IF NOT EXISTS image_file  VARCHAR(255) NULL AFTER product_url,
    ADD COLUMN IF NOT EXISTS image_mime  VARCHAR(50) NULL AFTER image_file,
    ADD COLUMN IF NOT EXISTS fields      TEXT NULL AFTER image_mime;

-- Flera textfält per artikel sparas som flera rader i beställningsraden
ALTER TABLE order_lines MODIFY note TEXT NULL;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.45')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
