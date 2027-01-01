#!/bin/bash
# Use the same connection options for readiness, schema and admin operations.
# Requires: libdatabase.sh, libvalues.sh and MariaDB clients.

########################
# Build MySQL SSL command-line options from DB_SSL / DB_SSL_VERIFY
########################
build_mysql_ssl_opts() {
    local db_ssl
    db_ssl=$(to_php_bool "${DB_SSL:-false}")
    local db_ssl_verify
    db_ssl_verify=$(to_php_bool "${DB_SSL_VERIFY:-false}")
    if [ "$db_ssl" != "true" ]; then
        echo "--skip-ssl"
    elif [ "$db_ssl_verify" != "true" ]; then
        echo "--skip-ssl-verify-server-cert"
    fi
}

########################
# Write MySQL credentials to a private temporary file so the password is never passed
# on the command line, where it is readable until the client scrubs its own arguments.
# Option-file values interpret backslash escapes, so the value is quoted and escaped.
########################
make_mysql_defaults_file() {
    local tmpfile
    tmpfile=$(mktemp)
    chmod 600 "${tmpfile}"
    printf '[client]\npassword="%s"\n' \
        "$(printf '%s' "${DB_PASS:-}" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g')" > "${tmpfile}"
    printf '%s' "${tmpfile}"
}

MYSQL_DEFAULTS_FILE=""

########################
# Called both on startup failure and immediately before exec.
########################
cleanup_mysql_defaults_file() {
    if [[ -n "$MYSQL_DEFAULTS_FILE" ]]; then
        rm -f "$MYSQL_DEFAULTS_FILE"
        MYSQL_DEFAULTS_FILE=""
    fi
}

########################
# Run in the main shell so clients in command substitutions reuse the file.
########################
ensure_mysql_defaults_file() {
    if [ -z "${MYSQL_DEFAULTS_FILE}" ]; then
        MYSQL_DEFAULTS_FILE=$(make_mysql_defaults_file)
        trap cleanup_mysql_defaults_file EXIT
    fi
}

########################
# Print one argument per line for mapfile. The defaults file must come first.
########################
mysql_connection_args() {
    printf '%s\n' "--defaults-file=${MYSQL_DEFAULTS_FILE}"
    build_mysql_ssl_opts
    printf '%s\n' "-h${DB_HOST}"
    [ -n "${DB_PORT:-}" ] && printf '%s\n' "-P${DB_PORT}"
    printf '%s\n' "-u${DB_USER}"
}

########################
# Arguments: additional mysql options for DB_NAME.
########################
mysql_client() {
    ensure_mysql_defaults_file
    local -a args
    mapfile -t args < <(mysql_connection_args)
    mysql "${args[@]}" "${DB_NAME}" "$@"
}

########################
# Probe the server with the same connection options as the schema loader.
########################
mysql_ping() {
    ensure_mysql_defaults_file
    local -a args
    mapfile -t args < <(mysql_connection_args)
    mysqladmin "${args[@]}" ping
}

########################
# Only provision PowerDNS on explicit opt-in and in the same database.
# A separate PowerDNS schema belongs to its own deployment.
########################
init_mysql_pdns_schema() {
    [[ -z "${PA_PDNS_DB_NAME:-}" ]] || return 0
    [[ "$(to_php_bool "${PA_INIT_PDNS_SCHEMA:-false}")" == true ]] || return 0

    local pdns_version="${PDNS_VERSION:-$DEFAULT_PDNS_VERSION}"
    local pdns_table_exists
    pdns_table_exists=$(mysql_client -sNe \
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$(escape_sql "${DB_NAME}")' AND table_name='domains';" 2>/dev/null) || true
    [[ "$pdns_table_exists" == 0 ]] || return 0

    local pdns_schema="$SQL_DIR/pdns/${pdns_version}/schema.mysql.sql"
    if [ ! -f "${pdns_schema}" ]; then
        warn "PowerDNS MySQL schema file for version ${pdns_version} not found, database may not be properly initialized"
    elif mysql_client < "${pdns_schema}"; then
        info "PowerDNS schema (version ${pdns_version}) initialized successfully in MySQL database '${DB_NAME}'"
    else
        error "Failed to initialize PowerDNS schema in MySQL database '${DB_NAME}'"
        return 1
    fi
}

########################
# Bootstrap MySQL only when the users table is absent.
# Globals: DB_* connection options and schema initialization flags.
########################
init_mysql_db() {
    [ "${DB_TYPE}" = "mysql" ] || return 0

    # mysqladmin ping succeeds once the server is up, even before credentials are checked
    wait_for_db mysql_ping || true

    # A failed probe skips bootstrap so an existing deployment can still start.
    local table_exists
    table_exists=$(mysql_client -sNe \
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$(escape_sql "${DB_NAME}")' AND table_name='users';" 2>/dev/null) || true

    if [ -z "${table_exists}" ]; then
        warn "Could not reach MySQL database '${DB_NAME}' to verify schema - skipping auto-initialization"
        return 0
    fi

    init_mysql_pdns_schema

    if [ "${table_exists}" -gt 0 ]; then
        debug "Poweradmin schema already present in MySQL database '${DB_NAME}'"
        return 0
    fi

    info "Poweradmin schema not found in database '${DB_NAME}', initializing..."
    if [ ! -f "$SQL_DIR/poweradmin-mysql-db-structure.sql" ]; then
        warn "Poweradmin MySQL schema file not found, database may not be properly initialized"
        return 0
    fi
    if mysql_client \
            < "$SQL_DIR/poweradmin-mysql-db-structure.sql"; then
        info "Poweradmin schema initialized successfully in MySQL database '${DB_NAME}'"
    else
        error "Failed to initialize Poweradmin schema in MySQL database '${DB_NAME}'"
        return 1
    fi
}
