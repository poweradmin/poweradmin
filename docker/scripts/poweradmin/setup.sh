#!/bin/bash
# Coordinate first boot and restarts. The entrypoint sources this file
# before calling poweradmin_setup and then poweradmin_run in the same shell.
# Requires: startup libraries loaded by docker-entrypoint.sh.

########################
# A volume mounted over /app/config hides the shipped defaults. A read-only
# custom directory can still contain a usable settings.php.
########################
poweradmin_restore_defaults() {
    local config_dir defaults_file
    config_dir=$(dirname "$CONFIG_FILE")
    defaults_file="$config_dir/settings.defaults.php"

    mkdir -p "$config_dir" 2>/dev/null || return 0
    if [[ -f "$defaults_file" || ! -f "$BUNDLED_DEFAULTS" ]]; then
        return 0
    fi

    info "Restoring settings.defaults.php into config directory..."
    if ! cp "$BUNDLED_DEFAULTS" "$defaults_file" 2>/dev/null; then
        warn "Could not restore settings.defaults.php - directory may not be writable"
        return 0
    fi
    if [[ "$IS_ROOT" == true ]]; then
        chown www-data:www-data "$defaults_file" 2>/dev/null || \
            warn "Could not change the owner of $defaults_file"
    fi
}

########################
# A non-empty settings file takes precedence over environment defaults.
# Globals: CONFIG_FILE and validated settings for first boot.
########################
poweradmin_configure() {
    poweradmin_restore_defaults
    if [[ -f "$CONFIG_FILE" && -s "$CONFIG_FILE" ]]; then
        info "Using configuration file: $CONFIG_FILE"
        return 0
    fi

    validate_config
    generate_config || return 1
    print_config_summary
}

########################
# Prepare the runtime before any command, including maintenance commands.
# Side effects: initialize database schemas, configuration and optional admin.
########################
poweradmin_setup() {
    info "Initializing Poweradmin..."
    poweradmin_load_environment
    configure_healthcheck
    install_trusted_ca
    configure_trusted_proxies

    # SQLite creates its file before validation. Server databases use the
    # validated connection settings before provisioning the first admin.
    init_sqlite_db
    poweradmin_configure
    init_mysql_db
    init_pgsql_db
    create_admin_user

    # exec replaces the shell without running its EXIT trap.
    cleanup_mysql_defaults_file
}
