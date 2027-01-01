#!/bin/bash
# Shared variables are consumed by the other startup modules.
# shellcheck disable=SC2034
# Image paths shared by setup, command execution and the independent health probe.
# Requires: libsecrets.sh and liblog.sh during setup only.

readonly SQL_DIR=/app/sql
readonly DEFAULT_PDNS_VERSION=49
readonly CADDY_DIR=/var/caddy
readonly FRANKENPHP_BIN=/usr/local/bin/frankenphp
readonly CA_CERT_FILE=/usr/local/share/ca-certificates/custom-ca.crt
readonly DB_DIR=/db
readonly DEFAULT_DB_FILE="$DB_DIR/pdns.db"
readonly DEFAULT_CONFIG_DIR=/app/config
readonly BUNDLED_DEFAULTS=/usr/local/share/settings.defaults.php
readonly CADDY_FILE=/etc/caddy/Caddyfile
readonly SERVER_PORT_FILE=/tmp/.server_port
readonly HEALTH_PATH_FILE=/tmp/.health_path
readonly DEFAULT_PORT=80
readonly UNPRIVILEGED_PORT=8080

########################
# Resolve paths after loading secrets because PA_CONFIG_PATH can come from a file.
# Globals: CONFIG_FILE, IS_ROOT and SERVER_PORT are used by later stages.
########################
poweradmin_load_environment() {
    process_secret_files
    CONFIG_FILE="${PA_CONFIG_PATH:-$DEFAULT_CONFIG_DIR/settings.php}"

    if (( EUID == 0 )); then
        IS_ROOT=true
        info "Running as root - will drop privileges after setup"
    else
        IS_ROOT=false
        export SERVER_PORT="${SERVER_PORT:-$UNPRIVILEGED_PORT}"
        info "Running as non-root (UID $EUID) on port $SERVER_PORT"
    fi
}
