#!/bin/bash
# Provision the optional first administrator through the configured database client.
# Requires: libdatabase.sh, database clients and libvalues.sh.

########################
# Arguments: username to check alongside existing active superusers.
# Output: a count query shared by all three backends.
########################
admin_exists_sql() {
    printf "SELECT COUNT(*) FROM users WHERE username='%s' OR (active = 1 AND (perm_templ = 1 OR perm_templ IN (SELECT pti.templ_id FROM perm_templ_items pti INNER JOIN perm_items pi ON pi.id = pti.perm_id WHERE pi.name = 'user_is_ueberuser')));" "$(escape_sql "$1")"
}

########################
# Only print credentials when this invocation generated the password and
# inserted the account. Keep generated credentials local to this function.
# Globals: PA_CREATE_ADMIN, PA_ADMIN_* and database connection settings.
########################
create_admin_user() {
    local create_admin
    create_admin=$(to_php_bool "${PA_CREATE_ADMIN:-false}")

    if [ "$create_admin" != "true" ]; then
        debug "Admin user creation disabled"
        return 0
    fi

    local admin_username="${PA_ADMIN_USERNAME:-admin}"
    local admin_password="${PA_ADMIN_PASSWORD:-}"
    local admin_email="${PA_ADMIN_EMAIL:-admin@example.com}"
    local admin_fullname="${PA_ADMIN_FULLNAME:-Administrator}"
    local password_generated="false"

    local db_file="${DB_FILE:-$DEFAULT_DB_FILE}"
    local user_exists query
    query=$(admin_exists_sql "$admin_username")
    case "$DB_TYPE" in
        sqlite) user_exists=$(sqlite3 "$db_file" "$query") ;;
        mysql) user_exists=$(mysql_client -sNe "$query") ;;
        pgsql) user_exists=$(psql_client -tAc "$query") ;;
        *)
            error "Cannot create the admin user: DB_TYPE '${DB_TYPE:-}' is not one of sqlite, mysql, pgsql"
            return 1
            ;;
    esac || {
        error "Cannot query the users table in $DB_TYPE database to create the admin user"
        return 1
    }

    if [ "$user_exists" -gt 0 ]; then
        info "Admin user '${admin_username}' or another active superuser already exists, skipping creation"
        return 0
    fi

    if [[ -z "$admin_password" ]]; then
        admin_password=$(openssl rand -base64 16 | tr -d "=+/" | cut -c1-16)
        password_generated=true
    fi

    # Read from stdin so the cleartext password never appears in PHP arguments.
    local password_hash
    if ! password_hash=$(printf '%s' "$admin_password" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);') \
        || [[ -z "$password_hash" ]]; then
        error "Failed to generate password hash for admin user"
        return 1
    fi

    query="INSERT INTO users (username, password, fullname, email, description, perm_templ, active, use_ldap)
        VALUES ('$(escape_sql "$admin_username")', '$(escape_sql "$password_hash")',
                '$(escape_sql "$admin_fullname")', '$(escape_sql "$admin_email")', 'System Administrator', 1, 1, 0);"
    case "$DB_TYPE" in
        sqlite) sqlite3 "$db_file" "$query" ;;
        mysql) mysql_client -e "$query" ;;
        pgsql) psql_client -c "$query" ;;
    esac || {
        error "Failed to create admin user '${admin_username}'"
        return 1
    }

    info "Admin user '${admin_username}' created successfully"
    if [ "${password_generated}" = "true" ]; then
        info "=========================================="
        info "IMPORTANT: Admin credentials"
        info "Username: ${admin_username}"
        info "Password: ${admin_password}"
        info "Change this password after the first login."
        info "Set PA_ADMIN_PASSWORD or PA_ADMIN_PASSWORD__FILE to keep it out of the logs."
        info "=========================================="
    fi
}
