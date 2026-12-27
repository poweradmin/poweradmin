#!/bin/bash

# Set up proper file permissions for writable directories
setup_permissions() {
    log "Setting up file permissions..."

    # Fix ownership on writable volumes (entrypoint runs as root)
    # This eliminates the need for volume pre-initialization

    # Database directory
    # Group 0 plus g+w matches the image layout, so a volume first used in root mode still
    # works when the container later runs as an arbitrary UID (OpenShift, K8s fsGroup)
    if [ -d "${DB_DIR}" ]; then
        chown -R www-data:0 "${DB_DIR}"
        chmod -R g+w "${DB_DIR}"
    fi

    # Config directory (when using custom PA_CONFIG_PATH)
    config_dir=$(dirname "${CONFIG_FILE}")
    if [ "${config_dir}" != "/app/config" ] && [ -d "${config_dir}" ]; then
        # Only the two files Poweradmin reads, never the directory: a custom path can sit in a
        # shared directory like /etc, and a read-only mount must still boot.
        for target in "${CONFIG_FILE}" "${config_dir}/settings.defaults.php"; do
            [ -e "${target}" ] || continue
            chown www-data:0 "${target}" 2>/dev/null || log "WARNING: Could not change the owner of ${target}"
            chmod g+w "${target}" 2>/dev/null || log "WARNING: Could not make ${target} group-writable"
        done
    fi

    # Caddy data directory (may fail on read-only filesystem, that's OK)
    if [ -d "/var/caddy" ]; then
        chown -R www-data:0 /var/caddy 2>/dev/null || true
    fi

    log "File permissions set successfully"
}
