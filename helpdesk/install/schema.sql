-- ============================================================
-- Helpdesk - databasschema
-- Version 0.35
-- MariaDB 10.4+ / MySQL 8+
-- ============================================================

SET NAMES utf8mb4;

-- ------------------------------------------------------------
-- Användare (lokala, M365 och sådana som skapats via inkommande mail)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email           VARCHAR(512) NOT NULL,
    email_hash      CHAR(64) NULL,
    name            VARCHAR(255) NOT NULL,
    password_hash   VARCHAR(255) NULL,
    role            ENUM('user', 'manager', 'operator', 'admin') NOT NULL DEFAULT 'user',
    auth_source     ENUM('local', 'm365', 'saml', 'email') NOT NULL DEFAULT 'local',
    m365_oid        VARCHAR(64) NULL,
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    notify_email    TINYINT(1) NOT NULL DEFAULT 1,
    theme           VARCHAR(20) NOT NULL DEFAULT 'auto',
    language        VARCHAR(5) NULL DEFAULT NULL,
    list_columns    TEXT NULL,
    session_epoch   INT UNSIGNED NOT NULL DEFAULT 0,
    last_login_at   DATETIME NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    delivery_address VARCHAR(500) NULL,
    order_company    VARCHAR(150) NULL,
    manager_id       INT UNSIGNED NULL,
    totp_secret      VARCHAR(255) NULL,
    totp_last        BIGINT NULL,
    totp_recovery    TEXT NULL,
    totp_enabled_at  DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email_hash (email_hash),
    UNIQUE KEY uq_users_m365_oid (m365_oid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Passkeys (WebAuthn). Publik nyckel lagras som PEM.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_sessions (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id       INT UNSIGNED NOT NULL,
    token_hash    CHAR(64) NOT NULL,
    ip            VARCHAR(45) NULL,
    user_agent    VARCHAR(255) NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_sessions_token (token_hash),
    KEY idx_user_sessions_user (user_id),
    CONSTRAINT fk_user_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS passkeys (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id        INT UNSIGNED NOT NULL,
    credential_id  VARCHAR(255) NOT NULL,
    public_key     TEXT NOT NULL,
    algorithm      INT NOT NULL,
    sign_count     INT UNSIGNED NOT NULL DEFAULT 0,
    name           VARCHAR(100) NOT NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at   DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_passkeys_credential (credential_id),
    KEY idx_passkeys_user (user_id),
    CONSTRAINT fk_passkeys_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

-- ------------------------------------------------------------
-- Kategorier
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS categories (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(100) NOT NULL,
    sort_order  INT NOT NULL DEFAULT 0,
    is_active   TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Ärenden
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS tickets (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    subject           VARCHAR(255) NOT NULL,
    status            ENUM('new', 'open', 'pending', 'resolved', 'closed') NOT NULL DEFAULT 'new',
    resolution_code   VARCHAR(30) NULL,
    resolution_text   TEXT NULL,
    priority          ENUM('low', 'normal', 'high', 'urgent') NOT NULL DEFAULT 'normal',
    category_id       INT UNSIGNED NULL,
    requester_id      INT UNSIGNED NOT NULL,
    assigned_to       INT UNSIGNED NULL,
    ticket_type       ENUM('incident', 'order') NOT NULL DEFAULT 'incident',
    source            ENUM('web', 'email', 'operator', 'api') NOT NULL DEFAULT 'web',
    external_ref      VARCHAR(190) NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    last_activity_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at       DATETIME NULL,
    closed_at         DATETIME NULL,
    inbox_at          DATETIME NULL,
    accepted_at       DATETIME NULL,
    accepted_by       INT UNSIGNED NULL,
    approval_status   VARCHAR(20) NULL,
    approval_by       INT UNSIGNED NULL,
    approval_at       DATETIME NULL,
    merged_into       INT UNSIGNED NULL,
    pending_since     DATETIME NULL,
    pending_reminders TINYINT UNSIGNED NOT NULL DEFAULT 0,
    first_response_at  DATETIME NULL,
    sla_first_due      DATETIME NULL,
    sla_resolve_due    DATETIME NULL,
    sla_paused_seconds INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_tickets_status (status),
    KEY idx_tickets_inbox (inbox_at),
    KEY idx_tickets_assigned (assigned_to),
    KEY idx_tickets_requester (requester_id),
    KEY idx_tickets_activity (last_activity_at),
    KEY idx_tickets_ref (external_ref),
    CONSTRAINT fk_tickets_category  FOREIGN KEY (category_id)  REFERENCES categories (id) ON DELETE SET NULL,
    CONSTRAINT fk_tickets_requester FOREIGN KEY (requester_id) REFERENCES users (id),
    CONSTRAINT fk_tickets_assigned  FOREIGN KEY (assigned_to)  REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- API-tokens för system som skapar ärenden (t.ex. larm från VM Monitor).
-- Bara en hash av token sparas.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS api_tokens (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name          VARCHAR(100) NOT NULL,
    token_hash    CHAR(64) NOT NULL,
    token_prefix  VARCHAR(16) NOT NULL,
    user_id       INT UNSIGNED NOT NULL,
    category_id   INT UNSIGNED NULL,
    priority      ENUM('low', 'normal', 'high', 'urgent') NOT NULL DEFAULT 'normal',
    auto_resolve  TINYINT(1) NOT NULL DEFAULT 1,
    scopes        VARCHAR(500) NOT NULL DEFAULT 'alerts',
    allowed_ips   TEXT NULL,
    expires_at    DATETIME NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at  DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_api_tokens_hash (token_hash),
    KEY idx_api_tokens_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Deltagare i ärenden (beställaren ligger alltid här också).
-- Den som finns här får se ärendet och får mailnotiser.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ticket_users (
    ticket_id   INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    added_by    INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (ticket_id, user_id),
    KEY idx_ticket_users_user (user_id),
    CONSTRAINT fk_tu_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_tu_user   FOREIGN KEY (user_id)   REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Kategorier på ärenden (ett ärende kan ha flera).
-- tickets.category_id är huvudkategorin, den första som valdes.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ticket_categories (
    ticket_id    INT UNSIGNED NOT NULL,
    category_id  INT UNSIGNED NOT NULL,
    PRIMARY KEY (ticket_id, category_id),
    KEY idx_ticket_categories_category (category_id),
    CONSTRAINT fk_tc_ticket   FOREIGN KEY (ticket_id)   REFERENCES tickets (id)    ON DELETE CASCADE,
    CONSTRAINT fk_tc_category FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Kommentarer (första kommentaren = ärendebeskrivningen)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS comments (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ticket_id    INT UNSIGNED NOT NULL,
    user_id      INT UNSIGNED NULL,
    body         MEDIUMTEXT NOT NULL,
    body_html    MEDIUMTEXT NULL,
    edited_at    DATETIME NULL,
    is_internal  TINYINT(1) NOT NULL DEFAULT 0,
    source       ENUM('web', 'email') NOT NULL DEFAULT 'web',
    merged_from  INT UNSIGNED NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_comments_ticket (ticket_id),
    CONSTRAINT fk_comments_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_comments_user   FOREIGN KEY (user_id)   REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Grupper och behörigheter
-- ------------------------------------------------------------
-- Grupper i helpdesken. Inställningarna gäller gruppens medlemmar och chefer.
CREATE TABLE IF NOT EXISTS user_groups (
    id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name                 VARCHAR(100) NOT NULL,
    description          VARCHAR(255) NULL,
    order_approval       TINYINT(1) NOT NULL DEFAULT 0,
    managers_see_tickets TINYINT(1) NOT NULL DEFAULT 0,
    created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_groups_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Medlemmar. is_manager = gruppens chef.
CREATE TABLE IF NOT EXISTS user_group_members (
    group_id   INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    is_manager TINYINT(1) NOT NULL DEFAULT 0,
    source     VARCHAR(10) NOT NULL DEFAULT 'manual',
    PRIMARY KEY (group_id, user_id),
    KEY idx_group_members_user (user_id),
    CONSTRAINT fk_group_members_group FOREIGN KEY (group_id) REFERENCES user_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_group_members_user  FOREIGN KEY (user_id)  REFERENCES users (id)       ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tidrapportering: tid som operatörer lagt på ärenden (underlag för debitering).
-- company är bolaget när tiden registrerades.
CREATE TABLE IF NOT EXISTS time_entries (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ticket_id   INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NULL,
    work_date   DATE NOT NULL,
    minutes     SMALLINT UNSIGNED NOT NULL,
    note        VARCHAR(500) NOT NULL DEFAULT '',
    company     VARCHAR(190) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    invoiced_at     DATETIME NULL,
    fortnox_invoice VARCHAR(30) NULL,
    PRIMARY KEY (id),
    KEY idx_time_ticket (ticket_id),
    KEY idx_time_date (work_date),
    KEY idx_time_invoice (fortnox_invoice),
    CONSTRAINT fk_time_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_time_user   FOREIGN KEY (user_id)   REFERENCES users (id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Gemensamma kalenderhändelser (t.ex. patchdagar) som alla ser
CREATE TABLE IF NOT EXISTS calendar_events (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title       VARCHAR(200) NOT NULL,
    description TEXT NULL,
    starts_at   DATETIME NOT NULL,
    ends_at     DATETIME NULL,
    all_day     TINYINT(1) NOT NULL DEFAULT 0,
    import_id   VARCHAR(40) NULL,
    uid         VARCHAR(40) NOT NULL,
    notify_at   DATETIME NULL,
    notify_mail TINYINT(1) NOT NULL DEFAULT 0,
    notified_at DATETIME NULL,
    created_by  INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_calendar_events_uid (uid),
    KEY idx_calendar_events_start (starts_at),
    KEY idx_calendar_events_import (import_id),
    KEY idx_calendar_events_notify (notify_at, notified_at),
    CONSTRAINT fk_calendar_events_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fortnox: kundnummer per bolag
CREATE TABLE IF NOT EXISTS fortnox_customers (
    company         VARCHAR(190) NOT NULL,
    customer_number VARCHAR(50) NOT NULL,
    PRIMARY KEY (company)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Regler: fält på kontot i Entra ID (t.ex. department) ger medlemskap i en grupp
CREATE TABLE IF NOT EXISTS group_attribute_rules (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    attribute  VARCHAR(40) NOT NULL,
    value      VARCHAR(255) NOT NULL,
    group_id   INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY idx_attribute_rules_group (group_id),
    CONSTRAINT fk_attribute_rules_group FOREIGN KEY (group_id) REFERENCES user_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Behörigheter (t.ex. order, reports) till grupper eller enskilda användare
CREATE TABLE IF NOT EXISTS access_grants (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    permission VARCHAR(30) NOT NULL,
    group_id   INT UNSIGNED NULL,
    user_id    INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_access_permission (permission),
    CONSTRAINT fk_access_group FOREIGN KEY (group_id) REFERENCES user_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_access_user  FOREIGN KEY (user_id)  REFERENCES users (id)       ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Checklista på ärenden (måste vara klar innan Löst)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ticket_checklist (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ticket_id   INT UNSIGNED NOT NULL,
    title       VARCHAR(255) NOT NULL,
    sort_order  INT NOT NULL DEFAULT 0,
    done_at     DATETIME NULL,
    done_by     INT UNSIGNED NULL,
    created_by  INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_checklist_ticket (ticket_id),
    CONSTRAINT fk_checklist_ticket  FOREIGN KEY (ticket_id)  REFERENCES tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_checklist_done_by FOREIGN KEY (done_by)    REFERENCES users (id)   ON DELETE SET NULL,
    CONSTRAINT fk_checklist_creator FOREIGN KEY (created_by) REFERENCES users (id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- @-taggningar i kommentarer
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS comment_mentions (
    comment_id  INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    PRIMARY KEY (comment_id, user_id),
    KEY idx_comment_mentions_user (user_id),
    CONSTRAINT fk_cm_comment FOREIGN KEY (comment_id) REFERENCES comments (id) ON DELETE CASCADE,
    CONSTRAINT fk_cm_user    FOREIGN KEY (user_id)    REFERENCES users (id)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Planerade tider på ärenden, med deltagare och påminnelser
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ticket_schedules (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ticket_id   INT UNSIGNED NOT NULL,
    title       VARCHAR(200) NULL,
    starts_at   DATETIME NOT NULL,
    ends_at     DATETIME NULL,
    note        VARCHAR(1000) NULL,
    created_by  INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_schedules_ticket (ticket_id),
    KEY idx_schedules_start (starts_at),
    CONSTRAINT fk_sched_ticket  FOREIGN KEY (ticket_id)  REFERENCES tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_sched_creator FOREIGN KEY (created_by) REFERENCES users (id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Vilka som är med (får påminnelser och ser tiden i sin kalender)
CREATE TABLE IF NOT EXISTS schedule_users (
    schedule_id  INT UNSIGNED NOT NULL,
    user_id      INT UNSIGNED NOT NULL,
    PRIMARY KEY (schedule_id, user_id),
    KEY idx_schedule_users_user (user_id),
    CONSTRAINT fk_su_schedule FOREIGN KEY (schedule_id) REFERENCES ticket_schedules (id) ON DELETE CASCADE,
    CONSTRAINT fk_su_user     FOREIGN KEY (user_id)     REFERENCES users (id)            ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Påminnelser: minuter före start, och när den skickades
CREATE TABLE IF NOT EXISTS schedule_reminders (
    schedule_id     INT UNSIGNED NOT NULL,
    minutes_before  INT UNSIGNED NOT NULL,
    sent_at         DATETIME NULL,
    PRIMARY KEY (schedule_id, minutes_before),
    CONSTRAINT fk_sr_schedule FOREIGN KEY (schedule_id) REFERENCES ticket_schedules (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Notiser i webben (klockan i menyn)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notifications (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     INT UNSIGNED NOT NULL,
    type        VARCHAR(20) NOT NULL,
    ticket_id   INT UNSIGNED NULL,
    comment_id  INT UNSIGNED NULL,
    schedule_id INT UNSIGNED NULL,
    event_id    INT UNSIGNED NULL,
    actor_id    INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at     DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_notifications_user (user_id, read_at),
    KEY idx_notifications_ticket (ticket_id),
    CONSTRAINT fk_notif_user    FOREIGN KEY (user_id)    REFERENCES users (id)    ON DELETE CASCADE,
    CONSTRAINT fk_notif_ticket  FOREIGN KEY (ticket_id)  REFERENCES tickets (id)  ON DELETE CASCADE,
    CONSTRAINT fk_notif_comment FOREIGN KEY (comment_id) REFERENCES comments (id) ON DELETE CASCADE,
    CONSTRAINT fk_notif_actor   FOREIGN KEY (actor_id)   REFERENCES users (id)    ON DELETE SET NULL,
    CONSTRAINT fk_notif_event   FOREIGN KEY (event_id)   REFERENCES calendar_events (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Bilagor (lagras på disk utanför webbroten)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS attachments (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ticket_id      INT UNSIGNED NULL,
    comment_id     INT UNSIGNED NULL,
    original_name  VARCHAR(255) NOT NULL,
    stored_name    VARCHAR(255) NOT NULL,
    mime_type      VARCHAR(150) NOT NULL,
    size_bytes     INT UNSIGNED NOT NULL,
    uploaded_by    INT UNSIGNED NULL,
    is_inline      TINYINT(1) NOT NULL DEFAULT 0,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_attachments_ticket (ticket_id),
    KEY idx_attachments_comment (comment_id),
    CONSTRAINT fk_att_ticket  FOREIGN KEY (ticket_id)  REFERENCES tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_att_comment FOREIGN KEY (comment_id) REFERENCES comments (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Händelselogg (statusbyten, tilldelning, deltagare m.m.)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ticket_events (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ticket_id   INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NULL,
    event_type  VARCHAR(50) NOT NULL,
    old_value   VARCHAR(255) NULL,
    new_value   VARCHAR(255) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_events_ticket (ticket_id),
    CONSTRAINT fk_events_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Utgående mailkö
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS mail_queue (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    to_email    VARCHAR(255) NOT NULL,
    to_name     VARCHAR(255) NULL,
    subject     VARCHAR(255) NOT NULL,
    body_html   MEDIUMTEXT NOT NULL,
    status      ENUM('pending', 'sent', 'failed') NOT NULL DEFAULT 'pending',
    attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_error  TEXT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at     DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_mail_queue_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Inkommande mail som redan hanterats (skydd mot dubbletter)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS processed_mail (
    id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    internet_message_id  VARCHAR(255) NOT NULL,
    ticket_id            INT UNSIGNED NULL,
    result               VARCHAR(50) NOT NULL,
    created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_processed_mail (internet_message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Nyckel/värde-lagring (t.ex. cachad Graph-token)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS settings (
    k           VARCHAR(100) NOT NULL,
    v           TEXT NULL,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Beställningskatalog (artiklar som kan beställas)
-- needs_note = 1 betyder att beställaren måste fylla i en text,
-- t.ex. vilket system en behörighet gäller.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS catalog_groups (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(100) NOT NULL,
    sort_order  INT NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_catalog_groups_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS catalog_items (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    group_name   VARCHAR(100) NOT NULL,
    name         VARCHAR(150) NOT NULL,
    description  VARCHAR(500) NULL,
    product_url  VARCHAR(1000) NULL,
    image_file   VARCHAR(255) NULL,
    image_mime   VARCHAR(50) NULL,
    fields       TEXT NULL,
    needs_note   TINYINT(1) NOT NULL DEFAULT 0,
    note_label   VARCHAR(150) NULL,
    max_qty      INT UNSIGNED NOT NULL DEFAULT 10,
    sort_order   INT NOT NULL DEFAULT 0,
    is_active    TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Beställningsrader kopplade till ett ärende
-- (namnet kopieras så att historiken finns kvar om artikeln ändras)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS order_lines (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ticket_id   INT UNSIGNED NOT NULL,
    item_id     INT UNSIGNED NULL,
    item_name   VARCHAR(150) NOT NULL,
    group_name  VARCHAR(100) NOT NULL,
    quantity    INT UNSIGNED NOT NULL DEFAULT 1,
    note        TEXT NULL,
    ordered_at  DATETIME NULL,
    ordered_by  INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_order_lines_ticket (ticket_id),
    CONSTRAINT fk_ol_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_ol_item   FOREIGN KEY (item_id)   REFERENCES catalog_items (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Att göra-listor för operatörer.
-- is_personal = 1: operatörens egen lista (bara ägaren är medlem).
-- Gemensamma listor har valfria operatörer som medlemmar.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS todo_lists (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name         VARCHAR(100) NOT NULL,
    owner_id     INT UNSIGNED NOT NULL,
    is_personal  TINYINT(1) NOT NULL DEFAULT 0,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_todo_lists_owner (owner_id),
    CONSTRAINT fk_todo_lists_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS todo_list_members (
    list_id     INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    PRIMARY KEY (list_id, user_id),
    KEY idx_todo_members_user (user_id),
    CONSTRAINT fk_todo_members_list FOREIGN KEY (list_id) REFERENCES todo_lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_todo_members_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS todo_items (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    list_id      INT UNSIGNED NOT NULL,
    title        VARCHAR(255) NOT NULL,
    due_date     DATE NULL,
    assigned_to  INT UNSIGNED NULL,
    ticket_id    INT UNSIGNED NULL,
    created_by   INT UNSIGNED NULL,
    done_at      DATETIME NULL,
    done_by      INT UNSIGNED NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_todo_items_list (list_id),
    KEY idx_todo_items_assigned (assigned_to),
    CONSTRAINT fk_todo_items_list     FOREIGN KEY (list_id)     REFERENCES todo_lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_todo_items_assigned FOREIGN KEY (assigned_to) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_todo_items_ticket   FOREIGN KEY (ticket_id)   REFERENCES tickets (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
    for_managers TINYINT(1) NOT NULL DEFAULT 0,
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

-- ------------------------------------------------------------
-- Misslyckade inloggningar (skydd mot lösenordsgissning)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS login_attempts (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email       VARCHAR(255) NOT NULL,
    ip          VARCHAR(45) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_login_attempts_email (email, created_at),
    KEY idx_login_attempts_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Startdata
-- ------------------------------------------------------------
INSERT INTO categories (name, sort_order) VALUES
    ('Allmänt', 10),
    ('Dator / hårdvara', 20),
    ('Programvara', 30),
    ('Konto / behörighet', 40),
    ('Nätverk', 50),
    ('Skrivare', 60),
    ('Beställning', 70);

INSERT INTO catalog_items (group_name, name, description, needs_note, note_label, max_qty, sort_order) VALUES
    ('Tillbehör',   'Tangentbord och mus',    'Trådlöst kit, svensk layout',               0, NULL,                          5, 10),
    ('Tillbehör',   'Headset',                'USB-headset med mikrofon',                  0, NULL,                          5, 20),
    ('Tillbehör',   'Dockningsstation',       'USB-C docka',                               0, NULL,                          5, 30),
    ('Skärm',       'Skärm 24"',              'Full HD, höj- och sänkbar fot',             0, NULL,                          4, 40),
    ('Skärm',       'Skärm 27"',              'QHD, höj- och sänkbar fot',                 0, NULL,                          4, 50),
    ('Dator',       'Bärbar dator - standard','Standardmodell för kontorsarbete',          1, 'Motivering / ersätter dator', 2, 60),
    ('Dator',       'Stationär dator',        'Standardmodell',                            1, 'Motivering / ersätter dator', 2, 70),
    ('Mobil',       'Mobiltelefon',           'Inklusive abonnemang',                      1, 'Behov av nytt nummer? Porta?', 1, 80),
    ('Behörighet',  'Behörighet till system', 'Ange vilket system och vilken roll',        1, 'System och roll',             1, 90),
    ('Behörighet',  'Åtkomst till mapp / delad yta', 'Ange sökväg eller namn',             1, 'Mapp / sökväg och läs/skriv', 1, 100),
    ('Behörighet',  'Distributionslista / grupp', 'Medlemskap i mail- eller säkerhetsgrupp', 1, 'Gruppens namn',              1, 110),
    ('Programvara', 'Programvara / licens',   'Ange vilken programvara',                   1, 'Programvara',                 1, 120);

INSERT INTO catalog_groups (name, sort_order)
    SELECT group_name, MIN(sort_order) FROM catalog_items GROUP BY group_name;

-- Instruktioner som bara vissa grupper får se. Ingen rad = alla.
CREATE TABLE IF NOT EXISTS kb_article_groups (
    article_id INT UNSIGNED NOT NULL,
    group_id   INT UNSIGNED NOT NULL,
    PRIMARY KEY (article_id, group_id),
    CONSTRAINT fk_kb_groups_article FOREIGN KEY (article_id) REFERENCES kb_articles (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_groups_group   FOREIGN KEY (group_id)   REFERENCES user_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

INSERT INTO settings (k, v) VALUES ('schema_version', '0.97');
