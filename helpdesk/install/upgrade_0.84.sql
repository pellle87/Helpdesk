-- ============================================================
-- Helpdesk 0.84: Fortnox (fakturautkast från tidrapporteringen)
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE time_entries
    ADD COLUMN IF NOT EXISTS invoiced_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS fortnox_invoice VARCHAR(30) NULL;

ALTER TABLE time_entries ADD KEY IF NOT EXISTS idx_time_invoice (fortnox_invoice);

CREATE TABLE IF NOT EXISTS fortnox_customers (
    company         VARCHAR(190) NOT NULL,
    customer_number VARCHAR(50) NOT NULL,
    PRIMARY KEY (company)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.84')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
