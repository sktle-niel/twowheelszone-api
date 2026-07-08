-- 005: meeting type per appointment — online (Google Meet, with the join
-- link emailed to the client) or in-person at the branch.
--   mysql -u root twowheelszone < database/migrations/005_meeting_type.sql

ALTER TABLE contact_messages
    ADD COLUMN meeting_type VARCHAR(10)  NULL AFTER appointment_tz,  -- online | inperson
    ADD COLUMN meeting_link VARCHAR(300) NULL AFTER meeting_type;

ALTER TABLE franchise_applications
    ADD COLUMN meeting_type VARCHAR(10)  NULL AFTER appointment_tz,
    ADD COLUMN meeting_link VARCHAR(300) NULL AFTER meeting_type;
