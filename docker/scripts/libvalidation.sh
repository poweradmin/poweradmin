#!/bin/bash
# Validate environment settings only when generating a new configuration.
# Requires: liblog.sh and libvalues.sh.

########################
# Stop at the first invalid section before creating settings.php.
# Side effects: apply DNS defaults when omitted.
########################
validate_config() {
    debug "Validating configuration..."
    validate_database_config
    validate_dns_config
    validate_mail_config
    validate_api_config
    validate_ldap_config
    validate_saml_config
    validate_remote_user_config
    validate_oidc_config
    info "Configuration validation completed successfully"
}

########################
# SQLite needs a writable parent directory. Network databases need connection details.
########################
validate_database_config() {
    if [ -z "${DB_TYPE}" ]; then
        error "DB_TYPE environment variable is required. Supported types: sqlite, mysql, pgsql"
        return 1
    fi
    debug "Starting database validation with DB_TYPE=${DB_TYPE}"
    case "${DB_TYPE}" in
        "sqlite")
            local db_file="${DB_FILE:-$DEFAULT_DB_FILE}"
            debug "Checking SQLite database file: ${db_file}"
            if [ ! -f "${db_file}" ] && [ ! -w "$(dirname "${db_file}")" ]; then
                error "SQLite database file ${db_file} doesn't exist and directory is not writable"
                return 1
            fi
            debug "SQLite validation passed"
            ;;
        "mysql"|"pgsql")
            if [ -z "${DB_HOST}" ]; then
                error "DB_HOST is required for ${DB_TYPE} database"
                return 1
            fi
            if [ -z "${DB_USER}" ]; then
                error "DB_USER is required for ${DB_TYPE} database"
                return 1
            fi
            if [ -z "${DB_NAME}" ]; then
                error "DB_NAME is required for ${DB_TYPE} database"
                return 1
            fi
            # An empty or 0 port means the driver default, as it always has
            if [ -n "${DB_PORT:-}" ] && [ "${DB_PORT}" != "0" ]; then
                if ! [[ "${DB_PORT}" =~ ^[0-9]{1,5}$ ]] || [ "$((10#${DB_PORT}))" -lt 1 ] || [ "$((10#${DB_PORT}))" -gt 65535 ]; then
                    error "DB_PORT must be a port number between 1 and 65535, got '${DB_PORT}'"
                    return 1
                fi
                # The MySQL client and PDO both treat "localhost" as the unix socket and ignore the port
                if [ "${DB_TYPE}" = "mysql" ] && [ "${DB_HOST,,}" = "localhost" ]; then
                    warn "DB_HOST=localhost connects through the MySQL socket and ignores DB_PORT=${DB_PORT}; set DB_HOST=127.0.0.1 to use TCP"
                fi
            fi
            ;;
        *)
            error "Unsupported database type: ${DB_TYPE}. Supported types: sqlite, mysql, pgsql"
            return 1
            ;;
    esac
}

########################
# Fill missing DNS values before rendering settings.php.
########################
validate_dns_config() {
    if [ -z "${DNS_NS1}" ]; then
        warn "DNS_NS1 not set, using default: ns1.example.com"
        DNS_NS1="ns1.example.com"
    fi
    if [ -z "${DNS_NS2}" ]; then
        warn "DNS_NS2 not set, using default: ns2.example.com"
        DNS_NS2="ns2.example.com"
    fi
    if [ -z "${DNS_HOSTMASTER}" ]; then
        warn "DNS_HOSTMASTER not set, using default: hostmaster@example.com"
        DNS_HOSTMASTER="hostmaster@example.com"
    fi
    debug "DNS validation completed"
}

########################
# Only SMTP needs a host and sender address at startup.
########################
validate_mail_config() {
    local mail_enabled
    mail_enabled=$(to_php_bool "${PA_MAIL_ENABLED:-true}")
    if [ "$mail_enabled" = "true" ] && [ "${PA_MAIL_TRANSPORT}" = "smtp" ]; then
        if [ -z "${PA_SMTP_HOST}" ]; then
            error "PA_SMTP_HOST is required when using SMTP transport"
            return 1
        fi
        if [ -z "${PA_MAIL_FROM}" ]; then
            error "PA_MAIL_FROM is required when mail is enabled"
            return 1
        fi
    fi
}

