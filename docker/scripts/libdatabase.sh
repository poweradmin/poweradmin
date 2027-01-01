#!/bin/bash
# Shared database readiness and quoting helpers for schema and admin setup.
# Requires: liblog.sh.

########################
# Wait for the database when Compose starts the app before the database.
# Arguments: readiness command followed by its options.
# Returns: 0 on success, 1 when DB_WAIT_TIMEOUT expires.
########################
wait_for_db() {
    local timeout="${DB_WAIT_TIMEOUT:-30}" waited=0
    while ! "$@" >/dev/null 2>&1; do
        if [ "${waited}" -ge "${timeout}" ]; then
            warn "${DB_TYPE} database at ${DB_HOST} did not answer within ${timeout}s (DB_WAIT_TIMEOUT)"
            return 1
        fi
        [ "${waited}" -eq 0 ] && info "Waiting for the ${DB_TYPE} database at ${DB_HOST}..."
        sleep 2
        waited=$((waited + 2))
    done
    return 0
}

########################
# Escape single quotes for SQL by replacing ' with ''
########################
escape_sql() {
    printf '%s' "$1" | sed "s/'/''/g"
}
