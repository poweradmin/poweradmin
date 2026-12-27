#!/bin/bash

# Validate required database configuration
validate_database_config() {
    if [ -z "${DB_TYPE}" ]; then
        log "ERROR: DB_TYPE environment variable is required. Supported types: sqlite, mysql, pgsql"
        exit 1
    fi
    debug_log "Starting database validation with DB_TYPE=${DB_TYPE}"
    case "${DB_TYPE}" in
        "sqlite")
            local db_file="${DB_FILE:-/db/pdns.db}"
            debug_log "Checking SQLite database file: ${db_file}"
            debug_log "File exists check: [ -f ${db_file} ] = $([ -f "${db_file}" ] && echo true || echo false)"
            debug_log "Directory writable check: [ -w $(dirname ${db_file}) ] = $([ -w "$(dirname "${db_file}")" ] && echo true || echo false)"
            if [ ! -f "${db_file}" ] && [ ! -w "$(dirname "${db_file}")" ]; then
                log "ERROR: SQLite database file ${db_file} doesn't exist and directory is not writable"
                exit 1
            fi
            debug_log "SQLite validation passed"
            ;;
        "mysql"|"pgsql")
            if [ -z "${DB_HOST}" ]; then
                log "ERROR: DB_HOST is required for ${DB_TYPE} database"
                exit 1
            fi
            if [ -z "${DB_USER}" ]; then
                log "ERROR: DB_USER is required for ${DB_TYPE} database"
                exit 1
            fi
            if [ -z "${DB_NAME}" ]; then
                log "ERROR: DB_NAME is required for ${DB_TYPE} database"
                exit 1
            fi
            # An empty or 0 port means the driver default, as it always has
            if [ -n "${DB_PORT:-}" ] && [ "${DB_PORT}" != "0" ]; then
                if ! [[ "${DB_PORT}" =~ ^[0-9]{1,5}$ ]] || [ "$((10#${DB_PORT}))" -lt 1 ] || [ "$((10#${DB_PORT}))" -gt 65535 ]; then
                    log "ERROR: DB_PORT must be a port number between 1 and 65535, got '${DB_PORT}'"
                    exit 1
                fi
                # The MySQL client and PDO both treat "localhost" as the unix socket and ignore the port
                if [ "${DB_TYPE}" = "mysql" ] && [ "${DB_HOST,,}" = "localhost" ]; then
                    log "WARNING: DB_HOST=localhost connects through the MySQL socket and ignores DB_PORT=${DB_PORT}; set DB_HOST=127.0.0.1 to use TCP"
                fi
            fi
            ;;
        *)
            log "ERROR: Unsupported database type: ${DB_TYPE}. Supported types: sqlite, mysql, pgsql"
            exit 1
            ;;
    esac
    debug_log "Database validation function completed"
}

# Validate DNS configuration
validate_dns_config() {
    debug_log "DNS_NS1='${DNS_NS1}'"
    debug_log "DNS_NS2='${DNS_NS2}'"
    debug_log "DNS_HOSTMASTER='${DNS_HOSTMASTER}'"
    if [ -z "${DNS_NS1}" ]; then
        log "WARNING: DNS_NS1 not set, using default: ns1.example.com"
        DNS_NS1="ns1.example.com"
    fi
    if [ -z "${DNS_NS2}" ]; then
        log "WARNING: DNS_NS2 not set, using default: ns2.example.com"
        DNS_NS2="ns2.example.com"
    fi
    if [ -z "${DNS_HOSTMASTER}" ]; then
        log "WARNING: DNS_HOSTMASTER not set, using default: hostmaster@example.com"
        DNS_HOSTMASTER="hostmaster@example.com"
    fi
    debug_log "DNS validation completed"
}

# Validate mail configuration if enabled
validate_mail_config() {
    local mail_enabled
    mail_enabled=$(to_php_bool "${PA_MAIL_ENABLED:-true}")
    if [ "$mail_enabled" = "true" ] && [ "${PA_MAIL_TRANSPORT}" = "smtp" ]; then
        if [ -z "${PA_SMTP_HOST}" ]; then
            log "ERROR: PA_SMTP_HOST is required when using SMTP transport"
            exit 1
        fi
        if [ -z "${PA_MAIL_FROM}" ]; then
            log "ERROR: PA_MAIL_FROM is required when mail is enabled"
            exit 1
        fi
    fi
}

# Validate API configuration if enabled
validate_api_config() {
    local api_enabled
    api_enabled=$(to_php_bool "${PA_API_ENABLED:-false}")
    if [ "$api_enabled" = "true" ] && [ -n "${PA_PDNS_API_URL}" ]; then
        if [ -z "${PA_PDNS_API_KEY}" ]; then
            log "ERROR: PA_PDNS_API_KEY is required when PowerDNS API URL is specified"
            exit 1
        fi
    fi

    if [ -n "${PA_PDNS_BACKEND:-}" ]; then
        log "WARNING: PA_PDNS_BACKEND is not a recognized variable - did you mean PA_DNS_BACKEND?"
    fi
}

