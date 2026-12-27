#!/bin/bash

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
