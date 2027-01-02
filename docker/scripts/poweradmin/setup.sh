#!/bin/bash

# Default paths (CONFIG_FILE is set after secrets are processed in poweradmin_setup())
DB_DIR="/db"

poweradmin_setup() {
    log "Poweradmin Docker Container Starting..."

    # Configuration Priority:
    # 1. PA_CONFIG_PATH (custom config file) - highest priority
    # 2. Individual environment variables (with Docker secrets support) - fallback

    # Process Docker secrets first (must run before using any secret-provided variables)
    log "Processing Docker secrets..."
    process_secret_files

    # Detect root vs non-root execution
    if [ "$(id -u)" = '0' ]; then
        IS_ROOT=true
        log "Running as root - will drop privileges after setup"
    else
        IS_ROOT=false
        log "Running as non-root (UID $(id -u)) - skipping privilege operations"

        # Auto-switch to unprivileged port when running as non-root
        if [ -z "${SERVER_PORT:-}" ]; then
            export SERVER_PORT=8080
            log "Auto-configured SERVER_PORT=8080 for non-root execution"
        fi
    fi

    # Persist SERVER_PORT and the probe path for the healthcheck early, before any long
    # initialization. The healthcheck is a separate process without the entrypoint env.
    echo "${SERVER_PORT:-80}" > /tmp/.server_port
    if [ "$(to_php_bool "${PA_HEALTH_PING_ENABLED:-false}")" = "true" ]; then
        echo "/ping" > /tmp/.health_path
    else
        echo "/" > /tmp/.health_path
    fi

    # Install custom CA certificate if provided (must run before any HTTPS calls)
    if [ "$IS_ROOT" = true ]; then
        install_trusted_ca
    elif [ -n "${TRUSTED_CA_FILE:-}" ]; then
        log "WARNING: TRUSTED_CA_FILE is set but container is not running as root - cannot install CA certificate"
    fi

    # Configure trusted proxies in Caddyfile (must run after secrets are processed)
    configure_trusted_proxies

    # Set CONFIG_FILE after secrets are processed (supports PA_CONFIG_PATH__FILE)
    CONFIG_FILE="${PA_CONFIG_PATH:-/app/config/settings.php}"

    local session_config
    session_config=$(prepare_session_config) || return 1

    # Initialize SQLite database if needed (must run before admin user creation)
    init_sqlite_db

    # Ensure settings.defaults.php exists in config directory
    # When /app/config is a volume mount, the image's defaults file is hidden
    config_dir=$(dirname "${CONFIG_FILE}")
    # A custom PA_CONFIG_PATH may name a directory that does not exist yet
    mkdir -p "${config_dir}" 2>/dev/null || true
    defaults_file="${config_dir}/settings.defaults.php"
    if [ -d "${config_dir}" ] && [ ! -f "${defaults_file}" ] && [ -f "/usr/local/share/settings.defaults.php" ]; then
        log "Restoring settings.defaults.php into config directory..."
        if [ "$IS_ROOT" = true ]; then
            cp /usr/local/share/settings.defaults.php "${defaults_file}" 2>/dev/null || \
                log "WARNING: Could not restore settings.defaults.php - directory may not be writable"
            [ ! -f "${defaults_file}" ] || chown www-data:www-data "${defaults_file}" 2>/dev/null || \
                log "WARNING: Could not change the owner of ${defaults_file}"
        else
            cp /usr/local/share/settings.defaults.php "${defaults_file}" 2>/dev/null || \
                log "WARNING: Could not restore settings.defaults.php - directory may not be writable"
        fi
    fi

    if [ -f "${CONFIG_FILE}" ] && [ -s "${CONFIG_FILE}" ]; then
        log "Using configuration file: ${CONFIG_FILE}"
    else
        log "No custom config found. Generating settings.php from environment variables..."

        # Validate all configurations
        debug_log "Starting configuration validation..."
        validate_database_config
        debug_log "Database validation completed successfully"
        validate_dns_config
        debug_log "DNS validation completed successfully"
        validate_mail_config
        debug_log "Mail validation completed successfully"
        validate_api_config
        debug_log "API validation completed successfully"
        validate_ldap_config
        debug_log "LDAP validation completed successfully"
        validate_saml_config
        debug_log "SAML validation completed successfully"
        validate_remote_user_config
        debug_log "Remote user validation completed successfully"
        validate_oidc_config
        debug_log "OIDC validation completed successfully"
        log "Configuration validation completed successfully"

        # Generate configuration
        generate_config
    fi

    # Initialize MySQL/PostgreSQL schema on an empty database (SQLite is handled above)
    init_mysql_db
    init_pgsql_db

    # Create admin user if requested (after database and config are ready)
    create_admin_user

    # Print configuration summary
    print_config_summary

    log "Configuration loaded successfully"
    log "Starting Poweradmin..."

    # exec replaces this shell, so the EXIT trap never fires: drop the credentials file here
    if [ -n "${MYSQL_DEFAULTS_FILE}" ]; then
        rm -f "${MYSQL_DEFAULTS_FILE}"
    fi
}
