-- 006: meeting duration — the admin picks how long the meeting will run
-- (30/60/90/120 minutes) when scheduling. Used to compute suggested time
-- slots and to detect real overlaps between bookings of different lengths.
--   mysql -u root twowheelszone < database/migrations/006_meeting_duration.sql

ALTER TABLE contact_messages
    ADD COLUMN duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60 AFTER meeting_link;

ALTER TABLE franchise_applications
    ADD COLUMN duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60 AFTER meeting_link;
