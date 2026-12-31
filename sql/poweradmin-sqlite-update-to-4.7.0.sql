-- API-key permission templates. Preserve template ids and group references.
PRAGMA foreign_keys = OFF;
BEGIN TRANSACTION;
CREATE TABLE perm_templ_api_key_new (id INTEGER PRIMARY KEY, name VARCHAR(128) NOT NULL, descr VARCHAR(1024) NOT NULL, template_type VARCHAR(10) NOT NULL DEFAULT 'user', CHECK(template_type IN ('user', 'group', 'api_key')));
INSERT INTO perm_templ_api_key_new (id, name, descr, template_type) SELECT id, name, descr, template_type FROM perm_templ;
DROP TABLE perm_templ;
ALTER TABLE perm_templ_api_key_new RENAME TO perm_templ;
ALTER TABLE api_keys ADD COLUMN permission_template_id INTEGER REFERENCES perm_templ(id) ON DELETE RESTRICT;
COMMIT;
PRAGMA foreign_keys = ON;
