#!/bin/bash
# Render database settings as PHP on stdout using libvalues.sh.

########################
# Database connection and TLS options.
# Output: PHP array entries on stdout.
########################
render_database_config() {
    cat <<EOF || return 1
    'database' => [
        'type' => $(php_sq "${DB_TYPE}"),
        'host' => $(php_sq "${DB_HOST:-}"),
        'port' => $(php_sq "${DB_PORT:-}"),
        'user' => $(php_sq "${DB_USER:-}"),
        'password' => $(php_sq "${DB_PASS:-}"),
        'name' => $(php_sq "${DB_NAME:-}"),
        'file' => $(php_sq "${DB_FILE:-$DEFAULT_DB_FILE}"),
        'charset' => $(php_sq "${DB_CHARSET:-latin1}"),
        'pdns_db_name' => $(php_sq "${PA_PDNS_DB_NAME:-}"),
        'sqlite_wal' => $(to_php_bool "${DB_SQLITE_WAL:-true}"),
        'ssl' => $(to_php_bool "${DB_SSL:-false}"),
        'ssl_verify' => $(to_php_bool "${DB_SSL_VERIFY:-false}"),
        'ssl_ca' => $(php_sq "${DB_SSL_CA:-}"),
        'ssl_key' => $(php_sq "${DB_SSL_KEY:-}"),
        'ssl_cert' => $(php_sq "${DB_SSL_CERT:-}"),
    ],
EOF
}