# Validate LDAP configuration if enabled
validate_ldap_config() {
    local ldap_enabled
    ldap_enabled=$(to_php_bool "${PA_LDAP_ENABLED:-false}")
    if [ "$ldap_enabled" = "true" ]; then
        local required_ldap_vars=("PA_LDAP_URI" "PA_LDAP_BASE_DN")
        for var in "${required_ldap_vars[@]}"; do
            if [ -z "${!var}" ]; then
                log "ERROR: ${var} is required when LDAP is enabled"
                exit 1
            fi
        done
    fi
}

# Warn when header mode is configured without any trusted proxy: the header is ignored then
validate_remote_user_config() {
    if [ "$(to_php_bool "${PA_REMOTE_USER_ENABLED:-false}")" = "true" ] \
       && [ -n "${PA_REMOTE_USER_HEADER:-}" ] \
       && [ "$(php_str_array "${PA_REMOTE_USER_TRUSTED_PROXIES:-}")" = "[]" ]; then
        log "WARNING: PA_REMOTE_USER_HEADER is set but PA_REMOTE_USER_TRUSTED_PROXIES is empty. The header will be ignored until the proxy address is listed in PA_REMOTE_USER_TRUSTED_PROXIES"
    fi
}

# Validate SAML configuration if enabled
validate_saml_config() {
    local saml_enabled
    saml_enabled=$(to_php_bool "${PA_SAML_ENABLED:-false}")
    if [ "$saml_enabled" = "true" ]; then
        # The entityID and ACS URL advertised to the IdP are never derived from the
        # request, so one of the three supported sources has to supply them: the
        # application URL, the legacy base URL, or all three explicit SP URLs.
        if [ -z "${PA_APPLICATION_URL}" ] && [ -z "${PA_BASE_URL}" ] &&
           { [ -z "${PA_SAML_SP_ENTITY_ID}" ] || [ -z "${PA_SAML_SP_ACS_URL}" ] || [ -z "${PA_SAML_SP_SLS_URL}" ]; }; then
            log "ERROR: SAML needs PA_APPLICATION_URL, PA_BASE_URL, or all of PA_SAML_SP_ENTITY_ID, PA_SAML_SP_ACS_URL and PA_SAML_SP_SLS_URL. They define the entityID and ACS URL advertised to the identity provider"
            exit 1
        fi

        # Check if at least one provider is enabled
        local azure_enabled
        azure_enabled=$(to_php_bool "${PA_SAML_AZURE_ENABLED:-false}")
        local okta_enabled
        okta_enabled=$(to_php_bool "${PA_SAML_OKTA_ENABLED:-false}")
        local auth0_enabled
        auth0_enabled=$(to_php_bool "${PA_SAML_AUTH0_ENABLED:-false}")
        local keycloak_enabled
        keycloak_enabled=$(to_php_bool "${PA_SAML_KEYCLOAK_ENABLED:-false}")
        local generic_enabled
        generic_enabled=$(to_php_bool "${PA_SAML_GENERIC_ENABLED:-false}")

        if [ "$azure_enabled" != "true" ] && [ "$okta_enabled" != "true" ] && [ "$auth0_enabled" != "true" ] && [ "$keycloak_enabled" != "true" ] && [ "$generic_enabled" != "true" ]; then
            log "ERROR: SAML is enabled but no SAML providers are configured. Enable at least one provider (PA_SAML_*_ENABLED=true)"
            exit 1
        fi

        # Validate Azure SAML configuration if enabled
        if [ "$azure_enabled" = "true" ]; then
            if [ -z "${PA_SAML_AZURE_X509_CERT}" ]; then
                log "ERROR: PA_SAML_AZURE_X509_CERT is required when Azure SAML is enabled"
                exit 1
            fi
        fi

        # Validate Okta SAML configuration if enabled
        if [ "$okta_enabled" = "true" ]; then
            local required_okta_vars=("PA_SAML_OKTA_ENTITY_ID" "PA_SAML_OKTA_SSO_URL" "PA_SAML_OKTA_X509_CERT")
            for var in "${required_okta_vars[@]}"; do
                if [ -z "${!var}" ]; then
                    log "ERROR: ${var} is required when Okta SAML is enabled"
                    exit 1
                fi
            done
        fi

        # Validate Auth0 SAML configuration if enabled
        if [ "$auth0_enabled" = "true" ]; then
            local required_auth0_vars=("PA_SAML_AUTH0_ENTITY_ID" "PA_SAML_AUTH0_SSO_URL" "PA_SAML_AUTH0_X509_CERT")
            for var in "${required_auth0_vars[@]}"; do
                if [ -z "${!var}" ]; then
                    log "ERROR: ${var} is required when Auth0 SAML is enabled"
                    exit 1
                fi
            done
        fi

        # Validate Keycloak SAML configuration if enabled
        if [ "$keycloak_enabled" = "true" ]; then
            local required_keycloak_vars=("PA_SAML_KEYCLOAK_ENTITY_ID" "PA_SAML_KEYCLOAK_SSO_URL" "PA_SAML_KEYCLOAK_X509_CERT")
            for var in "${required_keycloak_vars[@]}"; do
                if [ -z "${!var}" ]; then
                    log "ERROR: ${var} is required when Keycloak SAML is enabled"
                    exit 1
                fi
            done
        fi

        # Validate Generic SAML configuration if enabled
        if [ "$generic_enabled" = "true" ]; then
            local required_generic_vars=("PA_SAML_GENERIC_ENTITY_ID" "PA_SAML_GENERIC_SSO_URL" "PA_SAML_GENERIC_X509_CERT")
            for var in "${required_generic_vars[@]}"; do
                if [ -z "${!var}" ]; then
                    log "ERROR: ${var} is required when Generic SAML is enabled"
                    exit 1
                fi
            done
        fi
    fi
}

