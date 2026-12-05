-- ============================================================
-- Uppgradering till 0.09: instruktioner (kunskapsbank)
-- Satserna kan köras flera gånger.
-- ============================================================

SET NAMES utf8mb4;

-- ------------------------------------------------------------
-- Instruktioner (kunskapsbank). Skrivs av operatörer.
-- is_public = 1: vanliga användare kan läsa den.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS kb_articles (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title       VARCHAR(200) NOT NULL,
    category    VARCHAR(100) NULL,
    body        MEDIUMTEXT NOT NULL,
    is_public   TINYINT(1) NOT NULL DEFAULT 1,
    views       INT UNSIGNED NOT NULL DEFAULT 0,
    created_by  INT UNSIGNED NULL,
    updated_by  INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_kb_public (is_public),
    CONSTRAINT fk_kb_created FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_kb_updated FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bilder i instruktioner. article_id är NULL tills instruktionen sparas.
CREATE TABLE IF NOT EXISTS kb_images (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    article_id     INT UNSIGNED NULL,
    original_name  VARCHAR(255) NOT NULL,
    stored_name    VARCHAR(255) NOT NULL,
    mime_type      VARCHAR(100) NOT NULL,
    size_bytes     INT UNSIGNED NOT NULL,
    uploaded_by    INT UNSIGNED NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_kb_images_article (article_id),
    CONSTRAINT fk_kb_images_article FOREIGN KEY (article_id) REFERENCES kb_articles (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.09')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
