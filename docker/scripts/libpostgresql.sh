#!/bin/bash
# Use the configured PostgreSQL host and optional port for every client call.
# Requires: libdatabase.sh, libvalues.sh and PostgreSQL clients.

########################
# Arguments: additional psql options for DB_NAME.
########################
psql_client() {
    local -a port_opt=()
    [ -n "${DB_PORT:-}" ] && port_opt=(-p "${DB_PORT}")
    PGPASSWORD="${DB_PASS}" psql -h "${DB_HOST}" "${port_opt[@]}" -U "${DB_USER}" -d "${DB_NAME}" "$@"
}

########################
# Probe the configured PostgreSQL endpoint before loading either schema.
########################
pg_ready() {
    local -a port_opt=()
    [ -n "${DB_PORT:-}" ] && port_opt=(-p "${DB_PORT}")
    pg_isready -h "${DB_HOST}" "${port_opt[@]}" -U "${DB_USER}" -d "${DB_NAME}" -q
}

########################
# Only provision PowerDNS on explicit opt-in and in the same database.
# A separate PowerDNS schema belongs to its own deployment.
########################
init_pgsql_pdns_schema() {
    [[ -z "${PA_PDNS_DB_NAME:-}" ]] || return 0
    [[ "$(to_php_bool "${PA_INIT_PDNS_SCHEMA:-false}")" == true ]] || return 0

    local pdns_version="${PDNS_VERSION:-$DEFAULT_PDNS_VERSION}"
    local pdns_table_exists
    pdns_table_exists=$(psql_client -tAc \
        "SELECT to_regclass('public.domains') IS NOT NULL;" 2>/dev/null) || true
    [[ "$pdns_table_exists" == f ]] || return 0

    local pdns_schema="$SQL_DIR/pdns/${pdns_version}/schema.pgsql.sql"
    if [ ! -f "${pdns_schema}" ]; then
        warn "PowerDNS PostgreSQL schema file for version ${pdns_version} not found, database may not be properly initialized"
    elif psql_client -v ON_ERROR_STOP=1 -q -f "${pdns_schema}"; then
        info "PowerDNS schema (version ${pdns_version}) initialized successfully in PostgreSQL database '${DB_NAME}'"
    else
        error "Failed to initialize PowerDNS schema in PostgreSQL database '${DB_NAME}'"
        return 1
    fi
}

########################
# Bootstrap PostgreSQL only when the users table is absent.
# Globals: DB_* connection options and schema initialization flags.
########################
init_pgsql_db() {
    [ "${DB_TYPE}" = "pgsql" ] || return 0

    wait_for_db pg_ready || true

    # A failed probe skips bootstrap so an existing deployment can still start.
    local table_exists
    table_exists=$(psql_client -tAc \
        "SELECT to_regclass('public.users') IS NOT NULL;" 2>/dev/null) || true

    if [ -z "${table_exists}" ]; then
        warn "Could not reach PostgreSQL database '${DB_NAME}' to verify schema - skipping auto-initialization"
        return 0
    fi

    init_pgsql_pdns_schema

    if [ "${table_exists}" = "t" ]; then
        debug "Poweradmin schema already present in PostgreSQL database '${DB_NAME}'"
        return 0
    fi

    info "Poweradmin schema not found in database '${DB_NAME}', initializing..."
    if [ ! -f "$SQL_DIR/poweradmin-pgsql-db-structure.sql" ]; then
        warn "Poweradmin PostgreSQL schema file not found, database may not be properly initialized"
        return 0
    fi
    if psql_client -v ON_ERROR_STOP=1 -q -f "$SQL_DIR/poweradmin-pgsql-db-structure.sql"; then
        info "Poweradmin schema initialized successfully in PostgreSQL database '${DB_NAME}'"
    else
        error "Failed to initialize Poweradmin schema in PostgreSQL database '${DB_NAME}'"
        return 1
    fi
}