# Validate OIDC configuration if enabled
validate_oidc_config() {
    local oidc_enabled
    oidc_enabled=$(to_php_bool "${PA_OIDC_ENABLED:-false}")
    if [ "$oidc_enabled" = "true" ]; then
        # The redirect_uri is never derived from the request, so OIDC cannot
        # start without an explicit application URL
        if [ -z "${PA_APPLICATION_URL}" ]; then
            log "ERROR: PA_APPLICATION_URL is required when OIDC is enabled. It defines the OAuth redirect_uri registered with the provider"
            exit 1
        fi

        # Check if at least one provider is enabled
        local azure_enabled
        azure_enabled=$(to_php_bool "${PA_OIDC_AZURE_ENABLED:-false}")
        local google_enabled
        google_enabled=$(to_php_bool "${PA_OIDC_GOOGLE_ENABLED:-false}")
        local generic_enabled
        generic_enabled=$(to_php_bool "${PA_OIDC_GENERIC_ENABLED:-false}")
        local github_enabled
        github_enabled=$(to_php_bool "${PA_OIDC_GITHUB_ENABLED:-false}")

        if [ "$azure_enabled" != "true" ] && [ "$google_enabled" != "true" ] && [ "$generic_enabled" != "true" ] && [ "$github_enabled" != "true" ]; then
            log "ERROR: OIDC is enabled but no OIDC providers are configured. Enable at least one provider (PA_OIDC_*_ENABLED=true)"
            exit 1
        fi

        # Validate Azure OIDC configuration if enabled
        if [ "$azure_enabled" = "true" ]; then
            if [ -z "${PA_OIDC_AZURE_CLIENT_ID}" ] || [ -z "${PA_OIDC_AZURE_CLIENT_SECRET}" ]; then
                log "ERROR: PA_OIDC_AZURE_CLIENT_ID and PA_OIDC_AZURE_CLIENT_SECRET are required when Azure OIDC is enabled"
                exit 1
            fi
        fi

        # Validate Google OIDC configuration if enabled
        if [ "$google_enabled" = "true" ]; then
            if [ -z "${PA_OIDC_GOOGLE_CLIENT_ID}" ] || [ -z "${PA_OIDC_GOOGLE_CLIENT_SECRET}" ]; then
                log "ERROR: PA_OIDC_GOOGLE_CLIENT_ID and PA_OIDC_GOOGLE_CLIENT_SECRET are required when Google OIDC is enabled"
                exit 1
            fi
        fi

        # Validate GitHub configuration if enabled
        if [ "$github_enabled" = "true" ]; then
            if [ -z "${PA_OIDC_GITHUB_CLIENT_ID}" ] || [ -z "${PA_OIDC_GITHUB_CLIENT_SECRET}" ]; then
                log "ERROR: PA_OIDC_GITHUB_CLIENT_ID and PA_OIDC_GITHUB_CLIENT_SECRET are required when GitHub sign-in is enabled"
                exit 1
            fi
        fi

        # Validate Generic OIDC configuration if enabled
        if [ "$generic_enabled" = "true" ]; then
            if [ -z "${PA_OIDC_GENERIC_CLIENT_ID}" ] || [ -z "${PA_OIDC_GENERIC_CLIENT_SECRET}" ]; then
                log "ERROR: PA_OIDC_GENERIC_CLIENT_ID and PA_OIDC_GENERIC_CLIENT_SECRET are required when Generic OIDC is enabled"
                exit 1
            fi

            # Check for either auto_discovery with metadata_url OR manual endpoint URLs
            local auto_discovery
            auto_discovery=$(to_php_bool "${PA_OIDC_GENERIC_AUTO_DISCOVERY:-false}")
            if [ "$auto_discovery" = "true" ]; then
                if [ -z "${PA_OIDC_GENERIC_METADATA_URL}" ]; then
                    log "ERROR: PA_OIDC_GENERIC_METADATA_URL is required when PA_OIDC_GENERIC_AUTO_DISCOVERY is enabled"
                    exit 1
                fi
            else
                # Manual configuration - require essential endpoints
                if [ -z "${PA_OIDC_GENERIC_AUTHORIZE_URL}" ] || [ -z "${PA_OIDC_GENERIC_TOKEN_URL}" ]; then
                    log "ERROR: PA_OIDC_GENERIC_AUTHORIZE_URL and PA_OIDC_GENERIC_TOKEN_URL are required when auto_discovery is disabled"
                    exit 1
                fi
            fi
        fi
    fi
}
