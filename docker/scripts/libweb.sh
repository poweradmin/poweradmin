#!/bin/bash
# Prepare the HTTP listener, probe and trust settings before the first request.
# Requires: poweradmin/env.sh, liblog.sh and libvalues.sh.

########################
# Docker healthchecks run outside this shell and cannot see exported fallbacks.
# Outputs: SERVER_PORT_FILE and HEALTH_PATH_FILE for the independent probe.
########################
configure_healthcheck() {
    local path=/
    if [[ "$(to_php_bool "${PA_HEALTH_PING_ENABLED:-false}")" == true ]]; then
        path=/ping
    fi
    printf '%s\n' "${SERVER_PORT:-$DEFAULT_PORT}" > "$SERVER_PORT_FILE"
    printf '%s\n' "$path" > "$HEALTH_PATH_FILE"
}

########################
# A CA can arrive as a mounted path or as PEM text from TRUSTED_CA_FILE__FILE.
# Updating the system trust store requires root and must precede HTTPS calls.
########################
install_trusted_ca() {
    local destination=$CA_CERT_FILE
    [[ -n "${TRUSTED_CA_FILE:-}" ]] || return 0
    if [[ "$IS_ROOT" != true ]]; then
        warn "TRUSTED_CA_FILE is set but container is not running as root - cannot install CA certificate"
        return 0
    fi

    if [[ "$TRUSTED_CA_FILE" == *"-----BEGIN "* ]]; then
        printf '%s\n' "$TRUSTED_CA_FILE" > "$destination"
    elif [[ -f "$TRUSTED_CA_FILE" ]]; then
        cp "$TRUSTED_CA_FILE" "$destination"
    else
        error "TRUSTED_CA_FILE points to a non-existent file"
        return 1
    fi
    update-ca-certificates
    info "Custom CA certificate installed successfully"
}

########################
# Configure Caddy trusted_proxies for correct client IP behind reverse proxies
########################
configure_trusted_proxies() {
    if [ -z "${TRUSTED_PROXIES:-}" ]; then
        return
    fi

    local caddyfile="$CADDY_FILE"

    if [ ! -w "${caddyfile}" ]; then
        warn "TRUSTED_PROXIES is set but ${caddyfile} is not writable - skipping"
        return
    fi

    # Skip if already configured (container restart)
    if grep -q 'trusted_proxies' "${caddyfile}"; then
        debug "trusted_proxies already present in Caddyfile, skipping"
        return
    fi

    # Caddy reads the same header the application trusts, so its log and Poweradmin's agree
    local headers_line
    case "$(client_ip_header)" in
        none)
            info "PA_CLIENT_IP_HEADER=none: leaving Caddy on the peer address"
            return
            ;;
        x-forwarded-for) headers_line='client_ip_headers X-Forwarded-For' ;;
        x-real-ip) headers_line='client_ip_headers X-Real-IP' ;;
        *) headers_line='client_ip_headers X-Forwarded-For X-Real-IP' ;;
    esac

    # Convert comma-separated input to space-separated (Caddy format)
    local proxies
    proxies=$(echo "${TRUSTED_PROXIES}" | tr ',' ' ' | tr -s ' ')

    info "Configuring trusted proxies: ${proxies}"

    # & and | are special in the sed replacement; a stray one would corrupt the Caddyfile
    local proxies_sed
    proxies_sed=$(printf '%s' "${proxies}" | sed 's/[&|\\]/\\&/g')
    sed -i "s|order php_server before file_server|order php_server before file_server\n    servers {\n        trusted_proxies static ${proxies_sed}\n        ${headers_line}\n    }|" "${caddyfile}"

    info "Trusted proxies configured in Caddyfile"
}
