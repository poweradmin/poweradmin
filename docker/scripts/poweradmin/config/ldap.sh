#!/bin/bash
# Render LDAP settings as PHP on stdout using libvalues.sh.

########################
# LDAP, logging and application settings.
# Output: PHP array entries on stdout.
########################
render_ldap_config() {
    cat <<EOF || return 1
    'ldap' => [
        'enabled' => $(to_php_bool "${PA_LDAP_ENABLED:-false}"),
        'debug' => $(to_php_bool "${PA_LDAP_DEBUG:-false}"),
        'uri' => $(php_sq "${PA_LDAP_URI:-}"),
        'base_dn' => $(php_sq "${PA_LDAP_BASE_DN:-}"),
        'bind_dn' => $(php_sq "${PA_LDAP_BIND_DN:-}"),
        'bind_password' => $(php_sq "${PA_LDAP_BIND_PASSWORD:-}"),
        'user_attribute' => $(php_sq "${PA_LDAP_USER_ATTRIBUTE:-uid}"),
        'protocol_version' => $(php_num PA_LDAP_PROTOCOL_VERSION "${PA_LDAP_PROTOCOL_VERSION:-3}" 3),
        'search_filter' => $(php_sq "${PA_LDAP_SEARCH_FILTER:-}"),
        'sync_user_info' => $(to_php_bool "${PA_LDAP_SYNC_USER_INFO:-false}"),
        'fullname_attribute' => $(php_sq "${PA_LDAP_FULLNAME_ATTRIBUTE:-displayName}"),
        'email_attribute' => $(php_sq "${PA_LDAP_EMAIL_ATTRIBUTE:-mail}"),
        'auto_provision' => $(to_php_bool "${PA_LDAP_AUTO_PROVISION:-false}"),
        'allow_superuser_provisioning' => $(to_php_bool "${PA_LDAP_ALLOW_SUPERUSER_PROVISIONING:-false}"),
        'default_permission_template' => $(php_sq "${PA_LDAP_DEFAULT_PERMISSION_TEMPLATE:-Guest}"),
        'groups_attribute' => $(php_sq "${PA_LDAP_GROUPS_ATTRIBUTE:-memberOf}"),
        'permission_template_mapping' => [$(parse_mapping "${PA_LDAP_PERMISSION_TEMPLATE_MAPPING:-}" dn)],
        'group_mapping' => [$(parse_mapping "${PA_LDAP_GROUP_MAPPING:-}" dn)],
        'session_cache_timeout' => $(php_num PA_LDAP_SESSION_CACHE_TIMEOUT "${PA_LDAP_SESSION_CACHE_TIMEOUT:-300}" 300),
    ],
    'logging' => [
        'type' => $(php_sq "${PA_LOGGING_TYPE:-null}"),
        'level' => $(php_sq "${PA_LOGGING_LEVEL:-info}"),
        'database_enabled' => $(to_php_bool "${PA_LOGGING_DATABASE_ENABLED:-false}"),
        'syslog_enabled' => $(to_php_bool "${PA_LOGGING_SYSLOG_ENABLED:-false}"),
        'syslog_identity' => $(php_sq "${PA_LOGGING_SYSLOG_IDENTITY:-poweradmin}"),
        'syslog_facility' => $(php_log_facility PA_LOGGING_SYSLOG_FACILITY "${PA_LOGGING_SYSLOG_FACILITY:-LOG_USER}" LOG_USER),
        'require_change_comment' => $(to_php_bool "${PA_LOGGING_REQUIRE_CHANGE_COMMENT:-false}"),
        'api_request_logging' => $(to_php_bool "${PA_LOGGING_API_REQUEST_LOGGING:-false}"),
        'api_log_retention_days' => $(php_num PA_LOGGING_API_LOG_RETENTION_DAYS "${PA_LOGGING_API_LOG_RETENTION_DAYS:-0}" 0),
    ],
    'misc' => [
        'display_stats' => $(to_php_bool "${PA_DISPLAY_STATS:-false}"),
        'timezone' => $(php_sq "${PA_TIMEZONE:-UTC}"),
        'record_comments_sync' => $(to_php_bool "${PA_RECORD_COMMENTS_SYNC:-false}"),
        'edit_conflict_resolution' => $(php_sq "${PA_EDIT_CONFLICT_RESOLUTION:-last_writer_wins}"),
        'display_errors' => $(to_php_bool "${PA_DISPLAY_ERRORS:-false}"),
        'show_generated_passwords' => $(to_php_bool "${PA_SHOW_GENERATED_PASSWORDS:-true}"),
        'template_cache' => $(to_php_bool "${PA_TEMPLATE_CACHE:-false}"),
        'template_cache_path' => $(php_sq "${PA_TEMPLATE_CACHE_PATH:-}"),
    ],
EOF
}
