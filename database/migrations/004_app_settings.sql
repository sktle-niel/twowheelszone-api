-- 004: editable key/value settings — the admin Account page stores the
-- login email + password hash here (falls back to .env when absent). The
-- admin_email setting is also where inquiry notifications get sent.
--   mysql -u root twowheelszone < database/migrations/004_app_settings.sql

CREATE TABLE IF NOT EXISTS app_settings (
    name       VARCHAR(64)  NOT NULL,
    value      TEXT         NOT NULL,
    updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
