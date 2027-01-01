#!/bin/bash
# Adjust writable volumes only when the entrypoint starts as root.
# Requires: poweradmin/env.sh and liblog.sh.

########################
# The database directory belongs to Poweradmin. A custom config directory may be shared.
# Globals: DB_DIR, CONFIG_FILE and DEFAULT_CONFIG_DIR.
########################
setup_permissions() {
    local config_dir target
    info "Setting up file permissions..."

    # Group 0 plus g+w matches the image layout, so a volume first used in root mode still
    # works when the container later runs as an arbitrary UID (OpenShift, K8s fsGroup)
    if [ -d "${DB_DIR}" ]; then
        chown -R www-data:0 "${DB_DIR}"
        chmod -R g+w "${DB_DIR}"
    fi

    config_dir=$(dirname "${CONFIG_FILE}")
    if [ "${config_dir}" != "$DEFAULT_CONFIG_DIR" ] && [ -d "${config_dir}" ]; then
        # Only the two files Poweradmin reads, never the directory: a custom path can sit in a
        # shared directory like /etc, and a read-only mount must still boot.
        for target in "${CONFIG_FILE}" "${config_dir}/settings.defaults.php"; do
            [ -e "${target}" ] || continue
            chown www-data:0 "${target}" 2>/dev/null || warn "Could not change the owner of ${target}"
            chmod g+w "${target}" 2>/dev/null || warn "Could not make ${target} group-writable"
        done
    fi

    # Caddy data directory ownership is optional on read-only volumes.
    if [ -d "$CADDY_DIR" ]; then
        chown -R www-data:0 "$CADDY_DIR" 2>/dev/null || true
    fi

    info "Finished checking file permissions"
}
