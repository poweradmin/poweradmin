#!/bin/bash
# Render remote user settings as PHP on stdout using libvalues.sh.

########################
# Remote user mappings and optional modules.
# Output: PHP array entries on stdout.
########################
render_remote_user_config() {
    cat <<EOF || return 1
    'remote_user' => [
        'enabled' => $(to_php_bool "${PA_REMOTE_USER_ENABLED:-false}"),
        'server_variable' => $(php_sq "${PA_REMOTE_USER_SERVER_VARIABLE:-REMOTE_USER}"),
        'header' => $(php_sq "${PA_REMOTE_USER_HEADER:-}"),
        'trusted_proxies' => $(php_str_array "${PA_REMOTE_USER_TRUSTED_PROXIES:-}"),
        'strip_realm' => $(to_php_bool "${PA_REMOTE_USER_STRIP_REALM:-false}"),
        'email_attribute' => $(php_sq "${PA_REMOTE_USER_EMAIL_ATTRIBUTE:-}"),
        'name_attribute' => $(php_sq "${PA_REMOTE_USER_NAME_ATTRIBUTE:-}"),
        'groups_attribute' => $(php_sq "${PA_REMOTE_USER_GROUPS_ATTRIBUTE:-}"),
        'groups_separator' => $(php_sq "${PA_REMOTE_USER_GROUPS_SEPARATOR:-,}"),
        'logout_url' => $(php_sq "${PA_REMOTE_USER_LOGOUT_URL:-}"),
        'hide_login_form' => $(to_php_bool "${PA_REMOTE_USER_HIDE_LOGIN_FORM:-false}"),
        'auto_provision' => $(to_php_bool "${PA_REMOTE_USER_AUTO_PROVISION:-true}"),
        'allow_superuser_provisioning' => $(to_php_bool "${PA_REMOTE_USER_ALLOW_SUPERUSER_PROVISIONING:-false}"),
        'sync_user_info' => $(to_php_bool "${PA_REMOTE_USER_SYNC_USER_INFO:-true}"),
        'default_permission_template' => $(php_sq "${PA_REMOTE_USER_DEFAULT_PERMISSION_TEMPLATE:-Guest}"),
        'permission_template_mapping' => [$(parse_mapping "${PA_REMOTE_USER_PERMISSION_TEMPLATE_MAPPING:-}")],
        'group_mapping' => [$(parse_mapping "${PA_REMOTE_USER_GROUP_MAPPING:-}")],
    ],
    'modules' => [
        'csv_export' => [
            'enabled' => $(to_php_bool "${PA_MODULE_CSV_EXPORT_ENABLED:-true}"),
        ],
        'zone_import_export' => [
            'enabled' => $(to_php_bool "${PA_MODULE_ZONE_IMPORT_EXPORT_ENABLED:-false}"),
            'auto_ttl_value' => $(php_num PA_MODULE_ZONE_IMPORT_EXPORT_AUTO_TTL "${PA_MODULE_ZONE_IMPORT_EXPORT_AUTO_TTL:-300}" 300),
            'max_file_size' => $(php_num PA_MODULE_ZONE_IMPORT_EXPORT_MAX_FILE_SIZE "${PA_MODULE_ZONE_IMPORT_EXPORT_MAX_FILE_SIZE:-1048576}" 1048576),
        ],
        'whois' => [
            'enabled' => $(to_php_bool "${PA_MODULE_WHOIS_ENABLED:-false}"),
            'default_server' => $(php_sq "${PA_MODULE_WHOIS_DEFAULT_SERVER:-}"),
            'custom_servers' => [$(parse_mapping "${PA_MODULE_WHOIS_CUSTOM_SERVERS:-}")],
            'socket_timeout' => $(php_num PA_MODULE_WHOIS_SOCKET_TIMEOUT "${PA_MODULE_WHOIS_SOCKET_TIMEOUT:-10}" 10),
            'restrict_to_admin' => $(to_php_bool "${PA_MODULE_WHOIS_RESTRICT_TO_ADMIN:-true}"),
        ],
        'rdap' => [
            'enabled' => $(to_php_bool "${PA_MODULE_RDAP_ENABLED:-false}"),
            'default_server' => $(php_sq "${PA_MODULE_RDAP_DEFAULT_SERVER:-}"),
            'custom_servers' => [$(parse_mapping "${PA_MODULE_RDAP_CUSTOM_SERVERS:-}")],
            'request_timeout' => $(php_num PA_MODULE_RDAP_REQUEST_TIMEOUT "${PA_MODULE_RDAP_REQUEST_TIMEOUT:-10}" 10),
            'restrict_to_admin' => $(to_php_bool "${PA_MODULE_RDAP_RESTRICT_TO_ADMIN:-true}"),
        ],
        'email_previews' => [
            'enabled' => $(to_php_bool "${PA_MODULE_EMAIL_PREVIEWS_ENABLED:-false}"),
            'restrict_to_admin' => $(to_php_bool "${PA_MODULE_EMAIL_PREVIEWS_RESTRICT_TO_ADMIN:-true}"),
        ],
        'dns_wizards' => [
            'enabled' => $(to_php_bool "${PA_MODULE_DNS_WIZARDS_ENABLED:-false}"),
            'available_types' => $(php_str_array "${PA_MODULE_DNS_WIZARDS_TYPES:-DMARC,SPF,DKIM,CAA,TLSA,SRV}"),
        ],
    ],
EOF
}
