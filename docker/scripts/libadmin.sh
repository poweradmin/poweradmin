#!/bin/bash

# Create initial admin user if specified
# SQL counting the rows that make create_admin_user skip: the requested username, or any
# active superuser (administrator template or a template holding user_is_ueberuser)
admin_exists_sql() {
    printf "SELECT COUNT(*) FROM users WHERE username='%s' OR (active = 1 AND (perm_templ = 1 OR perm_templ IN (SELECT pti.templ_id FROM perm_templ_items pti INNER JOIN perm_items pi ON pi.id = pti.perm_id WHERE pi.name = 'user_is_ueberuser')));" "$(escape_sql "$1")"
}

create_admin_user() {
    local create_admin
    create_admin=$(to_php_bool "${PA_CREATE_ADMIN:-false}")

    if [ "$create_admin" != "true" ]; then
        debug_log "Admin user creation disabled"
        return 0
    fi

    local admin_username="${PA_ADMIN_USERNAME:-admin}"
    local admin_password="${PA_ADMIN_PASSWORD:-}"
    local admin_email="${PA_ADMIN_EMAIL:-admin@example.com}"
    local admin_fullname="${PA_ADMIN_FULLNAME:-Administrator}"
    local password_generated="false"

    # Generate secure random password if not provided
    if [ -z "${admin_password}" ]; then
        admin_password=$(openssl rand -base64 16 | tr -d "=+/" | cut -c1-16)
        password_generated="true"
        log "Generated secure random password for admin user"
    fi

    debug_log "Creating admin user: ${admin_username}"

    # Generate password hash using PHP (secure method with proper argument passing)
    local password_hash
    if ! password_hash=$(php -r "echo password_hash(\$argv[1], PASSWORD_DEFAULT);" -- "${admin_password}" 2>/dev/null) \
        || [ -z "${password_hash}" ]; then
        log "ERROR: Failed to generate password hash for admin user"
        exit 1
    fi

    debug_log "Generated password hash for admin user"

    # Database-specific user creation
    local insert_result=0

    case "${DB_TYPE}" in
        "sqlite")
            local db_file="${DB_FILE:-/db/pdns.db}"
            debug_log "Creating admin user in SQLite database: ${db_file}"

            # Check if user already exists
            local user_exists
            user_exists=$(sqlite3 "${db_file}" "$(admin_exists_sql "${admin_username}")")

            if [ "${user_exists}" -gt 0 ]; then
                log "Admin user '${admin_username}' or another active superuser already exists, skipping creation"
                return 0
            fi

            # Insert admin user
            if ! sqlite3 "${db_file}" "INSERT INTO users (username, password, fullname, email, description, perm_templ, active, use_ldap) VALUES ('$(escape_sql "${admin_username}")', '$(escape_sql "${password_hash}")', '$(escape_sql "${admin_fullname}")', '$(escape_sql "${admin_email}")', 'System Administrator', 1, 1, 0);"; then
                insert_result=1
            fi
            ;;

        "mysql")
            debug_log "Creating admin user in MySQL database"

            # Check if user already exists
            local user_exists
            user_exists=$(mysql_client -sNe "$(admin_exists_sql "${admin_username}")") \
                || { log "ERROR: Cannot query the users table in MySQL database '${DB_NAME}' to create the admin user"; exit 1; }

            if [ "${user_exists}" -gt 0 ]; then
                log "Admin user '${admin_username}' or another active superuser already exists, skipping creation"
                return 0
            fi

            # Insert admin user
            if ! mysql_client -e "INSERT INTO users (username, password, fullname, email, description, perm_templ, active, use_ldap) VALUES ('$(escape_sql "${admin_username}")', '$(escape_sql "${password_hash}")', '$(escape_sql "${admin_fullname}")', '$(escape_sql "${admin_email}")', 'System Administrator', 1, 1, 0);"; then
                insert_result=1
            fi
            ;;

        "pgsql")
            debug_log "Creating admin user in PostgreSQL database"

            # Check if user already exists
            local user_exists
            user_exists=$(psql_client -tAc "$(admin_exists_sql "${admin_username}")") \
                || { log "ERROR: Cannot query the users table in PostgreSQL database '${DB_NAME}' to create the admin user"; exit 1; }

            if [ "${user_exists}" -gt 0 ]; then
                log "Admin user '${admin_username}' or another active superuser already exists, skipping creation"
                return 0
            fi

            # Insert admin user
            if ! psql_client -c "INSERT INTO users (username, password, fullname, email, description, perm_templ, active, use_ldap) VALUES ('$(escape_sql "${admin_username}")', '$(escape_sql "${password_hash}")', '$(escape_sql "${admin_fullname}")', '$(escape_sql "${admin_email}")', 'System Administrator', 1, 1, 0);"; then
                insert_result=1
            fi
            ;;

        *)
            log "ERROR: Cannot create the admin user: DB_TYPE '${DB_TYPE:-}' is not one of sqlite, mysql, pgsql"
            exit 1
            ;;
    esac

    if [ $insert_result -eq 0 ]; then
        log "Admin user '${admin_username}' created successfully"

        # Display credentials prominently if password was generated
        if [ "${password_generated}" = "true" ]; then
            log "=========================================="
            log "IMPORTANT: Admin credentials"
            log "Username: ${admin_username}"
            log "Password: ${admin_password}"
            log "Change this password after the first login."
            log "Set PA_ADMIN_PASSWORD or PA_ADMIN_PASSWORD__FILE to keep it out of the logs."
            log "=========================================="
        fi
    else
        log "ERROR: Failed to create admin user '${admin_username}'"
        exit 1
    fi
}
