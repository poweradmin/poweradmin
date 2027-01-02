-- API-key permission templates (existing keys retain their owner's permissions).
ALTER TABLE perm_templ MODIFY template_type ENUM('user','group','api_key') NOT NULL DEFAULT 'user';
SET @has_key_template = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'api_keys' AND column_name = 'permission_template_id');
SET @repair = IF(@has_key_template = 0, 'ALTER TABLE api_keys ADD COLUMN permission_template_id INT DEFAULT NULL, ADD CONSTRAINT fk_api_keys_permission_template FOREIGN KEY (permission_template_id) REFERENCES perm_templ(id) ON DELETE RESTRICT', 'SELECT 1');
PREPARE stmt FROM @repair;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
