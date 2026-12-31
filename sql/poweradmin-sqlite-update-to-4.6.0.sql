-- Poweradmin schema update to 4.6.0
-- Add the zone_change_requests table and the change approval permissions for
-- the opt-in change approval workflow (approval.enabled). Requests carry a JSON
-- action list that is replayed against the zone once a reviewer approves it.

CREATE TABLE IF NOT EXISTS zone_change_requests (
    id integer PRIMARY KEY,
    zone_id integer NOT NULL,
    zone_name VARCHAR(255) NOT NULL,
    kind VARCHAR(16) NOT NULL,
    status VARCHAR(16) NOT NULL,
    requester_id integer,
    requester_name VARCHAR(64) NOT NULL,
    request_comment TEXT,
    base_serial VARCHAR(32),
    payload TEXT NOT NULL,
    reviewer_id integer,
    reviewer_name VARCHAR(64),
    review_comment TEXT,
    created_at timestamp DEFAULT current_timestamp NOT NULL,
    reviewed_at timestamp,
    applied_at timestamp,
    error TEXT,
    snapshot TEXT
);

CREATE INDEX IF NOT EXISTS idx_zone_change_requests_zone_id ON zone_change_requests(zone_id);
CREATE INDEX IF NOT EXISTS idx_zone_change_requests_status ON zone_change_requests(status);
CREATE INDEX IF NOT EXISTS idx_zone_change_requests_requester_id ON zone_change_requests(requester_id);
CREATE INDEX IF NOT EXISTS idx_zone_change_requests_created_at ON zone_change_requests(created_at);

-- Change approval permissions. No template is granted them automatically;
-- admins opt in through the permission template editor.
INSERT INTO perm_items (name, descr)
SELECT 'zone_change_request_own', 'User is allowed to request changes to zones they own'
WHERE NOT EXISTS (SELECT 1 FROM perm_items WHERE name = 'zone_change_request_own');

INSERT INTO perm_items (name, descr)
SELECT 'zone_change_request_others', 'User is allowed to request changes to any zone'
WHERE NOT EXISTS (SELECT 1 FROM perm_items WHERE name = 'zone_change_request_others');

INSERT INTO perm_items (name, descr)
SELECT 'zone_change_approve_own', 'User is allowed to review change requests for zones they own'
WHERE NOT EXISTS (SELECT 1 FROM perm_items WHERE name = 'zone_change_approve_own');

INSERT INTO perm_items (name, descr)
SELECT 'zone_change_approve_others', 'User is allowed to review change requests for any zone'
WHERE NOT EXISTS (SELECT 1 FROM perm_items WHERE name = 'zone_change_approve_others');

-- Add the edit-as-client permission to databases upgraded from 2.x: 2.2.1 put it in the structure
-- files only, so the 4.1.0 and 4.2.0 Editor grants found nothing. Grant it only where it was missing,
-- and only to the stock Editor templates (name, type and description), not a custom one.
CREATE TEMP TABLE pa_add_client_edit AS
SELECT COUNT(*) = 0 AS missing FROM perm_items WHERE name = 'zone_content_edit_own_as_client';

INSERT INTO perm_items (name, descr)
SELECT 'zone_content_edit_own_as_client', 'User is allowed to edit record, but not SOA and NS.'
WHERE (SELECT missing FROM pa_add_client_edit) = 1;

INSERT INTO perm_templ_items (templ_id, perm_id)
SELECT pt.id, pi.id
FROM perm_templ pt
JOIN perm_items pi ON pi.name = 'zone_content_edit_own_as_client'
WHERE (SELECT missing FROM pa_add_client_edit) = 1
  AND ((pt.name = 'Editor' AND pt.template_type = 'user' AND pt.descr = 'Edit own zone records but cannot modify SOA and NS records.')
    OR (pt.name = 'Editors' AND pt.template_type = 'group' AND pt.descr = 'Edit zone records (no SOA/NS) for group members.'));

DROP TABLE pa_add_client_edit;

-- Databases upgraded from 4.0.0-4.0.4 straight to 4.1.0 or later never got the 4.0.5
-- records_zone_templ primary key (#906). Copying rowid keeps ids, so a re-run changes nothing.
BEGIN TRANSACTION;
CREATE TABLE records_zone_templ_new (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id integer NOT NULL, record_id integer NOT NULL, zone_templ_id integer NOT NULL);
INSERT INTO records_zone_templ_new (id, domain_id, record_id, zone_templ_id)
SELECT rowid, domain_id, record_id, zone_templ_id FROM records_zone_templ;
DROP TABLE records_zone_templ;
ALTER TABLE records_zone_templ_new RENAME TO records_zone_templ;
CREATE INDEX IF NOT EXISTS idx_records_zone_templ_domain_id ON records_zone_templ(domain_id);
CREATE INDEX IF NOT EXISTS idx_records_zone_templ_zone_templ_id ON records_zone_templ(zone_templ_id);
COMMIT;

-- Zone count limit per user and group (#72): NULL uses the dns.default_max_zones_* setting
ALTER TABLE users ADD COLUMN max_zones integer DEFAULT NULL;
ALTER TABLE user_groups ADD COLUMN max_zones INTEGER DEFAULT NULL;

-- Optional record restrictions for API keys (#1379)
ALTER TABLE api_keys ADD COLUMN record_names TEXT NULL;
ALTER TABLE api_keys ADD COLUMN record_types TEXT NULL;
ALTER TABLE api_keys ADD COLUMN acme_only SMALLINT NOT NULL DEFAULT 0;

-- The log pages sort and filter by created_at
CREATE INDEX IF NOT EXISTS idx_log_users_created_at ON log_users(created_at);
CREATE INDEX IF NOT EXISTS idx_log_zones_created_at ON log_zones(created_at);
CREATE INDEX IF NOT EXISTS idx_log_groups_created_at ON log_groups(created_at);

-- Zone templates shared with user groups (#1267)
CREATE TABLE IF NOT EXISTS zone_templ_groups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    zone_templ_id INTEGER NOT NULL,
    group_id INTEGER NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (zone_templ_id, group_id),
    FOREIGN KEY (zone_templ_id) REFERENCES zone_templ(id) ON DELETE CASCADE,
    FOREIGN KEY (group_id) REFERENCES user_groups(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_zone_templ_groups_group ON zone_templ_groups(group_id);

-- Password reset token expiry is now stored and compared in UTC (#1850). Links issued before
-- the upgrade hold local time, so they are retired.
UPDATE password_reset_tokens SET used = 1 WHERE used = 0;

-- Used SAML assertion IDs, so a captured response cannot sign in twice. Times are UTC.
CREATE TABLE IF NOT EXISTS saml_assertion_ids (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    assertion_id VARCHAR(255) NOT NULL UNIQUE,
    not_on_or_after TIMESTAMP NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_saml_assertion_expiry ON saml_assertion_ids(not_on_or_after);

-- Usernames are unique (a rename could collide with another account). Kept last: on data
-- that already holds a name twice this fails with "UNIQUE constraint failed". Find those rows with
--   SELECT username, COUNT(*) FROM users GROUP BY username HAVING COUNT(*) > 1;
-- rename or remove the extra accounts and run this statement again.
CREATE UNIQUE INDEX IF NOT EXISTS idx_users_username ON users(username);

-- Zones left unnamed by older versions get zone_name from the PowerDNS domains table in
-- poweradmin-sqlite-update-to-4.6.0-backfill.sql. Run it after this script when the database
-- holds the PowerDNS tables (SQL backend); SQLite cannot skip a statement on a missing table.
