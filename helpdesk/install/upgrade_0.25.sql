-- ============================================================
-- Helpdesk 0.25: @-taggning i ärenden och kommentarer
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS comment_mentions (
    comment_id  INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    PRIMARY KEY (comment_id, user_id),
    KEY idx_comment_mentions_user (user_id),
    CONSTRAINT fk_cm_comment FOREIGN KEY (comment_id) REFERENCES comments (id) ON DELETE CASCADE,
    CONSTRAINT fk_cm_user    FOREIGN KEY (user_id)    REFERENCES users (id)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.25')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
