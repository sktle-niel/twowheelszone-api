-- Two Wheels Zone API schema.
-- Run once:  mysql -u root twowheelszone < database/schema.sql
-- (create the database first: CREATE DATABASE twowheelszone;)
--
-- Both tables double as the rate-limit source: the API counts recent rows per
-- ip_hash / email with the indexes below, so no extra throttle table is needed
-- and blocked requests never write anything.

CREATE TABLE IF NOT EXISTS contact_messages (
    id          INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    reference   CHAR(10)         NOT NULL,                -- public id, e.g. TWZ-7G2K9Q
    name        VARCHAR(120)     NOT NULL,
    email       VARCHAR(160)     NOT NULL,                -- stored lowercased
    country     CHAR(2)          NOT NULL DEFAULT 'PH',
    dial        VARCHAR(8)       NOT NULL,
    mobile      VARCHAR(20)      NOT NULL,
    subject     VARCHAR(160)     NOT NULL,
    message     TEXT             NOT NULL,
    ip_hash     CHAR(64)         NULL,                    -- salted SHA-256; nulled by bin/cleanup.php
    user_agent  VARCHAR(255)     NULL,
    emailed     TINYINT(1)       NOT NULL DEFAULT 0,
    status      VARCHAR(20)      NOT NULL DEFAULT 'new',  -- new | contacted | scheduled | completed | closed
    viewed      TINYINT(1)       NOT NULL DEFAULT 0,      -- admin has opened this inquiry
    appointment_utc DATETIME     NULL,                    -- UTC instant of the scheduled call
    appointment_tz  VARCHAR(64)  NULL,                    -- client's IANA timezone (e.g. Asia/Dubai)
    meeting_type VARCHAR(10)     NULL,                    -- online | inperson
    meeting_link VARCHAR(300)    NULL,                    -- Google Meet link (online only)
    duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60, -- 30 | 60 | 90 | 120
    reminder_day_sent  TINYINT(1) NOT NULL DEFAULT 0,     -- "tomorrow" reminder emailed
    reminder_soon_sent TINYINT(1) NOT NULL DEFAULT 0,     -- "starting soon" reminder emailed
    created_at  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_contact_reference (reference),
    KEY idx_contact_email_created (email, created_at),
    KEY idx_contact_ip_created (ip_hash, created_at),
    KEY idx_contact_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS franchise_applications (
    id           INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    reference    CHAR(10)        NOT NULL,
    amount       INT UNSIGNED    NOT NULL,                -- pesos, min 1,200,000
    name         VARCHAR(120)    NOT NULL,
    email        VARCHAR(160)    NOT NULL,                -- stored lowercased
    country      CHAR(2)         NOT NULL DEFAULT 'PH',
    dial         VARCHAR(8)      NOT NULL,
    mobile       VARCHAR(20)     NOT NULL,
    location     VARCHAR(160)    NOT NULL,
    income       VARCHAR(40)     NOT NULL,                -- business-owner | employed-professional | ofw | other
    other_source VARCHAR(160)    NULL,
    find_us      VARCHAR(40)     NULL,                    -- internet | social-media | referral | advertisement | other
    message      TEXT            NULL,
    ip_hash      CHAR(64)        NULL,
    user_agent   VARCHAR(255)    NULL,
    emailed      TINYINT(1)      NOT NULL DEFAULT 0,
    status       VARCHAR(20)     NOT NULL DEFAULT 'new',  -- new | contacted | scheduled | completed | closed
    viewed       TINYINT(1)      NOT NULL DEFAULT 0,      -- admin has opened this inquiry
    appointment_utc DATETIME     NULL,                    -- UTC instant of the scheduled call
    appointment_tz  VARCHAR(64)  NULL,                    -- client's IANA timezone (e.g. Asia/Dubai)
    meeting_type VARCHAR(10)     NULL,                    -- online | inperson
    meeting_link VARCHAR(300)    NULL,                    -- Google Meet link (online only)
    duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60, -- 30 | 60 | 90 | 120
    reminder_day_sent  TINYINT(1) NOT NULL DEFAULT 0,     -- "tomorrow" reminder emailed
    reminder_soon_sent TINYINT(1) NOT NULL DEFAULT 0,     -- "starting soon" reminder emailed
    created_at   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_franchise_reference (reference),
    KEY idx_franchise_email_created (email, created_at),
    KEY idx_franchise_ip_created (ip_hash, created_at),
    KEY idx_franchise_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Admin auth support (see database/migrations/001_status_admin.sql) ──

-- Admin sessions: opaque bearer tokens stored only as SHA-256 hashes.
CREATE TABLE IF NOT EXISTS sessions (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    token_hash CHAR(64)     NOT NULL,
    expires_at DATETIME     NOT NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sessions_token (token_hash),
    KEY idx_sessions_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Failed/successful login attempts (per-IP brute-force guard).
CREATE TABLE IF NOT EXISTS login_attempts (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip_hash    CHAR(64)     NOT NULL,
    success    TINYINT(1)   NOT NULL DEFAULT 0,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_login_ip_created (ip_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Editable key/value settings (admin Account page: login email + password
-- hash; the email doubles as the inquiry-notification destination).
CREATE TABLE IF NOT EXISTS app_settings (
    name       VARCHAR(64)  NOT NULL,
    value      TEXT         NOT NULL,
    updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Generic sliding-window rate-limit hits (status lookups, per-account login caps).
CREATE TABLE IF NOT EXISTS rate_hits (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    bucket     VARCHAR(32)  NOT NULL,
    key_hash   CHAR(64)     NOT NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rate_bucket_key_created (bucket, key_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
