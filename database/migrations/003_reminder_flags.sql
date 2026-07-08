-- 003: appointment-reminder bookkeeping. bin/reminders.php (cron) sends a
-- "tomorrow" reminder and a "starting soon" reminder to both the client and
-- the owner; these flags stop duplicates and reset on reschedule.
--   mysql -u root twowheelszone < database/migrations/003_reminder_flags.sql

ALTER TABLE contact_messages
    ADD COLUMN reminder_day_sent  TINYINT(1) NOT NULL DEFAULT 0 AFTER appointment_tz,
    ADD COLUMN reminder_soon_sent TINYINT(1) NOT NULL DEFAULT 0 AFTER reminder_day_sent;

ALTER TABLE franchise_applications
    ADD COLUMN reminder_day_sent  TINYINT(1) NOT NULL DEFAULT 0 AFTER appointment_tz,
    ADD COLUMN reminder_soon_sent TINYINT(1) NOT NULL DEFAULT 0 AFTER reminder_day_sent;
