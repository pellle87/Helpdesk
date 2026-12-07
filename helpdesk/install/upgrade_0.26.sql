-- ============================================================
-- Helpdesk 0.26: notiser i webben (tilldelning och @-taggning)
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS notifications (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     INT UNSIGNED NOT NULL,
    type        VARCHAR(20) NOT NULL,
    ticket_id   INT UNSIGNED NOT NULL,
    comment_id  INT UNSIGNED NULL,
    actor_id    INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at     DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_notifications_user (user_id, read_at),
    KEY idx_notifications_ticket (ticket_id),
    CONSTRAINT fk_notif_user    FOREIGN KEY (user_id)    REFERENCES users (id)    ON DELETE CASCADE,
    CONSTRAINT fk_notif_ticket  FOREIGN KEY (ticket_id)  REFERENCES tickets (id)  ON DELETE CASCADE,
    CONSTRAINT fk_notif_comment FOREIGN KEY (comment_id) REFERENCES comments (id) ON DELETE CASCADE,
    CONSTRAINT fk_notif_actor   FOREIGN KEY (actor_id)   REFERENCES users (id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (k, v) VALUES ('schema_version', '0.26')
    ON DUPLICATE KEY UPDATE v = VALUES(v);
