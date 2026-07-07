-- 001: inquiry status + appointments, and the admin-auth support tables.
-- Run once on an existing database:
--   mysql -u root twowheelszone < database/migrations/001_status_admin.sql
-- (Fresh installs just run database/schema.sql, which already includes all of this.)

-- Status flow: new -> contacted -> scheduled -> completed (or closed).
-- Appointments are stored as a UTC instant + the client's IANA timezone, so
-- the same moment can be shown in the client's local time AND Philippine time.
ALTER TABLE contact_messages
    ADD COLUMN status          VARCHAR(20)  NOT NULL DEFAULT 'new' AFTER emailed,
    ADD COLUMN appointment_utc DATETIME     NULL AFTER status,
    ADD COLUMN appointment_tz  VARCHAR(64)  NULL AFTER appointment_utc,
    ADD KEY idx_contact_status (status);

ALTER TABLE franchise_applications
    ADD COLUMN status          VARCHAR(20)  NOT NULL DEFAULT 'new' AFTER emailed,
    ADD COLUMN appointment_utc DATETIME     NULL AFTER status,
    ADD COLUMN appointment_tz  VARCHAR(64)  NULL AFTER appointment_utc,
    ADD KEY idx_franchise_status (status);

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

-- Generic sliding-window rate-limit hits (status lookups, per-account login caps).
CREATE TABLE IF NOT EXISTS rate_hits (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    bucket     VARCHAR(32)  NOT NULL,
    key_hash   CHAR(64)     NOT NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rate_bucket_key_created (bucket, key_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
