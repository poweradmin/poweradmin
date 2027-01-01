#!/bin/bash
# Render API settings as PHP on stdout using libvalues.sh.

########################
# API access, health probes, metrics and PowerDNS connectivity.
# Output: PHP array entries on stdout.
########################
render_api_config() {
    cat <<EOF || return 1
    'api' => [
        'enabled' => $(to_php_bool "${PA_API_ENABLED:-false}"),
        'basic_auth_enabled' => $(to_php_bool "${PA_API_BASIC_AUTH_ENABLED:-false}"),
        'basic_auth_realm' => $(php_sq "${PA_API_BASIC_AUTH_REALM:-Poweradmin API}"),
        'docs_enabled' => $(to_php_bool "${PA_API_DOCS_ENABLED:-false}"),
        'max_keys_per_user' => $(php_num PA_API_MAX_KEYS_PER_USER "${PA_API_MAX_KEYS_PER_USER:-5}" 5),
        'bulk_max_operations' => $(php_num PA_API_BULK_MAX_OPERATIONS "${PA_API_BULK_MAX_OPERATIONS:-1000}" 1000),
    ],
    'health' => [
        'enabled' => $(to_php_bool "${PA_HEALTH_ENABLED:-false}"),
        'ping_enabled' => $(to_php_bool "${PA_HEALTH_PING_ENABLED:-false}"),
        'db_timeout' => $(php_num PA_HEALTH_DB_TIMEOUT "${PA_HEALTH_DB_TIMEOUT:-2}" 2),
        'pdns_timeout' => $(php_num PA_HEALTH_PDNS_TIMEOUT "${PA_HEALTH_PDNS_TIMEOUT:-2}" 2),
        'token' => $(php_sq "${PA_HEALTH_TOKEN:-}"),
        'cache_seconds' => $(php_num PA_HEALTH_CACHE_SECONDS "${PA_HEALTH_CACHE_SECONDS:-0}" 0),
    ],
    'metrics' => [
        'enabled' => $(to_php_bool "${PA_METRICS_ENABLED:-false}"),
        'require_auth' => $(to_php_bool "${PA_METRICS_REQUIRE_AUTH:-true}"),
        'count_records' => $(to_php_bool "${PA_METRICS_COUNT_RECORDS:-false}"),
    ],
    'user_agreement' => [
        'enabled' => $(to_php_bool "${PA_USER_AGREEMENT_ENABLED:-false}"),
        'current_version' => $(php_sq "${PA_USER_AGREEMENT_VERSION:-1.0}"),
        'require_on_version_change' => $(to_php_bool "${PA_USER_AGREEMENT_REQUIRE_ON_CHANGE:-true}"),
    ],
    'pdns_api' => [
        'display_name' => $(php_sq "${PA_PDNS_DISPLAY_NAME:-PowerDNS}"),
        'url' => $(php_sq "${PA_PDNS_API_URL:-}"),
        'key' => $(php_sq "${PA_PDNS_API_KEY:-}"),
        'server_name' => $(php_sq "${PA_PDNS_SERVER_NAME:-localhost}"),
        'timeout' => $(php_num PA_PDNS_API_TIMEOUT "${PA_PDNS_API_TIMEOUT:-10}" 10),
        'large_zone_threshold' => $(php_uint PA_PDNS_API_LARGE_ZONE_THRESHOLD "${PA_PDNS_API_LARGE_ZONE_THRESHOLD:-0}" 0),
        'large_zones' => $(php_str_array "${PA_PDNS_API_LARGE_ZONES:-}"),
        'webserver_username' => $(php_sq "${PA_PDNS_WEBSERVER_USERNAME:-}"),
        'webserver_password' => $(php_sq "${PA_PDNS_WEBSERVER_PASSWORD:-}"),
    ],
EOF
}
