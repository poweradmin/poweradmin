#!/bin/bash
set -e

# Default paths (CONFIG_FILE is set after secrets are processed in main())
DB_DIR="/db"

log() {
    echo "[$(date +'%Y-%m-%d %H:%M:%S')] $*"
}

debug_log() {
    if [ "${DEBUG:-false}" = "true" ]; then
        echo "[$(date +'%Y-%m-%d %H:%M:%S')] DEBUG: $*"
    fi
}

# Normalize a boolean-ish value to a literal PHP bool token (true/false). Emitting
# the raw value (e.g. PA_DNSSEC_ENABLED=yes) as a bare token produced an undefined
# constant fatal in the generated config; anything not truthy becomes false.
to_php_bool() {
    case "$(echo "${1}" | tr '[:upper:]' '[:lower:]')" in
        true | 1 | yes | on) echo "true" ;;
        false | 0 | no | off | "") echo "false" ;;
        *)
            log "WARNING: '${1}' is not a boolean (true/false, 1/0, yes/no, on/off), treating it as false" >&2
            echo "false"
            ;;
    esac
}

# Escape a value for safe interpolation inside a single-quoted PHP string. Without
# this a secret containing a quote (e.g. DB_PASS=p'ass) produced an unparseable
# config and every request 500'd. Backslashes are doubled, then single quotes.
php_sq_escape() {
    local value="$1"
    value="${value//\\/\\\\}"
    printf '%s' "${value//\'/\\\'}"
}

# Print $1 as a single-quoted PHP string literal
php_sq() {
    printf "'%s'" "$(php_sq_escape "$1")"
}

# Print $2 when it is a number (or null when that is the default); otherwise warn on
# stderr and print the default $3. $1 names the variable for the log line. A stray unit
# such as PA_SESSION_TIMEOUT=30m used to land in settings.php as a parse error.
php_num() {
    local name="$1" value="$2" default="$3"
    if [[ "${value}" =~ ^-?(0|[1-9][0-9]*)(\.[0-9]+)?$ ]] || { [ "${default}" = "null" ] && [ "${value}" = "null" ]; }; then
        printf '%s' "${value}"
    else
        log "WARNING: ${name}='${value}' is not a number, using default ${default}" >&2
        printf '%s' "${default}"
    fi
}

# Like php_num, but whole non-negative integers only (no sign, fraction or leading zero,
# which PHP would read as octal); anything else warns and falls back to the default
php_uint() {
    local name="$1" value="$2" default="$3"
    if [[ "${value}" =~ ^(0|[1-9][0-9]{0,8})$ ]] || { [ "${default}" = "null" ] && [ "${value}" = "null" ]; }; then
        printf '%s' "${value}"
    else
        log "WARNING: ${name}='${value}' is not a whole non-negative number, using default ${default}" >&2
        printf '%s' "${default}"
    fi
}

# Print PA_CLIENT_IP_HEADER as one of the values Poweradmin accepts; warn on stderr and print
# auto for anything else, so a typo does not pass unnoticed
client_ip_header() {
    local value
    value=$(printf '%s' "${PA_CLIENT_IP_HEADER:-auto}" | tr '[:upper:]' '[:lower:]' | tr -d '[:space:]')
    case "${value}" in
        auto|x-forwarded-for|x-real-ip|none) printf '%s' "${value}" ;;
        *)
            log "WARNING: PA_CLIENT_IP_HEADER='${PA_CLIENT_IP_HEADER}' is not one of auto, x-forwarded-for, x-real-ip, none; using auto" >&2
            printf 'auto'
            ;;
    esac
}

# Print $2 when it names a syslog facility constant PHP defines; otherwise warn on stderr
# and print $3. Any other LOG_* name is an undefined constant when settings.php loads.
php_log_facility() {
    local name="$1" value="$2" default="$3"
    case "${value}" in
        LOG_AUTH|LOG_AUTHPRIV|LOG_CRON|LOG_DAEMON|LOG_KERN|LOG_LPR|LOG_MAIL|LOG_NEWS|LOG_SYSLOG|LOG_USER|LOG_UUCP|LOG_LOCAL[0-7])
            printf '%s' "${value}"
            ;;
        *)
            log "WARNING: ${name}='${value}' is not a PHP syslog facility constant, using default ${default}" >&2
            printf '%s' "${default}"
            ;;
    esac
}

