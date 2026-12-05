-- ============================================================
-- Uppgradering från 0.01 till 0.02
--   mysql -u helpdesk -p helpdesk < install/upgrade_0.02.sql
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE users
    MODIFY auth_source ENUM('local', 'm365', 'saml', 'email') NOT NULL DEFAULT 'local';

-- ------------------------------------------------------------
-- Engångslänkar för återställning av lösenord och inbjudningar.
-- Bara en SHA-256-hash av token lagras.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS password_tokens (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      INT UNSIGNED NOT NULL,
    token_hash   CHAR(64) NOT NULL,
    purpose      ENUM('reset', 'invite') NOT NULL DEFAULT 'reset',
    expires_at   DATETIME NOT NULL,
    used_at      DATETIME NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_tokens_hash (token_hash),
    KEY idx_password_tokens_user (user_id),
    CONSTRAINT fk_pt_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- SAML: skickade AuthnRequests (för kontroll av InResponseTo)
-- och använda assertions (skydd mot återanvändning)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS saml_requests (
    request_id   VARCHAR(100) NOT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS saml_assertions (
    assertion_id  VARCHAR(255) NOT NULL,
    expires_at    DATETIME NOT NULL,
    PRIMARY KEY (assertion_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.02')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
