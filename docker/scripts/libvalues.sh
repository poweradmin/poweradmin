#!/bin/bash
# Print PHP literals on stdout. Send diagnostics to stderr to keep settings.php valid.
# Requires: liblog.sh.

########################
# Normalize $1 to a PHP boolean. Unknown values fall back to false.
########################
to_php_bool() {
    case "${1,,}" in
        true | 1 | yes | on) echo "true" ;;
        false | 0 | no | off | "") echo "false" ;;
        *)
            warn "'${1}' is not a boolean (true/false, 1/0, yes/no, on/off), treating it as false"
            echo "false"
            ;;
    esac
}

########################
# Escape backslashes before quotes to preserve literal PHP strings.
########################
php_sq_escape() {
    local value="$1"
    value="${value//\\/\\\\}"
    printf '%s' "${value//\'/\\\'}"
}

########################
# Print $1 as a single-quoted PHP string literal
########################
php_sq() {
    printf "'%s'" "$(php_sq_escape "$1")"
}

########################
# Arguments: setting name, value and numeric or nullable fallback.
########################
php_num() {
    local name="$1" value="$2" default="$3"
    if [[ "${value}" =~ ^-?(0|[1-9][0-9]*)(\.[0-9]+)?$ ]] || { [ "${default}" = "null" ] && [ "${value}" = "null" ]; }; then
        printf '%s' "${value}"
    else
        warn "${name}='${value}' is not a number, using default ${default}"
        printf '%s' "${default}"
    fi
}

########################
# Like php_num, but whole non-negative integers only (no sign, fraction or leading zero,
# which PHP would read as octal); anything else warns and falls back to the default
########################
php_uint() {
    local name="$1" value="$2" default="$3"
    if [[ "${value}" =~ ^(0|[1-9][0-9]{0,8})$ ]] || { [ "${default}" = "null" ] && [ "${value}" = "null" ]; }; then
        printf '%s' "${value}"
    else
        warn "${name}='${value}' is not a whole non-negative number, using default ${default}"
        printf '%s' "${default}"
    fi
}

########################
# Print PA_CLIENT_IP_HEADER as one of the values Poweradmin accepts; warn on stderr and print
# auto for anything else, so a typo does not pass unnoticed
########################
client_ip_header() {
    local value
    value=$(printf '%s' "${PA_CLIENT_IP_HEADER:-auto}" | tr '[:upper:]' '[:lower:]' | tr -d '[:space:]')
    case "${value}" in
        auto|x-forwarded-for|x-real-ip|none) printf '%s' "${value}" ;;
        *)
            warn "PA_CLIENT_IP_HEADER='${PA_CLIENT_IP_HEADER}' is not one of auto, x-forwarded-for, x-real-ip, none; using auto"
            printf 'auto'
            ;;
    esac
}

########################
# Print $2 when it names a syslog facility constant PHP defines; otherwise warn on stderr
# and print $3. Any other LOG_* name is an undefined constant when settings.php loads.
########################
php_log_facility() {
    local name="$1" value="$2" default="$3"
    case "${value}" in
        LOG_AUTH|LOG_AUTHPRIV|LOG_CRON|LOG_DAEMON|LOG_KERN|LOG_LPR|LOG_MAIL|LOG_NEWS|LOG_SYSLOG|LOG_USER|LOG_UUCP|LOG_LOCAL[0-7])
            printf '%s' "${value}"
            ;;
        *)
            warn "${name}='${value}' is not a PHP syslog facility constant, using default ${default}"
            printf '%s' "${default}"
            ;;
    esac
}

########################
# Print a comma-separated list as a PHP array of quoted strings ([] when empty)
########################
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

########################
# Print mapping entries without the surrounding PHP array brackets.
# Arguments: comma-separated key=value pairs and an optional "dn" mode.
# LDAP DNs use semicolons between entries. A pipe separates multiple groups.
########################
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
