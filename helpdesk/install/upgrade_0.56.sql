-- ============================================================
-- Helpdesk 0.56: bolag som målgrupp för instruktioner + kommentarer
-- ============================================================

SET NAMES utf8mb4;

-- Instruktioner som bara vissa bolag får se (matchar användarens bolag). Ingen rad = ingen bolagsbegränsning.
CREATE TABLE IF NOT EXISTS kb_article_companies (
    article_id INT UNSIGNED NOT NULL,
    company    VARCHAR(150) NOT NULL,
    PRIMARY KEY (article_id, company),
    CONSTRAINT fk_kb_companies_article FOREIGN KEY (article_id) REFERENCES kb_articles (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kommentarer på instruktioner
CREATE TABLE IF NOT EXISTS kb_comments (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    article_id INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NULL,
    body       TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_kb_comments_article (article_id),
    CONSTRAINT fk_kb_comments_article FOREIGN KEY (article_id) REFERENCES kb_articles (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_comments_user    FOREIGN KEY (user_id)    REFERENCES users (id)       ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.56')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
