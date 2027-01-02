#!/bin/bash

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
    'otel' => [
        'enabled' => $(to_php_bool "${PA_OTEL_ENABLED:-false}"),
        'endpoint' => $(php_sq "${PA_OTEL_ENDPOINT:-http://localhost:4318}"),
        'service_name' => $(php_sq "${PA_OTEL_SERVICE_NAME:-poweradmin}"),
        'sample_rate' => $(php_sq "${PA_OTEL_SAMPLE_RATE:-1.0}"),
        'trust_incoming_context' => $(to_php_bool "${PA_OTEL_TRUST_INCOMING_CONTEXT:-false}"),
        'audit_logs' => $(to_php_bool "${PA_OTEL_AUDIT_LOGS:-true}"),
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
