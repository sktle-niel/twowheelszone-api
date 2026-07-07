-- 002: "seen by admin" flag — powers the green new-inquiry indicator in the
-- dashboard. Set to 1 the first time the admin expands the inquiry.
--   mysql -u root twowheelszone < database/migrations/002_viewed_flag.sql

ALTER TABLE contact_messages
    ADD COLUMN viewed TINYINT(1) NOT NULL DEFAULT 0 AFTER status;

ALTER TABLE franchise_applications
    ADD COLUMN viewed TINYINT(1) NOT NULL DEFAULT 0 AFTER status;
