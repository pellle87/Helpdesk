-- ============================================================
-- Helpdesk 0.55: bilagor och utökad behörighet på instruktioner
-- ============================================================

SET NAMES utf8mb4;

-- Instruktionen får ses av alla chefer (utöver valda grupper och personer)
ALTER TABLE kb_articles ADD COLUMN IF NOT EXISTS for_managers TINYINT(1) NOT NULL DEFAULT 0 AFTER is_public;

-- Enskilda personer som får se instruktionen
CREATE TABLE IF NOT EXISTS kb_article_users (
    article_id INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    PRIMARY KEY (article_id, user_id),
    CONSTRAINT fk_kb_users_article FOREIGN KEY (article_id) REFERENCES kb_articles (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_users_user    FOREIGN KEY (user_id)    REFERENCES users (id)       ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Filer att ladda ner (PDF, Word, Excel ...)
CREATE TABLE IF NOT EXISTS kb_attachments (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    article_id    INT UNSIGNED NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_name   VARCHAR(100) NOT NULL,
    mime_type     VARCHAR(100) NOT NULL,
    size_bytes    INT UNSIGNED NOT NULL,
    uploaded_by   INT UNSIGNED NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_kb_attachments_article (article_id),
    CONSTRAINT fk_kb_attachments_article FOREIGN KEY (article_id) REFERENCES kb_articles (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_attachments_user    FOREIGN KEY (uploaded_by) REFERENCES users (id)      ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.55')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
