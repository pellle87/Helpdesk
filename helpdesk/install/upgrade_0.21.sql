-- ============================================================
-- Uppgradering till 0.21: API-tokens och ärenden som skapas av larm (t.ex. VM Monitor)
-- Satserna kan köras flera gånger (finns kolumnen redan hoppas den över).
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS api_tokens (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name          VARCHAR(100) NOT NULL,
    token_hash    CHAR(64) NOT NULL,
    token_prefix  VARCHAR(16) NOT NULL,
    user_id       INT UNSIGNED NOT NULL,
    category_id   INT UNSIGNED NULL,
    priority      ENUM('low', 'normal', 'high', 'urgent') NOT NULL DEFAULT 'normal',
    auto_resolve  TINYINT(1) NOT NULL DEFAULT 1,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at  DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_api_tokens_hash (token_hash),
    KEY idx_api_tokens_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE tickets MODIFY source ENUM('web', 'email', 'operator', 'api') NOT NULL DEFAULT 'web';

ALTER TABLE tickets ADD COLUMN external_ref VARCHAR(190) NULL AFTER source;

ALTER TABLE tickets ADD KEY idx_tickets_ref (external_ref);

INSERT INTO settings (k, v) VALUES ('schema_version', '0.21')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
