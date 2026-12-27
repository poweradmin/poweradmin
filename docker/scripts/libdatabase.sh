#!/bin/bash

# Wait until the database answers; on a fresh compose stack the app usually starts first.
# Returns 1 after DB_WAIT_TIMEOUT seconds so the caller can decide what to skip.
wait_for_db() {
    local timeout="${DB_WAIT_TIMEOUT:-30}" waited=0
    while ! "$@" >/dev/null 2>&1; do
        if [ "${waited}" -ge "${timeout}" ]; then
            log "WARNING: ${DB_TYPE} database at ${DB_HOST} did not answer within ${timeout}s (DB_WAIT_TIMEOUT)"
            return 1
        fi
        [ "${waited}" -eq 0 ] && log "Waiting for the ${DB_TYPE} database at ${DB_HOST}..."
        sleep 2
        waited=$((waited + 2))
    done
    return 0
}

# Escape single quotes for SQL by replacing ' with ''
escape_sql() {
    printf '%s' "$1" | sed "s/'/''/g"
}
