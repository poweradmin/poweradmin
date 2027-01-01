#!/bin/bash
# Bootstrap the local database once. Existing files belong to the operator.
# Requires: poweradmin/env.sh, liblog.sh and sqlite3.

########################
# Initialize SQLite database if it doesn't exist
# Globals: DB_TYPE, DB_FILE and PDNS_VERSION.
########################
init_sqlite_db() {
    local db_file="${DB_FILE:-$DEFAULT_DB_FILE}"
    local pdns_version="${PDNS_VERSION:-$DEFAULT_PDNS_VERSION}"
    [[ "${DB_TYPE:-}" == sqlite && ! -f "$db_file" ]] || return 0

    info "Initializing SQLite database at ${db_file}..."

    mkdir -p "$(dirname "${db_file}")"

    if [ -f "$SQL_DIR/pdns/${pdns_version}/schema.sqlite3.sql" ]; then
        info "Using PowerDNS version ${pdns_version} schema"
        sqlite3 "${db_file}" < "$SQL_DIR/pdns/${pdns_version}/schema.sqlite3.sql"
    else
        warn "PowerDNS schema file for version ${pdns_version} not found, database may not be properly initialized"
    fi

    if [ -f "$SQL_DIR/poweradmin-sqlite-db-structure.sql" ]; then
        sqlite3 "${db_file}" < "$SQL_DIR/poweradmin-sqlite-db-structure.sql"
    else
        warn "Poweradmin schema file not found, database may not be properly initialized"
    fi

    info "SQLite database initialized successfully"
}
