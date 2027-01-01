#!/bin/bash
# Render security settings as PHP on stdout using libvalues.sh.

########################
# Session, authentication and proxy settings.
# Output: PHP array entries on stdout.
########################
render_security_config() {
    local session_key
    session_key="${PA_SESSION_KEY:-$(openssl rand -hex 32)}" || return 1

    # The default contains } so it cannot sit inside a ${VAR:-default} expansion
    local password_special_characters='!@#$%^&*()+-=[]{}|;:,.<>?'
    if [ -n "${PA_PASSWORD_SPECIAL_CHARACTERS:-}" ]; then
        password_special_characters="${PA_PASSWORD_SPECIAL_CHARACTERS}"
    fi

    # An explicit empty PA_TRUSTED_PROXIES clears the allowlist. Only Caddy
    # understands private_ranges, which PHP already trusts by default.
    local trusted_proxies_src="${PA_TRUSTED_PROXIES-${TRUSTED_PROXIES:-}}"
    local trusted_proxies_php
    # Commas or whitespace separate entries, the same as on the Caddy side
    trusted_proxies_php=$(php_str_array "$(printf '%s' "${trusted_proxies_src}" | tr ', ' '\n' | grep -v '^$' | grep -vx 'private_ranges' | paste -sd, -)")

    cat <<EOF || return 1
    'security' => [
        'session_key' => $(php_sq "${session_key}"),
        'password_encryption' => $(php_sq "${PA_PASSWORD_ENCRYPTION:-bcrypt}"),
        'password_cost' => $(php_num PA_PASSWORD_COST "${PA_PASSWORD_COST:-12}" 12),
        'login_token_validation' => $(to_php_bool "${PA_LOGIN_TOKEN_VALIDATION:-true}"),
        'global_token_validation' => $(to_php_bool "${PA_GLOBAL_TOKEN_VALIDATION:-true}"),
        'trusted_proxies' => ${trusted_proxies_php},
        'client_ip_header' => $(php_sq "$(client_ip_header)"),
        'password_policy' => [
            'enable_password_rules' => $(to_php_bool "${PA_PASSWORD_RULES_ENABLED:-true}"),
            'min_length' => $(php_num PA_PASSWORD_MIN_LENGTH "${PA_PASSWORD_MIN_LENGTH:-6}" 6),
            'require_uppercase' => $(to_php_bool "${PA_PASSWORD_REQUIRE_UPPERCASE:-true}"),
            'require_lowercase' => $(to_php_bool "${PA_PASSWORD_REQUIRE_LOWERCASE:-true}"),
            'require_numbers' => $(to_php_bool "${PA_PASSWORD_REQUIRE_NUMBERS:-true}"),
            'require_special' => $(to_php_bool "${PA_PASSWORD_REQUIRE_SPECIAL:-false}"),
            'special_characters' => $(php_sq "${password_special_characters}"),
        ],
        'account_lockout' => [
            'enable_lockout' => $(to_php_bool "${PA_LOCKOUT_ENABLED:-false}"),
            'lockout_attempts' => $(php_num PA_LOCKOUT_ATTEMPTS "${PA_LOCKOUT_ATTEMPTS:-5}" 5),
            'lockout_duration' => $(php_num PA_LOCKOUT_DURATION "${PA_LOCKOUT_DURATION:-15}" 15),
            'track_ip_address' => $(to_php_bool "${PA_LOCKOUT_TRACK_IP:-true}"),
            'username_attempts' => $(php_num PA_LOCKOUT_USERNAME_ATTEMPTS "${PA_LOCKOUT_USERNAME_ATTEMPTS:-0}" 0),
            'clear_attempts_on_success' => $(to_php_bool "${PA_LOCKOUT_CLEAR_ON_SUCCESS:-true}"),
            'whitelist_ip_addresses' => $(php_str_array "${PA_LOCKOUT_WHITELIST_IPS:-}"),
            'blacklist_ip_addresses' => $(php_str_array "${PA_LOCKOUT_BLACKLIST_IPS:-}"),
        ],
        'mfa' => [
            'enabled' => $(to_php_bool "${PA_MFA_ENABLED:-false}"),
            'enforced' => $(to_php_bool "${PA_MFA_ENFORCED:-false}"),
            'app_enabled' => $(to_php_bool "${PA_MFA_APP_ENABLED:-true}"),
            'email_enabled' => $(to_php_bool "${PA_MFA_EMAIL_ENABLED:-true}"),
            'skip_for_external_auth' => $(to_php_bool "${PA_MFA_SKIP_FOR_EXTERNAL_AUTH:-false}"),
            'recovery_codes' => $(php_num PA_MFA_RECOVERY_CODES "${PA_MFA_RECOVERY_CODES:-8}" 8),
            'recovery_code_length' => $(php_num PA_MFA_RECOVERY_CODE_LENGTH "${PA_MFA_RECOVERY_CODE_LENGTH:-10}" 10),
            'max_verify_attempts' => $(php_num PA_MFA_MAX_VERIFY_ATTEMPTS "${PA_MFA_MAX_VERIFY_ATTEMPTS:-5}" 5),
            'verify_lockout_duration' => $(php_num PA_MFA_VERIFY_LOCKOUT_DURATION "${PA_MFA_VERIFY_LOCKOUT_DURATION:-15}" 15),
        ],
        'password_reset' => [
            'enabled' => $(to_php_bool "${PA_PASSWORD_RESET_ENABLED:-false}"),
            'token_lifetime' => $(php_num PA_PASSWORD_RESET_TOKEN_LIFETIME "${PA_PASSWORD_RESET_TOKEN_LIFETIME:-3600}" 3600),
            'rate_limit_attempts' => $(php_num PA_PASSWORD_RESET_RATE_LIMIT_ATTEMPTS "${PA_PASSWORD_RESET_RATE_LIMIT_ATTEMPTS:-5}" 5),
            'rate_limit_window' => $(php_num PA_PASSWORD_RESET_RATE_LIMIT_WINDOW "${PA_PASSWORD_RESET_RATE_LIMIT_WINDOW:-3600}" 3600),
            'min_time_between_requests' => $(php_num PA_PASSWORD_RESET_MIN_TIME_BETWEEN "${PA_PASSWORD_RESET_MIN_TIME_BETWEEN:-60}" 60),
        ],
        'username_recovery' => [
            'enabled' => $(to_php_bool "${PA_USERNAME_RECOVERY_ENABLED:-false}"),
            'rate_limit_attempts' => $(php_num PA_USERNAME_RECOVERY_RATE_LIMIT_ATTEMPTS "${PA_USERNAME_RECOVERY_RATE_LIMIT_ATTEMPTS:-5}" 5),
            'rate_limit_window' => $(php_num PA_USERNAME_RECOVERY_RATE_LIMIT_WINDOW "${PA_USERNAME_RECOVERY_RATE_LIMIT_WINDOW:-3600}" 3600),
            'min_time_between_requests' => $(php_num PA_USERNAME_RECOVERY_MIN_TIME_BETWEEN "${PA_USERNAME_RECOVERY_MIN_TIME_BETWEEN:-60}" 60),
        ],
        'recaptcha' => [
            'enabled' => $(to_php_bool "${PA_RECAPTCHA_ENABLED:-false}"),
            'site_key' => $(php_sq "${PA_RECAPTCHA_SITE_KEY:-}"),
            'secret_key' => $(php_sq "${PA_RECAPTCHA_SECRET_KEY:-}"),
            'version' => $(php_sq "${PA_RECAPTCHA_VERSION:-v3}"),
            'v3_threshold' => $(php_num PA_RECAPTCHA_V3_THRESHOLD "${PA_RECAPTCHA_V3_THRESHOLD:-0.5}" 0.5),
        ],
    ],
EOF
}
