#!/bin/bash
# Render interface settings as PHP on stdout using libvalues.sh.

########################
# Web interface and record editor preferences.
# Output: PHP array entries on stdout.
########################
render_interface_config() {
    cat <<EOF || return 1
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
        'web_enabled' => $(to_php_bool "${PA_WEB_ENABLED:-true}"),
        'frame_ancestors' => $(php_str_array "${PA_FRAME_ANCESTORS:-}"),
        'show_record_id' => $(to_php_bool "${PA_SHOW_RECORD_ID:-true}"),
        'show_add_record_form' => $(to_php_bool "${PA_SHOW_ADD_RECORD_FORM:-false}"),
        'show_record_edit_button' => $(to_php_bool "${PA_SHOW_RECORD_EDIT_BUTTON:-false}"),
        'show_record_delete_button' => $(to_php_bool "${PA_SHOW_RECORD_DELETE_BUTTON:-false}"),
        'position_record_form_top' => $(to_php_bool "${PA_POSITION_RECORD_FORM_TOP:-true}"),
        'position_save_button_top' => $(to_php_bool "${PA_POSITION_SAVE_BUTTON_TOP:-false}"),
        'show_zone_comments' => $(to_php_bool "${PA_SHOW_ZONE_COMMENTS:-true}"),
        'show_record_comments' => $(to_php_bool "${PA_SHOW_RECORD_COMMENTS:-false}"),
        'show_zone_limit_column' => $(to_php_bool "${PA_SHOW_ZONE_LIMIT_COLUMN:-false}"),
        'display_serial_in_zone_list' => $(to_php_bool "${PA_DISPLAY_SERIAL_IN_ZONE_LIST:-false}"),
        'display_signed_serial_in_zone_list' => $(to_php_bool "${PA_DISPLAY_SIGNED_SERIAL_IN_ZONE_LIST:-false}"),
        'display_template_in_zone_list' => $(to_php_bool "${PA_DISPLAY_TEMPLATE_IN_ZONE_LIST:-false}"),
        'display_owner_in_zone_list' => $(to_php_bool "${PA_DISPLAY_OWNER_IN_ZONE_LIST:-true}"),
        'display_group_in_zone_list' => $(to_php_bool "${PA_DISPLAY_GROUP_IN_ZONE_LIST:-true}"),
        'display_fullname_in_zone_list' => $(to_php_bool "${PA_DISPLAY_FULLNAME_IN_ZONE_LIST:-false}"),
        'search_group_records' => $(to_php_bool "${PA_SEARCH_GROUP_RECORDS:-false}"),
        'reverse_zone_sort' => $(php_sq "${PA_REVERSE_ZONE_SORT:-natural}"),
        'show_pdns_status' => $(to_php_bool "${PA_SHOW_PDNS_STATUS:-false}"),
        'add_reverse_record' => $(to_php_bool "${PA_ADD_REVERSE_RECORD:-true}"),
        'add_domain_record' => $(to_php_bool "${PA_ADD_DOMAIN_RECORD:-true}"),
        'display_hostname_only' => $(to_php_bool "${PA_DISPLAY_HOSTNAME_ONLY:-false}"),
        'enable_consistency_checks' => $(to_php_bool "${PA_ENABLE_CONSISTENCY_CHECKS:-false}"),
        'show_dashboard_stats' => $(to_php_bool "${PA_SHOW_DASHBOARD_STATS:-true}"),
        'avatar_oauth_enabled' => $(to_php_bool "${PA_AVATAR_OAUTH_ENABLED:-false}"),
        'avatar_gravatar_enabled' => $(to_php_bool "${PA_AVATAR_GRAVATAR_ENABLED:-false}"),
        'avatar_priority' => $(php_sq "${PA_AVATAR_PRIORITY:-oauth}"),
        'avatar_size' => $(php_num PA_AVATAR_SIZE "${PA_AVATAR_SIZE:-40}" 40),
        'show_forward_zone_associations' => $(to_php_bool "${PA_SHOW_FORWARD_ZONE_ASSOCIATIONS:-true}"),
        'show_zone_record_count' => $(to_php_bool "${PA_SHOW_ZONE_RECORD_COUNT:-true}"),
        'wide_layout' => $(to_php_bool "${PA_WIDE_LAYOUT:-false}"),
    ],
EOF
}
