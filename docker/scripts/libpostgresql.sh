#!/bin/bash

psql_client() { # psql_client [psql args...]
    local -a port_opt=()
    [ -n "${DB_PORT:-}" ] && port_opt=(-p "${DB_PORT}")
    PGPASSWORD="${DB_PASS}" psql -h "${DB_HOST}" "${port_opt[@]}" -U "${DB_USER}" -d "${DB_NAME}" "$@"
}

pg_ready() {
    local -a port_opt=()
    [ -n "${DB_PORT:-}" ] && port_opt=(-p "${DB_PORT}")
    pg_isready -h "${DB_HOST}" "${port_opt[@]}" -U "${DB_USER}" -d "${DB_NAME}" -q
}

# Load the Poweradmin schema into an empty PostgreSQL database (parity with SQLite init).
# Idempotent: skips when the users table already exists, so existing data is never touched.
init_pgsql_db() {
    [ "${DB_TYPE}" = "pgsql" ] || return 0

    wait_for_db pg_ready || true

    # '|| true' keeps a probe failure (DB unreachable / bad credentials) from tripping 'set -e';
    # the empty-result check below turns it into a graceful skip.
    local table_exists
    table_exists=$(psql_client -tAc \
        "SELECT to_regclass('public.users') IS NOT NULL;" 2>/dev/null) || true

    if [ -z "${table_exists}" ]; then
        log "WARNING: Could not reach PostgreSQL database '${DB_NAME}' to verify schema - skipping auto-initialization"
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
        pdns_table_exists=$(psql_client -tAc \
            "SELECT to_regclass('public.domains') IS NOT NULL;" 2>/dev/null) || true
        if [ "${pdns_table_exists}" = "f" ]; then
            local pdns_schema="/app/sql/pdns/${pdns_version}/schema.pgsql.sql"
            if [ ! -f "${pdns_schema}" ]; then
                log "WARNING: PowerDNS PostgreSQL schema file for version ${pdns_version} not found, database may not be properly initialized"
            elif psql_client -v ON_ERROR_STOP=1 -q -f "${pdns_schema}"; then
                log "PowerDNS schema (version ${pdns_version}) initialized successfully in PostgreSQL database '${DB_NAME}'"
            else
                log "ERROR: Failed to initialize PowerDNS schema in PostgreSQL database '${DB_NAME}'"
                exit 1
            fi
        fi
    fi

    if [ "${table_exists}" = "t" ]; then
        debug_log "Poweradmin schema already present in PostgreSQL database '${DB_NAME}'"
        return 0
    fi

    log "Poweradmin schema not found in database '${DB_NAME}', initializing..."
    if [ ! -f "/app/sql/poweradmin-pgsql-db-structure.sql" ]; then
        log "WARNING: Poweradmin PostgreSQL schema file not found, database may not be properly initialized"
        return 0
    fi
    if psql_client -v ON_ERROR_STOP=1 -q -f /app/sql/poweradmin-pgsql-db-structure.sql; then
        log "Poweradmin schema initialized successfully in PostgreSQL database '${DB_NAME}'"
    else
        log "ERROR: Failed to initialize Poweradmin schema in PostgreSQL database '${DB_NAME}'"
        exit 1
    fi
}