########################
# A configured PowerDNS endpoint requires a key when the API is enabled.
########################
validate_api_config() {
    local api_enabled
    api_enabled=$(to_php_bool "${PA_API_ENABLED:-false}")
    if [ "$api_enabled" = "true" ] && [ -n "${PA_PDNS_API_URL}" ]; then
        if [ -z "${PA_PDNS_API_KEY}" ]; then
            error "PA_PDNS_API_KEY is required when PowerDNS API URL is specified"
            return 1
        fi
    fi

    if [ -n "${PA_PDNS_BACKEND:-}" ]; then
        warn "PA_PDNS_BACKEND is not a recognized variable - did you mean PA_DNS_BACKEND?"
    fi
}

########################
# Arguments: feature label followed by the required environment variable names.
# Report the missing name only, since neighbouring fields may hold credentials.
########################
require_settings() {
    local feature="$1" key
    shift
    for key in "$@"; do
        if [[ -z "${!key:-}" ]]; then
            error "$key is required when $feature is enabled"
            return 1
        fi
    done
}

########################
# LDAP authentication requires both the server and its search base.
########################
validate_ldap_config() {
    if [[ "$(to_php_bool "${PA_LDAP_ENABLED:-false}")" == true ]]; then
        require_settings LDAP PA_LDAP_URI PA_LDAP_BASE_DN
    fi
}

########################
# Poweradmin ignores the sign-in header unless the proxy is trusted.
########################
validate_remote_user_config() {
    if [ "$(to_php_bool "${PA_REMOTE_USER_ENABLED:-false}")" = "true" ] \
       && [ -n "${PA_REMOTE_USER_HEADER:-}" ] \
       && [ "$(php_str_array "${PA_REMOTE_USER_TRUSTED_PROXIES:-}")" = "[]" ]; then
        warn "PA_REMOTE_USER_HEADER is set but PA_REMOTE_USER_TRUSTED_PROXIES is empty. The header will be ignored until the proxy address is listed in PA_REMOTE_USER_TRUSTED_PROXIES"
    fi
}

########################
# SAML metadata must use configured URLs, never a request-supplied host.
########################
validate_saml_config() {
    [[ "$(to_php_bool "${PA_SAML_ENABLED:-false}")" == true ]] || return 0
    if [[ -z "${PA_APPLICATION_URL:-}" && -z "${PA_BASE_URL:-}" ]]; then
        require_settings SAML PA_SAML_SP_ENTITY_ID PA_SAML_SP_ACS_URL PA_SAML_SP_SLS_URL || return 1
    fi

    local provider flag configured=false
    for provider in AZURE OKTA AUTH0 KEYCLOAK GENERIC; do
        flag="PA_SAML_${provider}_ENABLED"
        [[ "$(to_php_bool "${!flag:-false}")" == true ]] || continue
        configured=true

        # Azure supplies tenant-based defaults for both URLs.
        if [[ "$provider" != AZURE ]]; then
            require_settings "$provider SAML" "PA_SAML_${provider}_ENTITY_ID" "PA_SAML_${provider}_SSO_URL" || return 1
        fi
        require_settings "$provider SAML" "PA_SAML_${provider}_X509_CERT" || return 1
    done
    if [[ "$configured" == false ]]; then
        error "SAML is enabled but no SAML providers are configured. Enable at least one provider (PA_SAML_*_ENABLED=true)"
        return 1
    fi
}

########################
# The registered redirect URI always uses PA_APPLICATION_URL.
########################
validate_oidc_config() {
    [[ "$(to_php_bool "${PA_OIDC_ENABLED:-false}")" == true ]] || return 0
    require_settings OIDC PA_APPLICATION_URL || return 1

    local provider flag configured=false
    for provider in AZURE GOOGLE GITHUB GENERIC; do
        flag="PA_OIDC_${provider}_ENABLED"
        [[ "$(to_php_bool "${!flag:-false}")" == true ]] || continue
        configured=true
        require_settings "$provider OIDC" "PA_OIDC_${provider}_CLIENT_ID" "PA_OIDC_${provider}_CLIENT_SECRET" || return 1

        # Generic providers supply either discovery metadata or explicit endpoints.
        if [[ "$provider" == GENERIC ]]; then
            if [[ "$(to_php_bool "${PA_OIDC_GENERIC_AUTO_DISCOVERY:-false}")" == true ]]; then
                require_settings "OIDC discovery" PA_OIDC_GENERIC_METADATA_URL || return 1
            else
                require_settings "manual OIDC" PA_OIDC_GENERIC_AUTHORIZE_URL PA_OIDC_GENERIC_TOKEN_URL || return 1
            fi
        fi
    done
    if [[ "$configured" == false ]]; then
        error "OIDC is enabled but no OIDC providers are configured. Enable at least one provider (PA_OIDC_*_ENABLED=true)"
        return 1
    fi
}