# Print a comma-separated list as a PHP array of quoted strings ([] when empty)
php_str_array() {
    # No globbing: PA_FRAME_ANCESTORS=* must stay a literal item, not the file names here
    local -; set -f
    local item items="" IFS=','
    for item in $1; do
        item="${item#"${item%%[![:space:]]*}"}"
        item="${item%"${item##*[![:space:]]}"}"
        [ -n "${item}" ] || continue
        items="${items}$(php_sq "${item}"), "
    done
    printf '[%s]' "${items%, }"
}

# Wait until the database answers; on a fresh compose stack the app usually starts first.
# Returns 1 after DB_WAIT_TIMEOUT seconds so the caller can decide what to skip.
wait_for_db() {
    local timeout="${DB_WAIT_TIMEOUT:-30}" waited=0
    while ! "$@" >/dev/null 2>&1; do
        if [ "${waited}" -ge "${timeout}" ]; then
            log "WARNING: ${DB_TYPE} database at ${DB_HOST} did not answer within ${timeout}s (DB_WAIT_TIMEOUT)"
            return 1
        fi
        [ "${waited}" -eq 0 ] && log "Waiting for the ${DB_TYPE} database at ${DB_HOST}..."
        sleep 2
        waited=$((waited + 2))
    done
    return 0
}

# Process Docker secrets - converts *__FILE environment variables to regular variables
process_secret_files() {
    for VAR_NAME in $(env | grep '^[^=]\+__FILE=.\+' | sed -r 's/^([^=]*)__FILE=.*/\1/g'); do
        VAR_NAME_FILE="${VAR_NAME}__FILE"

        # Check if both regular and __FILE versions are set (they are exclusive)
        if [ "${!VAR_NAME}" ]; then
            log "ERROR: Both ${VAR_NAME} and ${VAR_NAME_FILE} are set but are exclusive"
            exit 1
        fi

        VAR_FILENAME="${!VAR_NAME_FILE}"
        log "Getting secret ${VAR_NAME} from ${VAR_FILENAME}"

        # Validate the secret file exists and is readable
        if [ ! -r "${VAR_FILENAME}" ]; then
            log "ERROR: ${VAR_FILENAME} does not exist or is not readable"
            exit 1
        fi

        # Read the secret file content and export as environment variable
        export "${VAR_NAME}"="$(<"${VAR_FILENAME}")"
        unset "${VAR_NAME_FILE}"
    done
}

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

# Escape single quotes for SQL by replacing ' with ''
escape_sql() {
    printf '%s' "$1" | sed "s/'/''/g"
}

# Initialize SQLite database if it doesn't exist
init_sqlite_db() {
    if [ "${DB_TYPE}" = "sqlite" ] && [ ! -f "${DB_FILE:-/db/pdns.db}" ]; then
        local db_file="${DB_FILE:-/db/pdns.db}"
        local pdns_version="${PDNS_VERSION:-49}"
        log "Initializing SQLite database at ${db_file}..."

        # Create database directory if it doesn't exist
        mkdir -p "$(dirname "${db_file}")"

        # Initialize PowerDNS schema
        if [ -f "/app/sql/pdns/${pdns_version}/schema.sqlite3.sql" ]; then
            log "Using PowerDNS version ${pdns_version} schema"
            sqlite3 "${db_file}" < /app/sql/pdns/${pdns_version}/schema.sqlite3.sql
        else
            log "WARNING: PowerDNS schema file for version ${pdns_version} not found, database may not be properly initialized"
        fi

        # Initialize Poweradmin schema
        if [ -f "/app/sql/poweradmin-sqlite-db-structure.sql" ]; then
            sqlite3 "${db_file}" < /app/sql/poweradmin-sqlite-db-structure.sql
        else
            log "WARNING: Poweradmin schema file not found, database may not be properly initialized"
        fi

        log "SQLite database initialized successfully"
    fi
}

# Build MySQL SSL command-line options from DB_SSL / DB_SSL_VERIFY
build_mysql_ssl_opts() {
    local db_ssl
    db_ssl=$(to_php_bool "${DB_SSL:-false}")
    local db_ssl_verify
    db_ssl_verify=$(to_php_bool "${DB_SSL_VERIFY:-false}")
    if [ "$db_ssl" != "true" ]; then
        echo "--skip-ssl"
    elif [ "$db_ssl_verify" != "true" ]; then
        echo "--skip-ssl-verify-server-cert"
    fi
}

# Write MySQL credentials to a private temporary file so the password is never passed
# on the command line, where it is readable until the client scrubs its own arguments.
# Option-file values interpret backslash escapes, so the value is quoted and escaped.
make_mysql_defaults_file() {
    local tmpfile
    tmpfile=$(mktemp)
    chmod 600 "${tmpfile}"
    printf '[client]\npassword="%s"\n' \
        "$(printf '%s' "${DB_PASS:-}" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g')" > "${tmpfile}"
    printf '%s' "${tmpfile}"
}

# One place for the client connection arguments: every MySQL/PostgreSQL call below goes
# through these, so host, port, SSL and credentials cannot drift between call sites.
MYSQL_DEFAULTS_FILE=""
# Must run in the main shell (not a subshell) so the file and its cleanup trap persist
ensure_mysql_defaults_file() {
    if [ -z "${MYSQL_DEFAULTS_FILE}" ]; then
        MYSQL_DEFAULTS_FILE=$(make_mysql_defaults_file)
        # shellcheck disable=SC2064
        trap "rm -f '${MYSQL_DEFAULTS_FILE}'" EXIT
    fi
}

mysql_connection_args() {
    printf '%s\n' "--defaults-file=${MYSQL_DEFAULTS_FILE}"
    build_mysql_ssl_opts
    printf '%s\n' "-h${DB_HOST}"
    [ -n "${DB_PORT:-}" ] && printf '%s\n' "-P${DB_PORT}"
    printf '%s\n' "-u${DB_USER}"
}

mysql_client() { # mysql_client [mysql args...] - runs against DB_NAME
    ensure_mysql_defaults_file
    local -a args
    mapfile -t args < <(mysql_connection_args)
    mysql "${args[@]}" "${DB_NAME}" "$@"
}

mysql_ping() {
    ensure_mysql_defaults_file
    local -a args
    mapfile -t args < <(mysql_connection_args)
    mysqladmin "${args[@]}" ping
}

psql_client() { # psql_client [psql args...]
    local -a port_opt=()
    [ -n "${DB_PORT:-}" ] && port_opt=(-p "${DB_PORT}")
    PGPASSWORD="${DB_PASS}" psql -h "${DB_HOST}" "${port_opt[@]}" -U "${DB_USER}" -d "${DB_NAME}" "$@"
}

pg_ready() {
    local -a port_opt=()
    [ -n "${DB_PORT:-}" ] && port_opt=(-p "${DB_PORT}")
    pg_isready -h "${DB_HOST}" "${port_opt[@]}" -U "${DB_USER}" -d "${DB_NAME}" -q
}

# Load the Poweradmin schema into an empty MySQL database (parity with SQLite init).
# Idempotent: skips when the users table already exists, so existing data is never touched.
init_mysql_db() {
    [ "${DB_TYPE}" = "mysql" ] || return 0

    # mysqladmin ping succeeds once the server is up, even before credentials are checked
    wait_for_db mysql_ping || true

    # '|| true' keeps a probe failure (DB unreachable / bad credentials) from tripping 'set -e';
    # the empty-result check below turns it into a graceful skip.
    local table_exists
    table_exists=$(mysql_client -sNe \
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$(escape_sql "${DB_NAME}")' AND table_name='users';" 2>/dev/null) || true

    if [ -z "${table_exists}" ]; then
        log "WARNING: Could not reach MySQL database '${DB_NAME}' to verify schema - skipping auto-initialization"
        return 0
    fi

    # Optionally load the PowerDNS schema (domains, records, ...) into an empty database, matching
    # SQLite init. Off by default: most MySQL/PostgreSQL deployments provision the PowerDNS schema
    # separately (dedicated container, DBA) or use the API backend. Set PA_INIT_PDNS_SCHEMA=true to
    # opt in. Skipped when PA_PDNS_DB_NAME points the PowerDNS tables at a separate database.
    local init_pdns_schema
    init_pdns_schema=$(to_php_bool "${PA_INIT_PDNS_SCHEMA:-false}")
    if [ "${init_pdns_schema}" = "true" ] && [ -z "${PA_PDNS_DB_NAME:-}" ]; then
        local pdns_version="${PDNS_VERSION:-49}"
        local pdns_table_exists
        pdns_table_exists=$(mysql_client -sNe \
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$(escape_sql "${DB_NAME}")' AND table_name='domains';" 2>/dev/null) || true
        if [ "${pdns_table_exists}" = "0" ]; then
            local pdns_schema="/app/sql/pdns/${pdns_version}/schema.mysql.sql"
            if [ ! -f "${pdns_schema}" ]; then
                log "WARNING: PowerDNS MySQL schema file for version ${pdns_version} not found, database may not be properly initialized"
            elif mysql_client < "${pdns_schema}"; then
                log "PowerDNS schema (version ${pdns_version}) initialized successfully in MySQL database '${DB_NAME}'"
            else
                log "ERROR: Failed to initialize PowerDNS schema in MySQL database '${DB_NAME}'"
                exit 1
            fi
        fi
    fi

    if [ "${table_exists}" -gt 0 ]; then
        debug_log "Poweradmin schema already present in MySQL database '${DB_NAME}'"
        return 0
    fi

    log "Poweradmin schema not found in database '${DB_NAME}', initializing..."
    if [ ! -f "/app/sql/poweradmin-mysql-db-structure.sql" ]; then
        log "WARNING: Poweradmin MySQL schema file not found, database may not be properly initialized"
        return 0
    fi
    if mysql_client \
            < /app/sql/poweradmin-mysql-db-structure.sql; then
        log "Poweradmin schema initialized successfully in MySQL database '${DB_NAME}'"
    else
        log "ERROR: Failed to initialize Poweradmin schema in MySQL database '${DB_NAME}'"
        exit 1
    fi
}

# Load the Poweradmin schema into an empty PostgreSQL database (parity with SQLite init).
# Idempotent: skips when the users table already exists, so existing data is never touched.
init_pgsql_db() {
    [ "${DB_TYPE}" = "pgsql" ] || return 0

    wait_for_db pg_ready || true

    # '|| true' keeps a probe failure (DB unreachable / bad credentials) from tripping 'set -e';
    # the empty-result check below turns it into a graceful skip.
    local table_exists
    table_exists=$(psql_client -tAc \
        "SELECT to_regclass('public.users') IS NOT NULL;" 2>/dev/null) || true

    if [ -z "${table_exists}" ]; then
        log "WARNING: Could not reach PostgreSQL database '${DB_NAME}' to verify schema - skipping auto-initialization"
        return 0
    fi

    # Optionally load the PowerDNS schema (domains, records, ...) into an empty database, matching
    # SQLite init. Off by default: most MySQL/PostgreSQL deployments provision the PowerDNS schema
    # separately (dedicated container, DBA) or use the API backend. Set PA_INIT_PDNS_SCHEMA=true to
    # opt in. Skipped when PA_PDNS_DB_NAME points the PowerDNS tables at a separate database.
    local init_pdns_schema
    init_pdns_schema=$(to_php_bool "${PA_INIT_PDNS_SCHEMA:-false}")
    if [ "${init_pdns_schema}" = "true" ] && [ -z "${PA_PDNS_DB_NAME:-}" ]; then
        local pdns_version="${PDNS_VERSION:-49}"
        local pdns_table_exists
        pdns_table_exists=$(psql_client -tAc \
            "SELECT to_regclass('public.domains') IS NOT NULL;" 2>/dev/null) || true
        if [ "${pdns_table_exists}" = "f" ]; then
            local pdns_schema="/app/sql/pdns/${pdns_version}/schema.pgsql.sql"
            if [ ! -f "${pdns_schema}" ]; then
                log "WARNING: PowerDNS PostgreSQL schema file for version ${pdns_version} not found, database may not be properly initialized"
            elif psql_client -v ON_ERROR_STOP=1 -q -f "${pdns_schema}"; then
                log "PowerDNS schema (version ${pdns_version}) initialized successfully in PostgreSQL database '${DB_NAME}'"
            else
                log "ERROR: Failed to initialize PowerDNS schema in PostgreSQL database '${DB_NAME}'"
                exit 1
            fi
        fi
    fi

    if [ "${table_exists}" = "t" ]; then
        debug_log "Poweradmin schema already present in PostgreSQL database '${DB_NAME}'"
        return 0
    fi

    log "Poweradmin schema not found in database '${DB_NAME}', initializing..."
    if [ ! -f "/app/sql/poweradmin-pgsql-db-structure.sql" ]; then
        log "WARNING: Poweradmin PostgreSQL schema file not found, database may not be properly initialized"
        return 0
    fi
    if psql_client -v ON_ERROR_STOP=1 -q -f /app/sql/poweradmin-pgsql-db-structure.sql; then
        log "Poweradmin schema initialized successfully in PostgreSQL database '${DB_NAME}'"
    else
        log "ERROR: Failed to initialize Poweradmin schema in PostgreSQL database '${DB_NAME}'"
        exit 1
    fi
}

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

# Generate configuration file from environment variables
generate_config() {
    log "Generating configuration from environment variables..."

    # Generate a random session key if not provided
    local session_key="${PA_SESSION_KEY:-$(openssl rand -hex 32)}"

    # Convert boolean values to lowercase
    local recaptcha_enabled
    recaptcha_enabled=$(to_php_bool "${PA_RECAPTCHA_ENABLED:-false}")
    local mail_enabled
    mail_enabled=$(to_php_bool "${PA_MAIL_ENABLED:-true}")
    local api_enabled
    api_enabled=$(to_php_bool "${PA_API_ENABLED:-false}")
    local api_basic_auth_enabled
    api_basic_auth_enabled=$(to_php_bool "${PA_API_BASIC_AUTH_ENABLED:-false}")
    local api_docs_enabled
    api_docs_enabled=$(to_php_bool "${PA_API_DOCS_ENABLED:-false}")
    local health_enabled
    health_enabled=$(to_php_bool "${PA_HEALTH_ENABLED:-false}")
    local health_ping_enabled
    health_ping_enabled=$(to_php_bool "${PA_HEALTH_PING_ENABLED:-false}")
    local metrics_enabled
    metrics_enabled=$(to_php_bool "${PA_METRICS_ENABLED:-false}")
    local metrics_require_auth
    metrics_require_auth=$(to_php_bool "${PA_METRICS_REQUIRE_AUTH:-true}")
    local metrics_count_records
    metrics_count_records=$(to_php_bool "${PA_METRICS_COUNT_RECORDS:-false}")
    local ldap_enabled
    ldap_enabled=$(to_php_bool "${PA_LDAP_ENABLED:-false}")

    # Convert interface boolean values to lowercase
    local web_enabled
    web_enabled=$(to_php_bool "${PA_WEB_ENABLED:-true}")
    local show_record_id
    show_record_id=$(to_php_bool "${PA_SHOW_RECORD_ID:-true}")
    local position_record_form_top
    position_record_form_top=$(to_php_bool "${PA_POSITION_RECORD_FORM_TOP:-true}")
    local position_save_button_top
    position_save_button_top=$(to_php_bool "${PA_POSITION_SAVE_BUTTON_TOP:-false}")
    local show_zone_comments
    show_zone_comments=$(to_php_bool "${PA_SHOW_ZONE_COMMENTS:-true}")
    local show_record_comments
    show_record_comments=$(to_php_bool "${PA_SHOW_RECORD_COMMENTS:-false}")
    local show_zone_limit_column
    show_zone_limit_column=$(to_php_bool "${PA_SHOW_ZONE_LIMIT_COLUMN:-false}")
    local display_serial_in_zone_list
    display_serial_in_zone_list=$(to_php_bool "${PA_DISPLAY_SERIAL_IN_ZONE_LIST:-false}")
    local display_signed_serial_in_zone_list
    display_signed_serial_in_zone_list=$(to_php_bool "${PA_DISPLAY_SIGNED_SERIAL_IN_ZONE_LIST:-false}")
    local display_owner_in_zone_list
    display_owner_in_zone_list=$(to_php_bool "${PA_DISPLAY_OWNER_IN_ZONE_LIST:-true}")
    local display_group_in_zone_list
    display_group_in_zone_list=$(to_php_bool "${PA_DISPLAY_GROUP_IN_ZONE_LIST:-true}")
    local display_template_in_zone_list
    display_template_in_zone_list=$(to_php_bool "${PA_DISPLAY_TEMPLATE_IN_ZONE_LIST:-false}")
    local display_fullname_in_zone_list
    display_fullname_in_zone_list=$(to_php_bool "${PA_DISPLAY_FULLNAME_IN_ZONE_LIST:-false}")
    local search_group_records
    search_group_records=$(to_php_bool "${PA_SEARCH_GROUP_RECORDS:-false}")
    local show_pdns_status
    show_pdns_status=$(to_php_bool "${PA_SHOW_PDNS_STATUS:-false}")
    local add_reverse_record
    add_reverse_record=$(to_php_bool "${PA_ADD_REVERSE_RECORD:-true}")
    local add_domain_record
    add_domain_record=$(to_php_bool "${PA_ADD_DOMAIN_RECORD:-true}")
    local show_dashboard_stats
    show_dashboard_stats=$(to_php_bool "${PA_SHOW_DASHBOARD_STATS:-true}")
    local avatar_oauth_enabled
    avatar_oauth_enabled=$(to_php_bool "${PA_AVATAR_OAUTH_ENABLED:-false}")
    local avatar_gravatar_enabled
    avatar_gravatar_enabled=$(to_php_bool "${PA_AVATAR_GRAVATAR_ENABLED:-false}")

    # Convert permission template visibility values to lowercase
    local show_user_access_templates
    show_user_access_templates=$(to_php_bool "${PA_SHOW_USER_ACCESS_TEMPLATES:-true}")
    local show_group_access_templates
    show_group_access_templates=$(to_php_bool "${PA_SHOW_GROUP_ACCESS_TEMPLATES:-true}")
    local display_hostname_only
    display_hostname_only=$(to_php_bool "${PA_DISPLAY_HOSTNAME_ONLY:-false}")
    local enable_consistency_checks
    enable_consistency_checks=$(to_php_bool "${PA_ENABLE_CONSISTENCY_CHECKS:-false}")

    # Convert DNS boolean values to lowercase
    local dns_strict_tld_check
    dns_strict_tld_check=$(to_php_bool "${PA_DNS_STRICT_TLD_CHECK:-false}")
    local dns_top_level_tld_check
    dns_top_level_tld_check=$(to_php_bool "${PA_DNS_TOP_LEVEL_TLD_CHECK:-false}")
    local dns_third_level_check
    dns_third_level_check=$(to_php_bool "${PA_DNS_THIRD_LEVEL_CHECK:-false}")
    local dns_txt_auto_quote
    dns_txt_auto_quote=$(to_php_bool "${PA_DNS_TXT_AUTO_QUOTE:-false}")
    local dns_prevent_duplicate_ptr
    dns_prevent_duplicate_ptr=$(to_php_bool "${PA_DNS_PREVENT_DUPLICATE_PTR:-true}")
    local dns_bump_serial_on_unchanged_save
    dns_bump_serial_on_unchanged_save=$(to_php_bool "${PA_DNS_BUMP_SERIAL_ON_UNCHANGED_SAVE:-true}")
    local dns_sync_zone_owner_to_account
    dns_sync_zone_owner_to_account=$(to_php_bool "${PA_DNS_SYNC_ZONE_OWNER_TO_ACCOUNT:-false}")
    local dns_adopt_zone_owner_from_account
    dns_adopt_zone_owner_from_account=$(to_php_bool "${PA_DNS_ADOPT_ZONE_OWNER_FROM_ACCOUNT:-false}")
    local dns_parent_zone_ownership_check
    dns_parent_zone_ownership_check=$(to_php_bool "${PA_DNS_PARENT_ZONE_OWNERSHIP_CHECK:-true}")

    # null means "no template", which '' would not: the setting reads an empty string as a
    # real value. The quotes therefore have to be conditional too.
    local dns_default_zone_template="null"
    if [ -n "${PA_DNS_DEFAULT_ZONE_TEMPLATE:-}" ]; then
        dns_default_zone_template=$(php_sq "${PA_DNS_DEFAULT_ZONE_TEMPLATE}")
    fi

    # Convert DNSSEC boolean values to lowercase
    local dnssec_enabled
    dnssec_enabled=$(to_php_bool "${PA_DNSSEC_ENABLED:-false}")

    # Convert logging boolean values to lowercase
    local logging_database_enabled
    logging_database_enabled=$(to_php_bool "${PA_LOGGING_DATABASE_ENABLED:-false}")
    local logging_syslog_enabled
    logging_syslog_enabled=$(to_php_bool "${PA_LOGGING_SYSLOG_ENABLED:-false}")
    local logging_require_change_comment
    logging_require_change_comment=$(to_php_bool "${PA_LOGGING_REQUIRE_CHANGE_COMMENT:-false}")
    local logging_api_request_logging
    logging_api_request_logging=$(to_php_bool "${PA_LOGGING_API_REQUEST_LOGGING:-false}")

    # Convert password policy boolean values to lowercase
    local password_rules_enabled
    password_rules_enabled=$(to_php_bool "${PA_PASSWORD_RULES_ENABLED:-true}")
    local password_require_uppercase
    password_require_uppercase=$(to_php_bool "${PA_PASSWORD_REQUIRE_UPPERCASE:-true}")
    local password_require_lowercase
    password_require_lowercase=$(to_php_bool "${PA_PASSWORD_REQUIRE_LOWERCASE:-true}")
    local password_require_numbers
    password_require_numbers=$(to_php_bool "${PA_PASSWORD_REQUIRE_NUMBERS:-true}")
    local password_require_special
    password_require_special=$(to_php_bool "${PA_PASSWORD_REQUIRE_SPECIAL:-false}")

    # Lockout IP lists - comma-separated IPs, CIDRs or wildcards to a PHP array
    local lockout_whitelist_ips
    lockout_whitelist_ips=$(php_str_array "${PA_LOCKOUT_WHITELIST_IPS:-}")
    local lockout_blacklist_ips
    lockout_blacklist_ips=$(php_str_array "${PA_LOCKOUT_BLACKLIST_IPS:-}")

    # The default contains } so it cannot sit inside a ${VAR:-default} expansion
    local password_special_characters='!@#$%^&*()+-=[]{}|;:,.<>?'
    if [ -n "${PA_PASSWORD_SPECIAL_CHARACTERS:-}" ]; then
        password_special_characters="${PA_PASSWORD_SPECIAL_CHARACTERS}"
    fi

    # Convert account lockout boolean values to lowercase
    local lockout_enabled
    lockout_enabled=$(to_php_bool "${PA_LOCKOUT_ENABLED:-false}")
    local lockout_track_ip
    lockout_track_ip=$(to_php_bool "${PA_LOCKOUT_TRACK_IP:-true}")
    local lockout_clear_on_success
    lockout_clear_on_success=$(to_php_bool "${PA_LOCKOUT_CLEAR_ON_SUCCESS:-true}")

    # Convert password reset/recovery boolean values to lowercase
    local password_reset_enabled
    password_reset_enabled=$(to_php_bool "${PA_PASSWORD_RESET_ENABLED:-false}")
    local username_recovery_enabled
    username_recovery_enabled=$(to_php_bool "${PA_USERNAME_RECOVERY_ENABLED:-false}")

    # Convert security boolean values to lowercase
    local login_token_validation
    login_token_validation=$(to_php_bool "${PA_LOGIN_TOKEN_VALIDATION:-true}")
    local global_token_validation
    global_token_validation=$(to_php_bool "${PA_GLOBAL_TOKEN_VALIDATION:-true}")
    local mfa_enforced
    mfa_enforced=$(to_php_bool "${PA_MFA_ENFORCED:-false}")
    local mfa_skip_for_external_auth
    mfa_skip_for_external_auth=$(to_php_bool "${PA_MFA_SKIP_FOR_EXTERNAL_AUTH:-false}")

    # Bridge the Caddy TRUSTED_PROXIES list into the PHP trusted-proxy allowlist so
    # forwarded headers are honored even when the proxy uses a public (non-RFC1918)
    # IP. The Caddy-only 'private_ranges' keyword is dropped (PHP trusts those
    # automatically). PA_TRUSTED_PROXIES overrides if the two layers must differ;
    # setting it to an empty string clears the application allowlist entirely.
    local trusted_proxies_src="${PA_TRUSTED_PROXIES-${TRUSTED_PROXIES:-}}"
    local trusted_proxies_php
    # Commas or whitespace separate entries, the same as on the Caddy side
    trusted_proxies_php=$(php_str_array "$(printf '%s' "${trusted_proxies_src}" | tr ', ' '\n\n' | grep -v '^$' | grep -vx 'private_ranges' | paste -sd, -)")

    # Convert notification boolean values to lowercase
    local notification_zone_access
    notification_zone_access=$(to_php_bool "${PA_NOTIFICATION_ZONE_ACCESS:-false}")
    local notification_change_request
    notification_change_request=$(to_php_bool "${PA_NOTIFICATION_CHANGE_REQUEST:-false}")
    local notification_change_request_soa_contact
    notification_change_request_soa_contact=$(to_php_bool "${PA_NOTIFICATION_CHANGE_REQUEST_SOA_CONTACT:-false}")

    # Convert change approval boolean values to lowercase
    local approval_enabled
    approval_enabled=$(to_php_bool "${PA_APPROVAL_ENABLED:-false}")
    local approval_require_review_for_all
    approval_require_review_for_all=$(to_php_bool "${PA_APPROVAL_REQUIRE_REVIEW_FOR_ALL:-false}")
    local approval_allow_self_approval
    approval_allow_self_approval=$(to_php_bool "${PA_APPROVAL_ALLOW_SELF_APPROVAL:-true}")

    # Convert user agreement boolean values to lowercase
    local user_agreement_enabled
    user_agreement_enabled=$(to_php_bool "${PA_USER_AGREEMENT_ENABLED:-false}")
    local user_agreement_require_on_change
    user_agreement_require_on_change=$(to_php_bool "${PA_USER_AGREEMENT_REQUIRE_ON_CHANGE:-true}")

    # Convert interface boolean values to lowercase
    local show_add_record_form
    show_add_record_form=$(to_php_bool "${PA_SHOW_ADD_RECORD_FORM:-false}")
    local show_record_edit_button
    show_record_edit_button=$(to_php_bool "${PA_SHOW_RECORD_EDIT_BUTTON:-false}")
    local show_record_delete_button
    show_record_delete_button=$(to_php_bool "${PA_SHOW_RECORD_DELETE_BUTTON:-false}")
    local show_forward_zone_associations
    show_forward_zone_associations=$(to_php_bool "${PA_SHOW_FORWARD_ZONE_ASSOCIATIONS:-true}")
    local show_zone_record_count
    show_zone_record_count=$(to_php_bool "${PA_SHOW_ZONE_RECORD_COUNT:-true}")
    local wide_layout
    wide_layout=$(to_php_bool "${PA_WIDE_LAYOUT:-false}")

    # Convert mail boolean values to lowercase
    local mail_auth
    mail_auth=$(to_php_bool "${PA_SMTP_AUTH:-false}")

    # Convert LDAP boolean values to lowercase
    local ldap_debug
    ldap_debug=$(to_php_bool "${PA_LDAP_DEBUG:-false}")
    local ldap_sync_user_info
    ldap_sync_user_info=$(to_php_bool "${PA_LDAP_SYNC_USER_INFO:-false}")
    local ldap_auto_provision
    ldap_auto_provision=$(to_php_bool "${PA_LDAP_AUTO_PROVISION:-false}")
    local ldap_allow_superuser_provisioning
    ldap_allow_superuser_provisioning=$(to_php_bool "${PA_LDAP_ALLOW_SUPERUSER_PROVISIONING:-false}")

    # Convert misc boolean values to lowercase
    local display_stats
    display_stats=$(to_php_bool "${PA_DISPLAY_STATS:-false}")
    local record_comments_sync
    record_comments_sync=$(to_php_bool "${PA_RECORD_COMMENTS_SYNC:-false}")
    local display_errors
    display_errors=$(to_php_bool "${PA_DISPLAY_ERRORS:-false}")
    local show_generated_passwords
    show_generated_passwords=$(to_php_bool "${PA_SHOW_GENERATED_PASSWORDS:-true}")
    local template_cache
    template_cache=$(to_php_bool "${PA_TEMPLATE_CACHE:-false}")

    # Convert OIDC boolean values to lowercase
    local oidc_enabled
    oidc_enabled=$(to_php_bool "${PA_OIDC_ENABLED:-false}")
    local oidc_auto_provision
    oidc_auto_provision=$(to_php_bool "${PA_OIDC_AUTO_PROVISION:-true}")
    local oidc_link_by_email
    oidc_link_by_email=$(to_php_bool "${PA_OIDC_LINK_BY_EMAIL:-true}")
    local oidc_require_verified_email
    oidc_require_verified_email=$(to_php_bool "${PA_OIDC_REQUIRE_VERIFIED_EMAIL:-false}")
    local oidc_sync_user_info
    oidc_sync_user_info=$(to_php_bool "${PA_OIDC_SYNC_USER_INFO:-true}")
    local oidc_verify_id_token
    oidc_verify_id_token=$(to_php_bool "${PA_OIDC_VERIFY_ID_TOKEN:-false}")
    local oidc_allow_superuser_provisioning
    oidc_allow_superuser_provisioning=$(to_php_bool "${PA_OIDC_ALLOW_SUPERUSER_PROVISIONING:-false}")
    local oidc_azure_enabled
    oidc_azure_enabled=$(to_php_bool "${PA_OIDC_AZURE_ENABLED:-false}")
    local oidc_azure_auto_discovery
    oidc_azure_auto_discovery=$(to_php_bool "${PA_OIDC_AZURE_AUTO_DISCOVERY:-true}")
    local oidc_google_enabled
    oidc_google_enabled=$(to_php_bool "${PA_OIDC_GOOGLE_ENABLED:-false}")
    local oidc_google_auto_discovery
    oidc_google_auto_discovery=$(to_php_bool "${PA_OIDC_GOOGLE_AUTO_DISCOVERY:-true}")
    local oidc_github_enabled
    oidc_github_enabled=$(to_php_bool "${PA_OIDC_GITHUB_ENABLED:-false}")
    local oidc_generic_enabled
    oidc_generic_enabled=$(to_php_bool "${PA_OIDC_GENERIC_ENABLED:-false}")
    local oidc_generic_auto_discovery
    oidc_generic_auto_discovery=$(to_php_bool "${PA_OIDC_GENERIC_AUTO_DISCOVERY:-false}")

    # Convert SAML boolean values to lowercase
    local saml_enabled
    saml_enabled=$(to_php_bool "${PA_SAML_ENABLED:-false}")
    local saml_auto_provision
    saml_auto_provision=$(to_php_bool "${PA_SAML_AUTO_PROVISION:-true}")
    local saml_link_by_email
    saml_link_by_email=$(to_php_bool "${PA_SAML_LINK_BY_EMAIL:-true}")
    local saml_sync_user_info
    saml_sync_user_info=$(to_php_bool "${PA_SAML_SYNC_USER_INFO:-true}")
    local saml_allow_superuser_provisioning
    saml_allow_superuser_provisioning=$(to_php_bool "${PA_SAML_ALLOW_SUPERUSER_PROVISIONING:-false}")
    local remote_user_enabled remote_user_strip_realm remote_user_hide_login_form
    local remote_user_auto_provision remote_user_allow_superuser_provisioning remote_user_sync_user_info
    remote_user_enabled=$(to_php_bool "${PA_REMOTE_USER_ENABLED:-false}")
    remote_user_strip_realm=$(to_php_bool "${PA_REMOTE_USER_STRIP_REALM:-false}")
    remote_user_hide_login_form=$(to_php_bool "${PA_REMOTE_USER_HIDE_LOGIN_FORM:-false}")
    remote_user_auto_provision=$(to_php_bool "${PA_REMOTE_USER_AUTO_PROVISION:-true}")
    remote_user_allow_superuser_provisioning=$(to_php_bool "${PA_REMOTE_USER_ALLOW_SUPERUSER_PROVISIONING:-false}")
    remote_user_sync_user_info=$(to_php_bool "${PA_REMOTE_USER_SYNC_USER_INFO:-true}")
    local saml_azure_enabled
    saml_azure_enabled=$(to_php_bool "${PA_SAML_AZURE_ENABLED:-false}")
    local saml_okta_enabled
    saml_okta_enabled=$(to_php_bool "${PA_SAML_OKTA_ENABLED:-false}")
    local saml_auth0_enabled
    saml_auth0_enabled=$(to_php_bool "${PA_SAML_AUTH0_ENABLED:-false}")
    local saml_keycloak_enabled
    saml_keycloak_enabled=$(to_php_bool "${PA_SAML_KEYCLOAK_ENABLED:-false}")
    local saml_generic_enabled
    saml_generic_enabled=$(to_php_bool "${PA_SAML_GENERIC_ENABLED:-false}")

    # Convert MFA boolean values to lowercase
    local mfa_enabled
    mfa_enabled=$(to_php_bool "${PA_MFA_ENABLED:-false}")
    local mfa_app_enabled
    mfa_app_enabled=$(to_php_bool "${PA_MFA_APP_ENABLED:-true}")
    local mfa_email_enabled
    mfa_email_enabled=$(to_php_bool "${PA_MFA_EMAIL_ENABLED:-true}")

    # Convert module boolean values to lowercase
    local mod_csv_export_enabled
    mod_csv_export_enabled=$(to_php_bool "${PA_MODULE_CSV_EXPORT_ENABLED:-true}")
    local mod_zone_import_export_enabled
    mod_zone_import_export_enabled=$(to_php_bool "${PA_MODULE_ZONE_IMPORT_EXPORT_ENABLED:-false}")
    local mod_whois_enabled
    mod_whois_enabled=$(to_php_bool "${PA_MODULE_WHOIS_ENABLED:-false}")
    local mod_whois_restrict_to_admin
    mod_whois_restrict_to_admin=$(to_php_bool "${PA_MODULE_WHOIS_RESTRICT_TO_ADMIN:-true}")
    local mod_rdap_enabled
    mod_rdap_enabled=$(to_php_bool "${PA_MODULE_RDAP_ENABLED:-false}")
    local mod_rdap_restrict_to_admin
    mod_rdap_restrict_to_admin=$(to_php_bool "${PA_MODULE_RDAP_RESTRICT_TO_ADMIN:-true}")

    local mod_email_previews_enabled
    mod_email_previews_enabled=$(to_php_bool "${PA_MODULE_EMAIL_PREVIEWS_ENABLED:-false}")
    local mod_email_previews_restrict_to_admin
    mod_email_previews_restrict_to_admin=$(to_php_bool "${PA_MODULE_EMAIL_PREVIEWS_RESTRICT_TO_ADMIN:-true}")
    local mod_dns_wizards_enabled
    mod_dns_wizards_enabled=$(to_php_bool "${PA_MODULE_DNS_WIZARDS_ENABLED:-false}")

    # Record type lists: null keeps the application default, a list overrides it
    local domain_record_types="null"
    if [ -n "${PA_DNS_DOMAIN_RECORD_TYPES:-}" ]; then
        domain_record_types=$(php_str_array "${PA_DNS_DOMAIN_RECORD_TYPES}")
    fi

    local reverse_record_types="null"
    if [ -n "${PA_DNS_REVERSE_RECORD_TYPES:-}" ]; then
        reverse_record_types=$(php_str_array "${PA_DNS_REVERSE_RECORD_TYPES}")
    fi

    local dns_wizards_types
    dns_wizards_types=$(php_str_array "${PA_MODULE_DNS_WIZARDS_TYPES:-DMARC,SPF,DKIM,CAA,TLSA,SRV}")

    local top_record_types="null"
    if [ -n "${PA_DNS_TOP_RECORD_TYPES:-}" ]; then
        top_record_types=$(php_str_array "${PA_DNS_TOP_RECORD_TYPES}")
    fi

    local custom_tlds
    custom_tlds=$(php_str_array "${PA_DNS_CUSTOM_TLDS:-}")

    # Helper: convert key=value or key:value mapping to PHP associative array
    # Supports both = and : as delimiters (= preferred, : for backward compatibility)
    # Pipe (|) in a value produces a PHP array literal so a single external group
    # can map to multiple Poweradmin groups (e.g. 'team1=Editors|Viewers').
    # Single quotes are escaped, whitespace around commas/delimiters is trimmed.
    # With "dn" as $2 the keys may be LDAP DNs: items split on ';' and the pair on the last ':'
    parse_mapping() {
        local -; set -f
        local sep=',' dn_keys=0 item key val part items="" parts=""
        # A DN key carries '=' and ',' itself, so 'cn=x,dc=y:Tmpl' is one ';'-separated item
        if [[ "${2:-}" == dn && ( "$1" == *\;* || ( "$1" == *=* && "$1" == *:* ) ) ]]; then
            sep=';'; dn_keys=1
        fi
        local IFS="${sep}"
        for item in $1; do
            item="${item#"${item%%[![:space:]]*}"}"; item="${item%"${item##*[![:space:]]}"}"
            [ -n "${item}" ] || continue
            # = is the delimiter; a bare group:Template pair splits on the last colon
            if [[ "${dn_keys}" -eq 1 && "${item}" == *:* ]]; then
                key="${item%:*}"; val="${item##*:}"
            elif [[ "${item}" == *=* ]]; then
                key="${item%%=*}"; val="${item#*=}"
            elif [[ "${item}" == *:* ]]; then
                key="${item%:*}"; val="${item##*:}"
            else
                key="${item}"; val=""
            fi
            key="${key%"${key##*[![:space:]]}"}"; val="${val#"${val%%[![:space:]]*}"}"
            if [[ "${val}" == *\|* ]]; then
                parts=""
                local IFS='|'
                for part in ${val}; do
                    part="${part#"${part%%[![:space:]]*}"}"; part="${part%"${part##*[![:space:]]}"}"
                    parts="${parts}$(php_sq "${part}"), "
                done
                IFS="${sep}"
                items="${items}$(php_sq "${key}") => [${parts%, }], "
            else
                items="${items}$(php_sq "${key}") => $(php_sq "${val}"), "
            fi
        done
        printf '%s' "${items%, }"
    }

    # Process OIDC permission template mapping
    local oidc_permission_template_mapping="[]"
    if [ -n "${PA_OIDC_PERMISSION_TEMPLATE_MAPPING}" ]; then
        oidc_permission_template_mapping="[$(parse_mapping "${PA_OIDC_PERMISSION_TEMPLATE_MAPPING}")]"
    fi

    # Process OIDC group mapping
    local oidc_group_mapping="[]"
    if [ -n "${PA_OIDC_GROUP_MAPPING}" ]; then
        oidc_group_mapping="[$(parse_mapping "${PA_OIDC_GROUP_MAPPING}")]"
    fi

    local oidc_required_claims="[]"
    if [ -n "${PA_OIDC_REQUIRED_CLAIMS:-}" ]; then
        oidc_required_claims="[$(parse_mapping "${PA_OIDC_REQUIRED_CLAIMS}")]"
    fi

    # Process LDAP permission template and group mappings
    local ldap_permission_template_mapping="[]"
    if [ -n "${PA_LDAP_PERMISSION_TEMPLATE_MAPPING:-}" ]; then
        ldap_permission_template_mapping="[$(parse_mapping "${PA_LDAP_PERMISSION_TEMPLATE_MAPPING}" dn)]"
    fi

    local ldap_group_mapping="[]"
    if [ -n "${PA_LDAP_GROUP_MAPPING:-}" ]; then
        ldap_group_mapping="[$(parse_mapping "${PA_LDAP_GROUP_MAPPING}" dn)]"
    fi

    # Process SAML permission template mapping
    local saml_permission_template_mapping="[]"
    if [ -n "${PA_SAML_PERMISSION_TEMPLATE_MAPPING}" ]; then
        saml_permission_template_mapping="[$(parse_mapping "${PA_SAML_PERMISSION_TEMPLATE_MAPPING}")]"
    fi

    # Process SAML group mapping
    local saml_group_mapping="[]"
    if [ -n "${PA_SAML_GROUP_MAPPING}" ]; then
        saml_group_mapping="[$(parse_mapping "${PA_SAML_GROUP_MAPPING}")]"
    fi

    local saml_required_attributes="[]"
    if [ -n "${PA_SAML_REQUIRED_ATTRIBUTES:-}" ]; then
        saml_required_attributes="[$(parse_mapping "${PA_SAML_REQUIRED_ATTRIBUTES}")]"
    fi

    # Process remote user permission template and group mappings
    local remote_user_permission_template_mapping="[]"
    if [ -n "${PA_REMOTE_USER_PERMISSION_TEMPLATE_MAPPING:-}" ]; then
        remote_user_permission_template_mapping="[$(parse_mapping "${PA_REMOTE_USER_PERMISSION_TEMPLATE_MAPPING}")]"
    fi

    local remote_user_group_mapping="[]"
    if [ -n "${PA_REMOTE_USER_GROUP_MAPPING:-}" ]; then
        remote_user_group_mapping="[$(parse_mapping "${PA_REMOTE_USER_GROUP_MAPPING}")]"
    fi

    # Process WHOIS custom servers mapping
    local whois_custom_servers="[]"
    if [ -n "${PA_MODULE_WHOIS_CUSTOM_SERVERS:-}" ]; then
        whois_custom_servers="[$(parse_mapping "${PA_MODULE_WHOIS_CUSTOM_SERVERS}")]"
    fi

    # Process RDAP custom servers mapping
    local rdap_custom_servers="[]"
    if [ -n "${PA_MODULE_RDAP_CUSTOM_SERVERS:-}" ]; then
        rdap_custom_servers="[$(parse_mapping "${PA_MODULE_RDAP_CUSTOM_SERVERS}")]"
    fi

    # Ensure parent directory exists for custom config paths
    mkdir -p "$(dirname "${CONFIG_FILE}")"

    # Convert database SSL boolean values to lowercase
    local db_ssl
    db_ssl=$(to_php_bool "${DB_SSL:-false}")
    local db_ssl_verify
    db_ssl_verify=$(to_php_bool "${DB_SSL_VERIFY:-false}")

    # Braces cannot sit inside a ${VAR:-default} expansion, so these defaults are assigned first
    local saml_azure_entity_id='https://sts.windows.net/{tenant}/'
    local saml_azure_sso_url='https://login.microsoftonline.com/{tenant}/saml2'
    local saml_azure_slo_url='https://login.microsoftonline.com/{tenant}/saml2'
    [ -n "${PA_SAML_AZURE_ENTITY_ID:-}" ] && saml_azure_entity_id="${PA_SAML_AZURE_ENTITY_ID}"
    [ -n "${PA_SAML_AZURE_SSO_URL:-}" ] && saml_azure_sso_url="${PA_SAML_AZURE_SSO_URL}"
    [ -n "${PA_SAML_AZURE_SLO_URL:-}" ] && saml_azure_slo_url="${PA_SAML_AZURE_SLO_URL}"

    # The file holds credentials: never create it world-readable
    previous_umask=$(umask)
    umask 077
    cat > "${CONFIG_FILE}" << EOF
<?php

return [
    'database' => [
        'type' => $(php_sq "${DB_TYPE}"),
        'host' => $(php_sq "${DB_HOST:-}"),
        'port' => $(php_sq "${DB_PORT:-}"),
        'user' => $(php_sq "${DB_USER:-}"),
        'password' => $(php_sq "${DB_PASS:-}"),
        'name' => $(php_sq "${DB_NAME:-}"),
        'file' => $(php_sq "${DB_FILE:-/db/pdns.db}"),
        'charset' => $(php_sq "${DB_CHARSET:-latin1}"),
        'pdns_db_name' => $(php_sq "${PA_PDNS_DB_NAME:-}"),
        'sqlite_wal' => $(to_php_bool "${DB_SQLITE_WAL:-true}"),
        'ssl' => ${db_ssl},
        'ssl_verify' => ${db_ssl_verify},
        'ssl_ca' => $(php_sq "${DB_SSL_CA:-}"),
        'ssl_key' => $(php_sq "${DB_SSL_KEY:-}"),
        'ssl_cert' => $(php_sq "${DB_SSL_CERT:-}"),
    ],
    'dns' => [
        'backend' => $(php_sq "${PA_DNS_BACKEND:-sql}"),
        'hostmaster' => $(php_sq "${DNS_HOSTMASTER:-hostmaster.example.com}"),
        'ns1' => $(php_sq "${DNS_NS1:-ns1.example.com}"),
        'ns2' => $(php_sq "${DNS_NS2:-ns2.example.com}"),
        'ns3' => $(php_sq "${DNS_NS3:-}"),
        'ns4' => $(php_sq "${DNS_NS4:-}"),
        'ttl' => $(php_num PA_DNS_TTL "${PA_DNS_TTL:-86400}" 86400),
        'ttl_reverse' => $(php_num PA_DNS_TTL_REVERSE "${PA_DNS_TTL_REVERSE:-null}" null),
        'soa_refresh' => $(php_num PA_DNS_SOA_REFRESH "${PA_DNS_SOA_REFRESH:-28800}" 28800),
        'soa_retry' => $(php_num PA_DNS_SOA_RETRY "${PA_DNS_SOA_RETRY:-7200}" 7200),
        'soa_expire' => $(php_num PA_DNS_SOA_EXPIRE "${PA_DNS_SOA_EXPIRE:-604800}" 604800),
        'soa_minimum' => $(php_num PA_DNS_SOA_MINIMUM "${PA_DNS_SOA_MINIMUM:-86400}" 86400),
        'zone_type_default' => $(php_sq "${PA_DNS_ZONE_TYPE_DEFAULT:-MASTER}"),
        'soa_edit' => $(php_sq "${PA_DNS_SOA_EDIT:-}"),
        'soa_edit_api' => $(php_sq "${PA_DNS_SOA_EDIT_API:-}"),
        'default_zone_template' => ${dns_default_zone_template},
        'zone_ownership_mode' => $(php_sq "${PA_DNS_ZONE_OWNERSHIP_MODE:-both}"),
        'sync_zone_owner_to_account' => ${dns_sync_zone_owner_to_account},
        'adopt_zone_owner_from_account' => ${dns_adopt_zone_owner_from_account},
        'parent_zone_ownership_check' => ${dns_parent_zone_ownership_check},
        'default_max_zones_per_user' => $(php_uint PA_DNS_DEFAULT_MAX_ZONES_PER_USER "${PA_DNS_DEFAULT_MAX_ZONES_PER_USER:-null}" null),
        'default_max_zones_per_group' => $(php_uint PA_DNS_DEFAULT_MAX_ZONES_PER_GROUP "${PA_DNS_DEFAULT_MAX_ZONES_PER_GROUP:-null}" null),
        'strict_tld_check' => ${dns_strict_tld_check},
        'top_level_tld_check' => ${dns_top_level_tld_check},
        'third_level_check' => ${dns_third_level_check},
        'txt_auto_quote' => ${dns_txt_auto_quote},
        'prevent_duplicate_ptr' => ${dns_prevent_duplicate_ptr},
        'bump_serial_on_unchanged_save' => ${dns_bump_serial_on_unchanged_save},
        'custom_tlds' => ${custom_tlds},
        'domain_record_types' => ${domain_record_types},
        'reverse_record_types' => ${reverse_record_types},
        'top_record_types' => ${top_record_types},
    ],
    'dnssec' => [
        'enabled' => ${dnssec_enabled},
    ],
    'security' => [
        'session_key' => $(php_sq "${session_key}"),
        'password_encryption' => $(php_sq "${PA_PASSWORD_ENCRYPTION:-bcrypt}"),
        'password_cost' => $(php_num PA_PASSWORD_COST "${PA_PASSWORD_COST:-12}" 12),
        'login_token_validation' => ${login_token_validation},
        'global_token_validation' => ${global_token_validation},
        'trusted_proxies' => ${trusted_proxies_php},
        'client_ip_header' => $(php_sq "$(client_ip_header)"),
        'password_policy' => [
            'enable_password_rules' => ${password_rules_enabled},
            'min_length' => $(php_num PA_PASSWORD_MIN_LENGTH "${PA_PASSWORD_MIN_LENGTH:-6}" 6),
            'require_uppercase' => ${password_require_uppercase},
            'require_lowercase' => ${password_require_lowercase},
            'require_numbers' => ${password_require_numbers},
            'require_special' => ${password_require_special},
            'special_characters' => $(php_sq "${password_special_characters}"),
        ],
        'account_lockout' => [
            'enable_lockout' => ${lockout_enabled},
            'lockout_attempts' => $(php_num PA_LOCKOUT_ATTEMPTS "${PA_LOCKOUT_ATTEMPTS:-5}" 5),
            'lockout_duration' => $(php_num PA_LOCKOUT_DURATION "${PA_LOCKOUT_DURATION:-15}" 15),
            'track_ip_address' => ${lockout_track_ip},
            'username_attempts' => $(php_num PA_LOCKOUT_USERNAME_ATTEMPTS "${PA_LOCKOUT_USERNAME_ATTEMPTS:-0}" 0),
            'clear_attempts_on_success' => ${lockout_clear_on_success},
            'whitelist_ip_addresses' => ${lockout_whitelist_ips},
            'blacklist_ip_addresses' => ${lockout_blacklist_ips},
        ],
        'mfa' => [
            'enabled' => ${mfa_enabled},
            'enforced' => ${mfa_enforced},
            'app_enabled' => ${mfa_app_enabled},
            'email_enabled' => ${mfa_email_enabled},
            'skip_for_external_auth' => ${mfa_skip_for_external_auth},
            'recovery_codes' => $(php_num PA_MFA_RECOVERY_CODES "${PA_MFA_RECOVERY_CODES:-8}" 8),
            'recovery_code_length' => $(php_num PA_MFA_RECOVERY_CODE_LENGTH "${PA_MFA_RECOVERY_CODE_LENGTH:-10}" 10),
            'max_verify_attempts' => $(php_num PA_MFA_MAX_VERIFY_ATTEMPTS "${PA_MFA_MAX_VERIFY_ATTEMPTS:-5}" 5),
            'verify_lockout_duration' => $(php_num PA_MFA_VERIFY_LOCKOUT_DURATION "${PA_MFA_VERIFY_LOCKOUT_DURATION:-15}" 15),
        ],
        'password_reset' => [
            'enabled' => ${password_reset_enabled},
            'token_lifetime' => $(php_num PA_PASSWORD_RESET_TOKEN_LIFETIME "${PA_PASSWORD_RESET_TOKEN_LIFETIME:-3600}" 3600),
            'rate_limit_attempts' => $(php_num PA_PASSWORD_RESET_RATE_LIMIT_ATTEMPTS "${PA_PASSWORD_RESET_RATE_LIMIT_ATTEMPTS:-5}" 5),
            'rate_limit_window' => $(php_num PA_PASSWORD_RESET_RATE_LIMIT_WINDOW "${PA_PASSWORD_RESET_RATE_LIMIT_WINDOW:-3600}" 3600),
            'min_time_between_requests' => $(php_num PA_PASSWORD_RESET_MIN_TIME_BETWEEN "${PA_PASSWORD_RESET_MIN_TIME_BETWEEN:-60}" 60),
        ],
        'username_recovery' => [
            'enabled' => ${username_recovery_enabled},
            'rate_limit_attempts' => $(php_num PA_USERNAME_RECOVERY_RATE_LIMIT_ATTEMPTS "${PA_USERNAME_RECOVERY_RATE_LIMIT_ATTEMPTS:-5}" 5),
            'rate_limit_window' => $(php_num PA_USERNAME_RECOVERY_RATE_LIMIT_WINDOW "${PA_USERNAME_RECOVERY_RATE_LIMIT_WINDOW:-3600}" 3600),
            'min_time_between_requests' => $(php_num PA_USERNAME_RECOVERY_MIN_TIME_BETWEEN "${PA_USERNAME_RECOVERY_MIN_TIME_BETWEEN:-60}" 60),
        ],
        'recaptcha' => [
            'enabled' => ${recaptcha_enabled},
            'site_key' => $(php_sq "${PA_RECAPTCHA_SITE_KEY:-}"),
            'secret_key' => $(php_sq "${PA_RECAPTCHA_SECRET_KEY:-}"),
            'version' => $(php_sq "${PA_RECAPTCHA_VERSION:-v3}"),
            'v3_threshold' => $(php_num PA_RECAPTCHA_V3_THRESHOLD "${PA_RECAPTCHA_V3_THRESHOLD:-0.5}" 0.5),
        ],
    ],
    'mail' => [
        'enabled' => ${mail_enabled},
        'transport' => $(php_sq "${PA_MAIL_TRANSPORT:-php}"),
        'host' => $(php_sq "${PA_SMTP_HOST:-}"),
        'port' => $(php_num PA_SMTP_PORT "${PA_SMTP_PORT:-587}" 587),
        'username' => $(php_sq "${PA_SMTP_USER:-}"),
        'password' => $(php_sq "${PA_SMTP_PASSWORD:-}"),
        'encryption' => $(php_sq "${PA_SMTP_ENCRYPTION:-tls}"),
        'from' => $(php_sq "${PA_MAIL_FROM:-}"),
        'from_name' => $(php_sq "${PA_MAIL_FROM_NAME:-}"),
        'return_path' => $(php_sq "${PA_MAIL_RETURN_PATH:-poweradmin@example.com}"),
        'auth' => ${mail_auth},
        'sendmail_path' => $(php_sq "${PA_SENDMAIL_PATH:-/usr/sbin/sendmail -t -i}"),
    ],
    'permissions' => [
        'show_user_access_templates' => ${show_user_access_templates},
        'show_group_access_templates' => ${show_group_access_templates},
    ],
    'notifications' => [
        'zone_access_enabled' => ${notification_zone_access},
        'change_request_enabled' => ${notification_change_request},
        'change_request_soa_contact' => ${notification_change_request_soa_contact},
    ],
    'approval' => [
        'enabled' => ${approval_enabled},
        'require_review_for_all' => ${approval_require_review_for_all},
        'allow_self_approval' => ${approval_allow_self_approval},
    ],
    'interface' => [
        'title' => $(php_sq "${PA_APP_TITLE:-Poweradmin}"),
        'base_url' => $(php_sq "${PA_BASE_URL:-}"),
        'language' => $(php_sq "${PA_DEFAULT_LANGUAGE:-en_EN}"),
        'enabled_languages' => $(php_sq "${PA_ENABLED_LANGUAGES:-cs_CZ,de_DE,en_EN,es_ES,fr_FR,it_IT,ja_JP,lt_LT,nb_NO,nl_NL,pl_PL,pt_PT,ru_RU,tr_TR,zh_CN}"),
        'session_timeout' => $(php_num PA_SESSION_TIMEOUT "${PA_SESSION_TIMEOUT:-1800}" 1800),
        'session_max_lifetime' => $(php_num PA_SESSION_MAX_LIFETIME "${PA_SESSION_MAX_LIFETIME:-0}" 0),
        'rows_per_page' => $(php_num PA_ROWS_PER_PAGE "${PA_ROWS_PER_PAGE:-10}" 10),
        'theme' => $(php_sq "${PA_THEME:-default}"),
        'style' => $(php_sq "${PA_STYLE:-light}"),
        'theme_base_path' => $(php_sq "${PA_THEME_BASE_PATH:-templates}"),
        'favicon_path' => $(php_sq "${PA_FAVICON_PATH:-}"),
        'logo_path' => $(php_sq "${PA_LOGO_PATH:-}"),
        'base_url_prefix' => $(php_sq "${PA_BASE_URL_PREFIX:-}"),
        'application_url' => $(php_sq "${PA_APPLICATION_URL:-}"),
        'web_enabled' => ${web_enabled},
        'frame_ancestors' => $(php_str_array "${PA_FRAME_ANCESTORS:-}"),
        'show_record_id' => ${show_record_id},
        'show_add_record_form' => ${show_add_record_form},
        'show_record_edit_button' => ${show_record_edit_button},
        'show_record_delete_button' => ${show_record_delete_button},
        'position_record_form_top' => ${position_record_form_top},
        'position_save_button_top' => ${position_save_button_top},
        'show_zone_comments' => ${show_zone_comments},
        'show_record_comments' => ${show_record_comments},
        'show_zone_limit_column' => ${show_zone_limit_column},
        'display_serial_in_zone_list' => ${display_serial_in_zone_list},
        'display_signed_serial_in_zone_list' => ${display_signed_serial_in_zone_list},
        'display_template_in_zone_list' => ${display_template_in_zone_list},
        'display_owner_in_zone_list' => ${display_owner_in_zone_list},
        'display_group_in_zone_list' => ${display_group_in_zone_list},
        'display_fullname_in_zone_list' => ${display_fullname_in_zone_list},
        'search_group_records' => ${search_group_records},
        'reverse_zone_sort' => $(php_sq "${PA_REVERSE_ZONE_SORT:-natural}"),
        'show_pdns_status' => ${show_pdns_status},
        'add_reverse_record' => ${add_reverse_record},
        'add_domain_record' => ${add_domain_record},
        'display_hostname_only' => ${display_hostname_only},
        'enable_consistency_checks' => ${enable_consistency_checks},
        'show_dashboard_stats' => ${show_dashboard_stats},
        'avatar_oauth_enabled' => ${avatar_oauth_enabled},
        'avatar_gravatar_enabled' => ${avatar_gravatar_enabled},
        'avatar_priority' => $(php_sq "${PA_AVATAR_PRIORITY:-oauth}"),
        'avatar_size' => $(php_num PA_AVATAR_SIZE "${PA_AVATAR_SIZE:-40}" 40),
        'show_forward_zone_associations' => ${show_forward_zone_associations},
        'show_zone_record_count' => ${show_zone_record_count},
        'wide_layout' => ${wide_layout},
    ],
    'api' => [
        'enabled' => ${api_enabled},
        'basic_auth_enabled' => ${api_basic_auth_enabled},
        'basic_auth_realm' => $(php_sq "${PA_API_BASIC_AUTH_REALM:-Poweradmin API}"),
        'docs_enabled' => ${api_docs_enabled},
        'max_keys_per_user' => $(php_num PA_API_MAX_KEYS_PER_USER "${PA_API_MAX_KEYS_PER_USER:-5}" 5),
        'bulk_max_operations' => $(php_num PA_API_BULK_MAX_OPERATIONS "${PA_API_BULK_MAX_OPERATIONS:-1000}" 1000),
    ],
    'health' => [
        'enabled' => ${health_enabled},
        'ping_enabled' => ${health_ping_enabled},
        'db_timeout' => $(php_num PA_HEALTH_DB_TIMEOUT "${PA_HEALTH_DB_TIMEOUT:-2}" 2),
        'pdns_timeout' => $(php_num PA_HEALTH_PDNS_TIMEOUT "${PA_HEALTH_PDNS_TIMEOUT:-2}" 2),
        'token' => $(php_sq "${PA_HEALTH_TOKEN:-}"),
        'cache_seconds' => $(php_num PA_HEALTH_CACHE_SECONDS "${PA_HEALTH_CACHE_SECONDS:-0}" 0),
    ],
    'metrics' => [
        'enabled' => ${metrics_enabled},
        'require_auth' => ${metrics_require_auth},
        'count_records' => ${metrics_count_records},
    ],
    'user_agreement' => [
        'enabled' => ${user_agreement_enabled},
        'current_version' => $(php_sq "${PA_USER_AGREEMENT_VERSION:-1.0}"),
        'require_on_version_change' => ${user_agreement_require_on_change},
    ],
    'pdns_api' => [
        'display_name' => $(php_sq "${PA_PDNS_DISPLAY_NAME:-PowerDNS}"),
        'url' => $(php_sq "${PA_PDNS_API_URL:-}"),
        'key' => $(php_sq "${PA_PDNS_API_KEY:-}"),
        'server_name' => $(php_sq "${PA_PDNS_SERVER_NAME:-localhost}"),
        'timeout' => $(php_num PA_PDNS_API_TIMEOUT "${PA_PDNS_API_TIMEOUT:-10}" 10),
        'large_zone_threshold' => $(php_uint PA_PDNS_API_LARGE_ZONE_THRESHOLD "${PA_PDNS_API_LARGE_ZONE_THRESHOLD:-0}" 0),
        'large_zones' => $(php_str_array "${PA_PDNS_API_LARGE_ZONES:-}"),
        'webserver_username' => $(php_sq "${PA_PDNS_WEBSERVER_USERNAME:-}"),
        'webserver_password' => $(php_sq "${PA_PDNS_WEBSERVER_PASSWORD:-}"),
    ],
    'ldap' => [
        'enabled' => ${ldap_enabled},
        'debug' => ${ldap_debug},
        'uri' => $(php_sq "${PA_LDAP_URI:-}"),
        'base_dn' => $(php_sq "${PA_LDAP_BASE_DN:-}"),
        'bind_dn' => $(php_sq "${PA_LDAP_BIND_DN:-}"),
        'bind_password' => $(php_sq "${PA_LDAP_BIND_PASSWORD:-}"),
        'user_attribute' => $(php_sq "${PA_LDAP_USER_ATTRIBUTE:-uid}"),
        'protocol_version' => $(php_num PA_LDAP_PROTOCOL_VERSION "${PA_LDAP_PROTOCOL_VERSION:-3}" 3),
        'search_filter' => $(php_sq "${PA_LDAP_SEARCH_FILTER:-}"),
        'sync_user_info' => ${ldap_sync_user_info},
        'fullname_attribute' => $(php_sq "${PA_LDAP_FULLNAME_ATTRIBUTE:-displayName}"),
        'email_attribute' => $(php_sq "${PA_LDAP_EMAIL_ATTRIBUTE:-mail}"),
        'auto_provision' => ${ldap_auto_provision},
        'allow_superuser_provisioning' => ${ldap_allow_superuser_provisioning},
        'default_permission_template' => $(php_sq "${PA_LDAP_DEFAULT_PERMISSION_TEMPLATE:-Guest}"),
        'groups_attribute' => $(php_sq "${PA_LDAP_GROUPS_ATTRIBUTE:-memberOf}"),
        'permission_template_mapping' => ${ldap_permission_template_mapping},
        'group_mapping' => ${ldap_group_mapping},
        'session_cache_timeout' => $(php_num PA_LDAP_SESSION_CACHE_TIMEOUT "${PA_LDAP_SESSION_CACHE_TIMEOUT:-300}" 300),
    ],
    'logging' => [
        'type' => $(php_sq "${PA_LOGGING_TYPE:-null}"),
        'level' => $(php_sq "${PA_LOGGING_LEVEL:-info}"),
        'database_enabled' => ${logging_database_enabled},
        'syslog_enabled' => ${logging_syslog_enabled},
        'syslog_identity' => $(php_sq "${PA_LOGGING_SYSLOG_IDENTITY:-poweradmin}"),
        'syslog_facility' => $(php_log_facility PA_LOGGING_SYSLOG_FACILITY "${PA_LOGGING_SYSLOG_FACILITY:-LOG_USER}" LOG_USER),
        'require_change_comment' => ${logging_require_change_comment},
        'api_request_logging' => ${logging_api_request_logging},
        'api_log_retention_days' => $(php_num PA_LOGGING_API_LOG_RETENTION_DAYS "${PA_LOGGING_API_LOG_RETENTION_DAYS:-0}" 0),
    ],
    'misc' => [
        'display_stats' => ${display_stats},
        'timezone' => $(php_sq "${PA_TIMEZONE:-UTC}"),
        'record_comments_sync' => ${record_comments_sync},
        'edit_conflict_resolution' => $(php_sq "${PA_EDIT_CONFLICT_RESOLUTION:-last_writer_wins}"),
        'display_errors' => ${display_errors},
        'show_generated_passwords' => ${show_generated_passwords},
        'template_cache' => ${template_cache},
        'template_cache_path' => $(php_sq "${PA_TEMPLATE_CACHE_PATH:-}"),
    ],
    'oidc' => [
        'enabled' => ${oidc_enabled},
        'auto_provision' => ${oidc_auto_provision},
        'link_by_email' => ${oidc_link_by_email},
        'require_verified_email' => ${oidc_require_verified_email},
        'sync_user_info' => ${oidc_sync_user_info},
        'verify_id_token' => ${oidc_verify_id_token},
        'allow_superuser_provisioning' => ${oidc_allow_superuser_provisioning},
        'default_permission_template' => $(php_sq "${PA_OIDC_DEFAULT_PERMISSION_TEMPLATE:-Guest}"),
        'required_claims' => ${oidc_required_claims},
        'permission_template_mapping' => ${oidc_permission_template_mapping},
        'group_mapping' => ${oidc_group_mapping},
        'providers' => [
EOF

    # Add Azure configuration if enabled
    if [ "${oidc_azure_enabled}" = "true" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'azure' => [
                'name' => $(php_sq "${PA_OIDC_AZURE_NAME:-Microsoft Azure AD}"),
                'display_name' => $(php_sq "${PA_OIDC_AZURE_DISPLAY_NAME:-Sign in with Microsoft}"),
                'client_id' => $(php_sq "${PA_OIDC_AZURE_CLIENT_ID:-}"),
                'client_secret' => $(php_sq "${PA_OIDC_AZURE_CLIENT_SECRET:-}"),
                'tenant' => $(php_sq "${PA_OIDC_AZURE_TENANT:-common}"),
                'auto_discovery' => ${oidc_azure_auto_discovery},
                'metadata_url' => 'https://login.microsoftonline.com/{tenant}/v2.0/.well-known/openid-configuration',
                'scopes' => 'openid profile email',
                'user_mapping' => [
                    'username' => 'email',
                    'email' => 'email',
                    'first_name' => 'given_name',
                    'last_name' => 'family_name',
                    'display_name' => 'name',
                    'groups' => 'groups',
                    'subject' => 'sub',
                ],
            ],
EOF
    fi

    # Add Google configuration if enabled
    if [ "${oidc_google_enabled}" = "true" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'google' => [
                'name' => $(php_sq "${PA_OIDC_GOOGLE_NAME:-Google}"),
                'display_name' => $(php_sq "${PA_OIDC_GOOGLE_DISPLAY_NAME:-Sign in with Google}"),
                'client_id' => $(php_sq "${PA_OIDC_GOOGLE_CLIENT_ID:-}"),
                'client_secret' => $(php_sq "${PA_OIDC_GOOGLE_CLIENT_SECRET:-}"),
                'auto_discovery' => ${oidc_google_auto_discovery},
                'metadata_url' => 'https://accounts.google.com/.well-known/openid-configuration',
                'scopes' => 'openid profile email',
                'user_mapping' => [
                    'username' => 'email',
                    'email' => 'email',
                    'first_name' => 'given_name',
                    'last_name' => 'family_name',
                    'display_name' => 'name',
                    'groups' => 'groups',
                ],
            ],
EOF
    fi

    # Add GitHub configuration if enabled (OAuth 2.0, not OIDC)
    if [ "${oidc_github_enabled}" = "true" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'github' => [
                'name' => $(php_sq "${PA_OIDC_GITHUB_NAME:-GitHub}"),
                'display_name' => $(php_sq "${PA_OIDC_GITHUB_DISPLAY_NAME:-Sign in with GitHub}"),
                'client_id' => $(php_sq "${PA_OIDC_GITHUB_CLIENT_ID:-}"),
                'client_secret' => $(php_sq "${PA_OIDC_GITHUB_CLIENT_SECRET:-}"),
                'auto_discovery' => false,
                'authorize_url' => 'https://github.com/login/oauth/authorize',
                'token_url' => 'https://github.com/login/oauth/access_token',
                'userinfo_url' => 'https://api.github.com/user',
                'emails_url' => 'https://api.github.com/user/emails',
                'scopes' => 'read:user user:email',
                'user_mapping' => [
                    'username' => 'login',
                    'email' => 'email',
                    'display_name' => 'name',
                    'subject' => 'id',
                    'avatar' => 'avatar_url',
                ],
            ],
EOF
    fi

    # Add Generic OIDC configuration if enabled (for Authentik, Keycloak, Okta, etc.)
    if [ "${oidc_generic_enabled}" = "true" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'generic' => [
                'name' => $(php_sq "${PA_OIDC_GENERIC_NAME:-Generic OIDC}"),
                'display_name' => $(php_sq "${PA_OIDC_GENERIC_DISPLAY_NAME:-Sign in with OIDC}"),
                'client_id' => $(php_sq "${PA_OIDC_GENERIC_CLIENT_ID:-}"),
                'client_secret' => $(php_sq "${PA_OIDC_GENERIC_CLIENT_SECRET:-}"),
                'auto_discovery' => ${oidc_generic_auto_discovery},
                'metadata_url' => $(php_sq "${PA_OIDC_GENERIC_METADATA_URL:-}"),
                'authorize_url' => $(php_sq "${PA_OIDC_GENERIC_AUTHORIZE_URL:-}"),
                'token_url' => $(php_sq "${PA_OIDC_GENERIC_TOKEN_URL:-}"),
                'userinfo_url' => $(php_sq "${PA_OIDC_GENERIC_USERINFO_URL:-}"),
                'logout_url' => $(php_sq "${PA_OIDC_GENERIC_LOGOUT_URL:-}"),
                'emails_url' => $(php_sq "${PA_OIDC_GENERIC_EMAILS_URL:-}"),
                'scopes' => $(php_sq "${PA_OIDC_GENERIC_SCOPES:-openid profile email}"),
                'user_mapping' => [
                    'username' => $(php_sq "${PA_OIDC_GENERIC_USERNAME_ATTR:-preferred_username}"),
                    'email' => $(php_sq "${PA_OIDC_GENERIC_EMAIL_ATTR:-email}"),
                    'first_name' => $(php_sq "${PA_OIDC_GENERIC_FIRST_NAME_ATTR:-given_name}"),
                    'last_name' => $(php_sq "${PA_OIDC_GENERIC_LAST_NAME_ATTR:-family_name}"),
                    'display_name' => $(php_sq "${PA_OIDC_GENERIC_DISPLAY_NAME_ATTR:-name}"),
                    'groups' => $(php_sq "${PA_OIDC_GENERIC_GROUPS_ATTR:-groups}"),
                ],
            ],
EOF
    fi

    cat >> "${CONFIG_FILE}" << EOF
        ],
    ],
    'saml' => [
        'enabled' => ${saml_enabled},
        'auto_provision' => ${saml_auto_provision},
        'link_by_email' => ${saml_link_by_email},
        'sync_user_info' => ${saml_sync_user_info},
        'allow_superuser_provisioning' => ${saml_allow_superuser_provisioning},
        'default_permission_template' => $(php_sq "${PA_SAML_DEFAULT_PERMISSION_TEMPLATE:-Guest}"),
        'required_attributes' => ${saml_required_attributes},
        'permission_template_mapping' => ${saml_permission_template_mapping},
        'group_mapping' => ${saml_group_mapping},

        // Service Provider (SP) Settings - Your PowerAdmin instance
        'sp' => [
EOF

    # Add SP settings - use environment variables if set, otherwise auto-generate from PA_BASE_URL
    if [ -n "${PA_SAML_SP_ENTITY_ID}" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'entity_id' => $(php_sq "${PA_SAML_SP_ENTITY_ID}"),
EOF
    elif [ -n "${PA_BASE_URL}" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'entity_id' => $(php_sq "${PA_BASE_URL}/saml/metadata"),
EOF
    fi

    if [ -n "${PA_SAML_SP_ACS_URL}" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'assertion_consumer_service_url' => $(php_sq "${PA_SAML_SP_ACS_URL}"),
EOF
    elif [ -n "${PA_BASE_URL}" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'assertion_consumer_service_url' => $(php_sq "${PA_BASE_URL}/saml/acs"),
EOF
    fi

    if [ -n "${PA_SAML_SP_SLS_URL}" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'single_logout_service_url' => $(php_sq "${PA_SAML_SP_SLS_URL}"),
EOF
    elif [ -n "${PA_BASE_URL}" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'single_logout_service_url' => $(php_sq "${PA_BASE_URL}/saml/sls"),
EOF
    fi

    # Always include name_id_format, x509cert, and private_key (they have sensible defaults or can be empty)
    cat >> "${CONFIG_FILE}" << EOF
            'name_id_format' => $(php_sq "${PA_SAML_SP_NAME_ID_FORMAT:-urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress}"),
            'x509cert' => $(php_sq "${PA_SAML_SP_X509_CERT:-}"),
            'private_key' => $(php_sq "${PA_SAML_SP_PRIVATE_KEY:-}"),
        ],

        // Provider configurations
        'providers' => [
EOF

    # Add Azure SAML configuration if enabled
    if [ "${saml_azure_enabled}" = "true" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'azure' => [
                'enabled' => true,
                'name' => $(php_sq "${PA_SAML_AZURE_NAME:-Microsoft Azure AD SAML}"),
                'display_name' => $(php_sq "${PA_SAML_AZURE_DISPLAY_NAME:-Sign in with Microsoft (SAML)}"),
                'entity_id' => $(php_sq "${saml_azure_entity_id}"),
                'sso_url' => $(php_sq "${saml_azure_sso_url}"),
                'slo_url' => $(php_sq "${saml_azure_slo_url}"),
                'x509cert' => $(php_sq "${PA_SAML_AZURE_X509_CERT:-}"),
                'allow_idp_initiated' => $(to_php_bool "${PA_SAML_AZURE_ALLOW_IDP_INITIATED:-false}"),
                'user_mapping' => [
                    'username' => $(php_sq "${PA_SAML_AZURE_USERNAME_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress}"),
                    'email' => $(php_sq "${PA_SAML_AZURE_EMAIL_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress}"),
                    'first_name' => $(php_sq "${PA_SAML_AZURE_FIRST_NAME_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname}"),
                    'last_name' => $(php_sq "${PA_SAML_AZURE_LAST_NAME_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname}"),
                    'display_name' => $(php_sq "${PA_SAML_AZURE_DISPLAY_NAME_ATTR:-http://schemas.microsoft.com/identity/claims/displayname}"),
                    'groups' => $(php_sq "${PA_SAML_AZURE_GROUPS_ATTR:-http://schemas.microsoft.com/ws/2008/06/identity/claims/groups}"),
                ],
            ],
EOF
    fi

    # Add Okta SAML configuration if enabled
    if [ "${saml_okta_enabled}" = "true" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'okta' => [
                'enabled' => true,
                'name' => $(php_sq "${PA_SAML_OKTA_NAME:-Okta}"),
                'display_name' => $(php_sq "${PA_SAML_OKTA_DISPLAY_NAME:-Sign in with Okta (SAML)}"),
                'entity_id' => $(php_sq "${PA_SAML_OKTA_ENTITY_ID:-}"),
                'sso_url' => $(php_sq "${PA_SAML_OKTA_SSO_URL:-}"),
                'slo_url' => $(php_sq "${PA_SAML_OKTA_SLO_URL:-}"),
                'x509cert' => $(php_sq "${PA_SAML_OKTA_X509_CERT:-}"),
                'allow_idp_initiated' => $(to_php_bool "${PA_SAML_OKTA_ALLOW_IDP_INITIATED:-false}"),
                'user_mapping' => [
                    'username' => $(php_sq "${PA_SAML_OKTA_USERNAME_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name}"),
                    'email' => $(php_sq "${PA_SAML_OKTA_EMAIL_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress}"),
                    'first_name' => $(php_sq "${PA_SAML_OKTA_FIRST_NAME_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname}"),
                    'last_name' => $(php_sq "${PA_SAML_OKTA_LAST_NAME_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname}"),
                    'display_name' => $(php_sq "${PA_SAML_OKTA_DISPLAY_NAME_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/displayname}"),
                    'groups' => $(php_sq "${PA_SAML_OKTA_GROUPS_ATTR:-groups}"),
                ],
            ],
EOF
    fi

    # Add Auth0 SAML configuration if enabled
    if [ "${saml_auth0_enabled}" = "true" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'auth0' => [
                'enabled' => true,
                'name' => $(php_sq "${PA_SAML_AUTH0_NAME:-Auth0}"),
                'display_name' => $(php_sq "${PA_SAML_AUTH0_DISPLAY_NAME:-Sign in with Auth0 (SAML)}"),
                'entity_id' => $(php_sq "${PA_SAML_AUTH0_ENTITY_ID:-}"),
                'sso_url' => $(php_sq "${PA_SAML_AUTH0_SSO_URL:-}"),
                'slo_url' => $(php_sq "${PA_SAML_AUTH0_SLO_URL:-}"),
                'x509cert' => $(php_sq "${PA_SAML_AUTH0_X509_CERT:-}"),
                'allow_idp_initiated' => $(to_php_bool "${PA_SAML_AUTH0_ALLOW_IDP_INITIATED:-false}"),
                'user_mapping' => [
                    'username' => $(php_sq "${PA_SAML_AUTH0_USERNAME_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/nameidentifier}"),
                    'email' => $(php_sq "${PA_SAML_AUTH0_EMAIL_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress}"),
                    'first_name' => $(php_sq "${PA_SAML_AUTH0_FIRST_NAME_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname}"),
                    'last_name' => $(php_sq "${PA_SAML_AUTH0_LAST_NAME_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname}"),
                    'display_name' => $(php_sq "${PA_SAML_AUTH0_DISPLAY_NAME_ATTR:-http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name}"),
                    'groups' => $(php_sq "${PA_SAML_AUTH0_GROUPS_ATTR:-groups}"),
                ],
            ],
EOF
    fi

    # Add Keycloak SAML configuration if enabled
    if [ "${saml_keycloak_enabled}" = "true" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'keycloak' => [
                'enabled' => true,
                'name' => $(php_sq "${PA_SAML_KEYCLOAK_NAME:-Keycloak}"),
                'display_name' => $(php_sq "${PA_SAML_KEYCLOAK_DISPLAY_NAME:-Sign in with Keycloak (SAML)}"),
                'entity_id' => $(php_sq "${PA_SAML_KEYCLOAK_ENTITY_ID:-}"),
                'sso_url' => $(php_sq "${PA_SAML_KEYCLOAK_SSO_URL:-}"),
                'slo_url' => $(php_sq "${PA_SAML_KEYCLOAK_SLO_URL:-}"),
                'x509cert' => $(php_sq "${PA_SAML_KEYCLOAK_X509_CERT:-}"),
                'allow_idp_initiated' => $(to_php_bool "${PA_SAML_KEYCLOAK_ALLOW_IDP_INITIATED:-false}"),
                'user_mapping' => [
                    'username' => $(php_sq "${PA_SAML_KEYCLOAK_USERNAME_ATTR:-username}"),
                    'email' => $(php_sq "${PA_SAML_KEYCLOAK_EMAIL_ATTR:-email}"),
                    'first_name' => $(php_sq "${PA_SAML_KEYCLOAK_FIRST_NAME_ATTR:-given_name}"),
                    'last_name' => $(php_sq "${PA_SAML_KEYCLOAK_LAST_NAME_ATTR:-family_name}"),
                    'display_name' => $(php_sq "${PA_SAML_KEYCLOAK_DISPLAY_NAME_ATTR:-name}"),
                    'groups' => $(php_sq "${PA_SAML_KEYCLOAK_GROUPS_ATTR:-groups}"),
                ],
            ],
EOF
    fi

    # Add Generic SAML configuration if enabled
    if [ "${saml_generic_enabled}" = "true" ]; then
        cat >> "${CONFIG_FILE}" << EOF
            'generic' => [
                'enabled' => true,
                'name' => $(php_sq "${PA_SAML_GENERIC_NAME:-Generic SAML IdP}"),
                'display_name' => $(php_sq "${PA_SAML_GENERIC_DISPLAY_NAME:-Sign in with SAML}"),
                'entity_id' => $(php_sq "${PA_SAML_GENERIC_ENTITY_ID:-}"),
                'sso_url' => $(php_sq "${PA_SAML_GENERIC_SSO_URL:-}"),
                'slo_url' => $(php_sq "${PA_SAML_GENERIC_SLO_URL:-}"),
                'x509cert' => $(php_sq "${PA_SAML_GENERIC_X509_CERT:-}"),
                'allow_idp_initiated' => $(to_php_bool "${PA_SAML_GENERIC_ALLOW_IDP_INITIATED:-false}"),
                'user_mapping' => [
                    'username' => $(php_sq "${PA_SAML_GENERIC_USERNAME_ATTR:-uid}"),
                    'email' => $(php_sq "${PA_SAML_GENERIC_EMAIL_ATTR:-email}"),
                    'first_name' => $(php_sq "${PA_SAML_GENERIC_FIRST_NAME_ATTR:-firstName}"),
                    'last_name' => $(php_sq "${PA_SAML_GENERIC_LAST_NAME_ATTR:-lastName}"),
                    'display_name' => $(php_sq "${PA_SAML_GENERIC_DISPLAY_NAME_ATTR:-displayName}"),
                    'groups' => $(php_sq "${PA_SAML_GENERIC_GROUPS_ATTR:-groups}"),
                ],
            ],
EOF
    fi

    cat >> "${CONFIG_FILE}" << EOF
        ],
    ],
    'remote_user' => [
        'enabled' => ${remote_user_enabled},
        'server_variable' => $(php_sq "${PA_REMOTE_USER_SERVER_VARIABLE:-REMOTE_USER}"),
        'header' => $(php_sq "${PA_REMOTE_USER_HEADER:-}"),
        'trusted_proxies' => $(php_str_array "${PA_REMOTE_USER_TRUSTED_PROXIES:-}"),
        'strip_realm' => ${remote_user_strip_realm},
        'email_attribute' => $(php_sq "${PA_REMOTE_USER_EMAIL_ATTRIBUTE:-}"),
        'name_attribute' => $(php_sq "${PA_REMOTE_USER_NAME_ATTRIBUTE:-}"),
        'groups_attribute' => $(php_sq "${PA_REMOTE_USER_GROUPS_ATTRIBUTE:-}"),
        'groups_separator' => $(php_sq "${PA_REMOTE_USER_GROUPS_SEPARATOR:-,}"),
        'logout_url' => $(php_sq "${PA_REMOTE_USER_LOGOUT_URL:-}"),
        'hide_login_form' => ${remote_user_hide_login_form},
        'auto_provision' => ${remote_user_auto_provision},
        'allow_superuser_provisioning' => ${remote_user_allow_superuser_provisioning},
        'sync_user_info' => ${remote_user_sync_user_info},
        'default_permission_template' => $(php_sq "${PA_REMOTE_USER_DEFAULT_PERMISSION_TEMPLATE:-Guest}"),
        'permission_template_mapping' => ${remote_user_permission_template_mapping},
        'group_mapping' => ${remote_user_group_mapping},
    ],
    'modules' => [
        'csv_export' => [
            'enabled' => ${mod_csv_export_enabled},
        ],
        'zone_import_export' => [
            'enabled' => ${mod_zone_import_export_enabled},
            'auto_ttl_value' => $(php_num PA_MODULE_ZONE_IMPORT_EXPORT_AUTO_TTL "${PA_MODULE_ZONE_IMPORT_EXPORT_AUTO_TTL:-300}" 300),
            'max_file_size' => $(php_num PA_MODULE_ZONE_IMPORT_EXPORT_MAX_FILE_SIZE "${PA_MODULE_ZONE_IMPORT_EXPORT_MAX_FILE_SIZE:-1048576}" 1048576),
        ],
        'whois' => [
            'enabled' => ${mod_whois_enabled},
            'default_server' => $(php_sq "${PA_MODULE_WHOIS_DEFAULT_SERVER:-}"),
            'custom_servers' => ${whois_custom_servers},
            'socket_timeout' => $(php_num PA_MODULE_WHOIS_SOCKET_TIMEOUT "${PA_MODULE_WHOIS_SOCKET_TIMEOUT:-10}" 10),
            'restrict_to_admin' => ${mod_whois_restrict_to_admin},
        ],
        'rdap' => [
            'enabled' => ${mod_rdap_enabled},
            'default_server' => $(php_sq "${PA_MODULE_RDAP_DEFAULT_SERVER:-}"),
            'custom_servers' => ${rdap_custom_servers},
            'request_timeout' => $(php_num PA_MODULE_RDAP_REQUEST_TIMEOUT "${PA_MODULE_RDAP_REQUEST_TIMEOUT:-10}" 10),
            'restrict_to_admin' => ${mod_rdap_restrict_to_admin},
        ],
        'email_previews' => [
            'enabled' => ${mod_email_previews_enabled},
            'restrict_to_admin' => ${mod_email_previews_restrict_to_admin},
        ],
        'dns_wizards' => [
            'enabled' => ${mod_dns_wizards_enabled},
            'available_types' => ${dns_wizards_types},
        ],
    ],
];
EOF

    umask "${previous_umask}"

    chmod 640 "${CONFIG_FILE}" 2>/dev/null || log "WARNING: could not set mode 640 on ${CONFIG_FILE}"
    # Root hands the file to the PHP user; a non-root run already owns it
    if [ "$IS_ROOT" = true ]; then
        chown www-data:0 "${CONFIG_FILE}"
    fi

    log "Configuration file generated successfully"
}

# Print configuration summary (with redacted secrets)
print_config_summary() {
    log "=== Poweradmin Configuration Summary ==="
    log "Poweradmin Version: $(sed -n "s/.*const VERSION = '\([^']*\)'.*/\1/p" /app/lib/Version.php 2>/dev/null || true)"

    if [ -n "${PA_CONFIG_PATH}" ]; then
        log "Configuration: Custom configuration file at ${CONFIG_FILE}"
        log "Configuration details are managed by the custom config file."
    else
        log "Database Type: ${DB_TYPE}"
        if [ "${DB_TYPE}" != "sqlite" ]; then
            log "Database Host: ${DB_HOST:-}"
            log "Database Name: ${DB_NAME:-}"
            log "Database User: ${DB_USER:-}"
        else
            log "Database File: ${DB_FILE:-/db/pdns.db}"
            log "PowerDNS Schema Version: ${PDNS_VERSION:-49}"
        fi
        log "DNS NS1: ${DNS_NS1:-ns1.example.com}"
        log "DNS NS2: ${DNS_NS2:-ns2.example.com}"
        log "DNS Hostmaster: ${DNS_HOSTMASTER:-hostmaster.example.com}"
        log "App Title: ${PA_APP_TITLE:-Poweradmin}"
        log "Default Language: ${PA_DEFAULT_LANGUAGE:-en_EN}"
        log "Mail Enabled: ${PA_MAIL_ENABLED:-true}"
        log "API Enabled: ${PA_API_ENABLED:-false}"
        log "Web Interface Enabled: ${PA_WEB_ENABLED:-true}"
        log "DNS Backend: ${PA_DNS_BACKEND:-sql}"
        log "LDAP Enabled: ${PA_LDAP_ENABLED:-false}"
        log "Timezone: ${PA_TIMEZONE:-UTC}"
        log "Logging Type: ${PA_LOGGING_TYPE:-null}"
        log "Logging Level: ${PA_LOGGING_LEVEL:-info}"
        log "Database Logging: ${PA_LOGGING_DATABASE_ENABLED:-false}"
        log "Syslog Enabled: ${PA_LOGGING_SYSLOG_ENABLED:-false}"
        log "Account Lockout: ${PA_LOCKOUT_ENABLED:-false}"
        log "Password Reset: ${PA_PASSWORD_RESET_ENABLED:-false}"
        log "Username Recovery: ${PA_USERNAME_RECOVERY_ENABLED:-false}"
        log "Modules: csv_export=${PA_MODULE_CSV_EXPORT_ENABLED:-true}, zone_import_export=${PA_MODULE_ZONE_IMPORT_EXPORT_ENABLED:-false}, whois=${PA_MODULE_WHOIS_ENABLED:-false}, rdap=${PA_MODULE_RDAP_ENABLED:-false}, email_previews=${PA_MODULE_EMAIL_PREVIEWS_ENABLED:-false}, dns_wizards=${PA_MODULE_DNS_WIZARDS_ENABLED:-false}"
    fi

    log "Admin User Creation: $(to_php_bool "${PA_CREATE_ADMIN:-false}")"
    if [ "$(to_php_bool "${PA_CREATE_ADMIN:-false}")" = "true" ]; then
        log "Admin Username: ${PA_ADMIN_USERNAME:-admin}"
        log "Admin Email: ${PA_ADMIN_EMAIL:-admin@example.com}"
    fi
    log "======================================="

}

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

main() {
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
    [ -n "${MYSQL_DEFAULTS_FILE}" ] && rm -f "${MYSQL_DEFAULTS_FILE}"

    # Setup permissions and drop privileges (root only)
    if [ "$IS_ROOT" = true ]; then
        setup_permissions
        # Restore capability to bind privileged ports (stripped in Dockerfile for rootless support).
        # Only relevant when starting FrankenPHP server, not for maintenance/debug commands.
        if [ "$1" = "frankenphp" ]; then
            if ! setcap cap_net_bind_service=+ep /usr/local/bin/frankenphp 2>/dev/null; then
                if [ -n "${SERVER_PORT:-}" ] && [ "${SERVER_PORT}" -lt 1024 ] 2>/dev/null; then
                    log "ERROR: Cannot bind port ${SERVER_PORT} - setcap failed (read-only rootfs or CAP_SETFCAP dropped). Use SERVER_PORT=8080 or grant CAP_SETFCAP."
                    exit 1
                elif [ -z "${SERVER_PORT:-}" ]; then
                    export SERVER_PORT=8080
                    echo "${SERVER_PORT}" > /tmp/.server_port
                    log "WARNING: Could not restore port binding capability - falling back to port 8080"
                fi
            fi
        fi
        exec su-exec www-data "$@"
    else
        exec "$@"
    fi
}

# Run main function with all arguments
main "$@"
