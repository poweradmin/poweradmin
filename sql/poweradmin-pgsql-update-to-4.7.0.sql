-- API-key permission templates (existing keys retain their owner's permissions).
ALTER TABLE perm_templ DROP CONSTRAINT IF EXISTS perm_templ_template_type_check;
ALTER TABLE perm_templ ADD CONSTRAINT perm_templ_template_type_check CHECK (template_type IN ('user', 'group', 'api_key'));
ALTER TABLE api_keys ADD COLUMN IF NOT EXISTS permission_template_id INTEGER REFERENCES perm_templ(id) ON DELETE RESTRICT;
