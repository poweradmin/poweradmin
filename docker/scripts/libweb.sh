#!/bin/bash

# Install custom CA certificate for trusting self-signed certs (e.g., internal Keycloak/OIDC)
install_trusted_ca() {
    if [ -n "${TRUSTED_CA_FILE:-}" ]; then
        # TRUSTED_CA_FILE__FILE arrives here as the PEM text itself, not as a path
        if [[ "${TRUSTED_CA_FILE}" == *"-----BEGIN "* ]]; then
            log "Installing custom CA certificate from TRUSTED_CA_FILE__FILE..."
            printf '%s\n' "${TRUSTED_CA_FILE}" > /usr/local/share/ca-certificates/custom-ca.crt
            update-ca-certificates
            log "Custom CA certificate installed successfully"
            return
        fi
        if [ ! -f "${TRUSTED_CA_FILE}" ]; then
            log "ERROR: TRUSTED_CA_FILE points to non-existent file: ${TRUSTED_CA_FILE}"
            exit 1
        fi
        log "Installing custom CA certificate from ${TRUSTED_CA_FILE}..."
        cp "${TRUSTED_CA_FILE}" /usr/local/share/ca-certificates/custom-ca.crt
        update-ca-certificates
        log "Custom CA certificate installed successfully"
    fi
}

# Configure Caddy trusted_proxies for correct client IP behind reverse proxies
configure_trusted_proxies() {
    if [ -z "${TRUSTED_PROXIES:-}" ]; then
        return
    fi

    local caddyfile="/etc/caddy/Caddyfile"

    if [ ! -w "${caddyfile}" ]; then
        log "WARNING: TRUSTED_PROXIES is set but ${caddyfile} is not writable - skipping"
        return
    fi

    # Skip if already configured (container restart)
    if grep -q 'trusted_proxies' "${caddyfile}"; then
        debug_log "trusted_proxies already present in Caddyfile, skipping"
        return
    fi

    # Caddy reads the same header the application trusts, so its log and Poweradmin's agree
    local headers_line
    case "$(client_ip_header)" in
        none)
            log "PA_CLIENT_IP_HEADER=none: leaving Caddy on the peer address"
            return
            ;;
        x-forwarded-for) headers_line='client_ip_headers X-Forwarded-For' ;;
        x-real-ip) headers_line='client_ip_headers X-Real-IP' ;;
        *) headers_line='client_ip_headers X-Forwarded-For X-Real-IP' ;;
    esac

    # Convert comma-separated input to space-separated (Caddy format)
    local proxies
    proxies=$(echo "${TRUSTED_PROXIES}" | tr ',' ' ' | tr -s ' ')

    log "Configuring trusted proxies: ${proxies}"

    # & and | are special in the sed replacement; a stray one would corrupt the Caddyfile
    local proxies_sed
    proxies_sed=$(printf '%s' "${proxies}" | sed 's/[&|\\]/\\&/g')
    sed -i "s|order php_server before file_server|order php_server before file_server\n    servers {\n        trusted_proxies static ${proxies_sed}\n        ${headers_line}\n    }|" "${caddyfile}"

    log "Trusted proxies configured in Caddyfile"
}
