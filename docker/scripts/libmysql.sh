#!/bin/bash

# Build MySQL SSL command-line options from DB_SSL / DB_SSL_VERIFY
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

# Write MySQL credentials to a private temporary file so the password is never passed
# on the command line, where it is readable until the client scrubs its own arguments.
# Option-file values interpret backslash escapes, so the value is quoted and escaped.
make_mysql_defaults_file() {
    local tmpfile
    tmpfile=$(mktemp)
    chmod 600 "${tmpfile}"
    printf '[client]\npassword="%s"\n' \
        "$(printf '%s' "${DB_PASS:-}" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g')" > "${tmpfile}"
    printf '%s' "${tmpfile}"
}

# One place for the client connection arguments: every MySQL/PostgreSQL call below goes
# through these, so host, port, SSL and credentials cannot drift between call sites.
MYSQL_DEFAULTS_FILE=""
# Must run in the main shell (not a subshell) so the file and its cleanup trap persist
ensure_mysql_defaults_file() {
    if [ -z "${MYSQL_DEFAULTS_FILE}" ]; then
        MYSQL_DEFAULTS_FILE=$(make_mysql_defaults_file)
        # shellcheck disable=SC2064
        trap "rm -f '${MYSQL_DEFAULTS_FILE}'" EXIT
    fi
}

mysql_connection_args() {
    printf '%s\n' "--defaults-file=${MYSQL_DEFAULTS_FILE}"
    build_mysql_ssl_opts
    printf '%s\n' "-h${DB_HOST}"
    [ -n "${DB_PORT:-}" ] && printf '%s\n' "-P${DB_PORT}"
    printf '%s\n' "-u${DB_USER}"
}

mysql_client() { # mysql_client [mysql args...] - runs against DB_NAME
    ensure_mysql_defaults_file
    local -a args
    mapfile -t args < <(mysql_connection_args)
    mysql "${args[@]}" "${DB_NAME}" "$@"
}

mysql_ping() {
    ensure_mysql_defaults_file
    local -a args
    mapfile -t args < <(mysql_connection_args)
    mysqladmin "${args[@]}" ping
}

# Load the Poweradmin schema into an empty MySQL database (parity with SQLite init).
# Idempotent: skips when the users table already exists, so existing data is never touched.
init_mysql_db() {
    [ "${DB_TYPE}" = "mysql" ] || return 0

    # mysqladmin ping succeeds once the server is up, even before credentials are checked
    wait_for_db mysql_ping || true

    # '|| true' keeps a probe failure (DB unreachable / bad credentials) from tripping 'set -e';
    # the empty-result check below turns it into a graceful skip.
    local table_exists
    table_exists=$(mysql_client -sNe \
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$(escape_sql "${DB_NAME}")' AND table_name='users';" 2>/dev/null) || true

    if [ -z "${table_exists}" ]; then
        log "WARNING: Could not reach MySQL database '${DB_NAME}' to verify schema - skipping auto-initialization"
        return 0
    fi

    # Optionally load the PowerDNS schema (domains, records, ...) into an empty database, matching
    # SQLite init. Off by default: most MySQL/PostgreSQL deployments provision the PowerDNS schema
    # separately (dedicated container, DBA) or use the API backend. Set PA_INIT_PDNS_SCHEMA=true to
    # opt in. Skipped when PA_PDNS_DB_NAME points the PowerDNS tables at a separate database.
    local init_pdns_schema
    init_pdns_schema=$(to_php_bool "${PA_INIT_PDNS_SCHEMA:-false}")
    if [ "${init_pdns_schema}" = "true" ] && [ -z "${PA_PDNS_DB_NAME:-}" ]; then
        local pdns_version="${PDNS_VERSION:-49}"
        local pdns_table_exists
        pdns_table_exists=$(mysql_client -sNe \
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$(escape_sql "${DB_NAME}")' AND table_name='domains';" 2>/dev/null) || true
        if [ "${pdns_table_exists}" = "0" ]; then
            local pdns_schema="/app/sql/pdns/${pdns_version}/schema.mysql.sql"
            if [ ! -f "${pdns_schema}" ]; then
                log "WARNING: PowerDNS MySQL schema file for version ${pdns_version} not found, database may not be properly initialized"
            elif mysql_client < "${pdns_schema}"; then
                log "PowerDNS schema (version ${pdns_version}) initialized successfully in MySQL database '${DB_NAME}'"
            else
                log "ERROR: Failed to initialize PowerDNS schema in MySQL database '${DB_NAME}'"
                exit 1
            fi
        fi
    fi

    if [ "${table_exists}" -gt 0 ]; then
        debug_log "Poweradmin schema already present in MySQL database '${DB_NAME}'"
        return 0
    fi

    log "Poweradmin schema not found in database '${DB_NAME}', initializing..."
    if [ ! -f "/app/sql/poweradmin-mysql-db-structure.sql" ]; then
        log "WARNING: Poweradmin MySQL schema file not found, database may not be properly initialized"
        return 0
    fi
    if mysql_client \
            < /app/sql/poweradmin-mysql-db-structure.sql; then
        log "Poweradmin schema initialized successfully in MySQL database '${DB_NAME}'"
    else
        log "ERROR: Failed to initialize Poweradmin schema in MySQL database '${DB_NAME}'"
        exit 1
    fi
}
