-- Poweradmin schema update to 4.7.0
-- Historical entries have no reliable source. Standalone changes have no changeset.

ALTER TABLE log_changesets ADD COLUMN `source` varchar(12) DEFAULT NULL;
ALTER TABLE log_changesets ADD COLUMN `api_key_id` integer DEFAULT NULL;
ALTER TABLE log_changesets ADD COLUMN `login_method` varchar(24) DEFAULT NULL;

ALTER TABLE log_record_changes ADD COLUMN `source` varchar(12) DEFAULT NULL;
ALTER TABLE log_record_changes ADD COLUMN `api_key_id` integer DEFAULT NULL;
ALTER TABLE log_record_changes ADD COLUMN `login_method` varchar(24) DEFAULT NULL;
