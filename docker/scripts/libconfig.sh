#!/bin/bash
# Render settings.php in the same order as the application settings groups.
# Section functions write PHP to stdout. The writer controls publication.
# Requires: poweradmin/env.sh, liblog.sh, libvalues.sh and the PHP CLI.

source "${BASH_SOURCE[0]%/*}/poweradmin/config/database.sh"
source "${BASH_SOURCE[0]%/*}/poweradmin/config/dns.sh"
source "${BASH_SOURCE[0]%/*}/poweradmin/config/security.sh"
source "${BASH_SOURCE[0]%/*}/poweradmin/config/mail.sh"
source "${BASH_SOURCE[0]%/*}/poweradmin/config/interface.sh"
source "${BASH_SOURCE[0]%/*}/poweradmin/config/api.sh"
source "${BASH_SOURCE[0]%/*}/poweradmin/config/ldap.sh"
source "${BASH_SOURCE[0]%/*}/poweradmin/config/oidc.sh"
source "${BASH_SOURCE[0]%/*}/poweradmin/config/saml.sh"
source "${BASH_SOURCE[0]%/*}/poweradmin/config/remote_user.sh"

########################
# Write a complete PHP return statement to stdout.
# Requires the section renderers sourced above.
########################
render_config() {
    printf '<?php\n\nreturn [\n' || return 1
    render_database_config || return 1
    render_dns_config || return 1
    render_security_config || return 1
    render_mail_config || return 1
    render_interface_config || return 1
    render_api_config || return 1
    render_ldap_config || return 1
    render_oidc_config || return 1
    render_saml_config || return 1
    render_remote_user_config || return 1
    printf '];\n' || return 1
}

########################
# A single-file bind mount cannot be replaced with rename(2). Compare the
# canonical path with Linux mount points, including escaped spaces.
########################
is_config_mount() {
    local mount_path resolved
    resolved=$(readlink -f "$CONFIG_FILE") || return 1
    while read -r _ _ _ _ mount_path _; do
        printf -v mount_path "%b" "$mount_path"
        [[ "$mount_path" != "$resolved" ]] || return 0
    done < /proc/self/mountinfo
    return 1
}

########################
# Populate only an empty, writable file mount. On failure leave it empty
# so a restart retries setup instead of trusting a partial configuration.
# Argument: path to the validated temporary file.
########################
install_mounted_config() {
    [[ -f "$CONFIG_FILE" && ! -s "$CONFIG_FILE" && -w "$CONFIG_FILE" ]] || return 1
    chmod 600 "$CONFIG_FILE" || return 1
    if ! cat "$1" > "$CONFIG_FILE" || ! set_config_permissions "$CONFIG_FILE"; then
        : > "$CONFIG_FILE"
        return 1
    fi
}

########################
# Argument: a private file containing validated settings.
########################
set_config_permissions() {
    if [[ "$IS_ROOT" == true ]]; then
        chown www-data:0 "$1" || return 1
    fi
    chmod 640 "$1"
}

########################
# Scope the umask and cleanup trap to the writer. Keep ordinary files on
# the destination filesystem so readers see only a complete configuration.
# Globals: CONFIG_FILE, IS_ROOT and validated application settings.
# Returns: nonzero on render, syntax, permission or installation failure.
########################
generate_config() (
    local directory temporary mounted=false
    info "Generating configuration from environment variables..."
    umask 077
    directory=$(dirname "$CONFIG_FILE") || return 1
    mkdir -p "$directory" || return 1
    if [[ -L "$CONFIG_FILE" || ( -e "$CONFIG_FILE" && ! -f "$CONFIG_FILE" ) || -s "$CONFIG_FILE" ]]; then
        error "Refusing to overwrite $CONFIG_FILE"
        return 1
    fi
    if [[ -f "$CONFIG_FILE" ]] && is_config_mount; then
        mounted=true
        directory=/tmp
    fi

    temporary=$(mktemp "$directory/.settings.XXXXXXXX") || return 1
    trap 'rm -f -- "$temporary"' EXIT
    if ! render_config > "$temporary" || ! php -l "$temporary" >/dev/null 2>&1; then
        error "Could not generate valid PHP settings for $CONFIG_FILE"
        return 1
    fi

    if [[ "$mounted" == true ]]; then
        if ! install_mounted_config "$temporary"; then
            error "Cannot populate mounted configuration $CONFIG_FILE. Provide a writable empty file or existing settings."
            return 1
        fi
    else
        set_config_permissions "$temporary" || return 1
        mv -fT "$temporary" "$CONFIG_FILE" || return 1
    fi
    info "Configuration file generated successfully"
)

########################
# Only summarize environment settings after generating a new configuration.
########################
print_config_summary() {
    info "=== Poweradmin Configuration Summary ==="
    info "Configuration file: $CONFIG_FILE"
    info "Database Type: $DB_TYPE"
    info "DNS Backend: ${PA_DNS_BACKEND:-sql}"
    info "API Enabled: ${PA_API_ENABLED:-false}"
    info "Web Interface Enabled: ${PA_WEB_ENABLED:-true}"
    info "======================================="
}
