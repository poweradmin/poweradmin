#!/bin/bash
# Render DNS settings as PHP on stdout using libvalues.sh.

########################
# DNS defaults and record type lists. Null preserves application defaults.
# Output: PHP array entries on stdout.
########################
render_dns_config() {
    # An empty template name is a real value. Leave it null when unset.
    local dns_default_zone_template="null"
    if [ -n "${PA_DNS_DEFAULT_ZONE_TEMPLATE:-}" ]; then
        dns_default_zone_template=$(php_sq "${PA_DNS_DEFAULT_ZONE_TEMPLATE}")
    fi

    local domain_record_types="null"
    if [ -n "${PA_DNS_DOMAIN_RECORD_TYPES:-}" ]; then
        domain_record_types=$(php_str_array "${PA_DNS_DOMAIN_RECORD_TYPES}")
    fi

    local reverse_record_types="null"
    if [ -n "${PA_DNS_REVERSE_RECORD_TYPES:-}" ]; then
        reverse_record_types=$(php_str_array "${PA_DNS_REVERSE_RECORD_TYPES}")
    fi

    local top_record_types="null"
    if [ -n "${PA_DNS_TOP_RECORD_TYPES:-}" ]; then
        top_record_types=$(php_str_array "${PA_DNS_TOP_RECORD_TYPES}")
    fi

    cat <<EOF || return 1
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
        'sync_zone_owner_to_account' => $(to_php_bool "${PA_DNS_SYNC_ZONE_OWNER_TO_ACCOUNT:-false}"),
        'adopt_zone_owner_from_account' => $(to_php_bool "${PA_DNS_ADOPT_ZONE_OWNER_FROM_ACCOUNT:-false}"),
        'parent_zone_ownership_check' => $(to_php_bool "${PA_DNS_PARENT_ZONE_OWNERSHIP_CHECK:-true}"),
        'default_max_zones_per_user' => $(php_uint PA_DNS_DEFAULT_MAX_ZONES_PER_USER "${PA_DNS_DEFAULT_MAX_ZONES_PER_USER:-null}" null),
        'default_max_zones_per_group' => $(php_uint PA_DNS_DEFAULT_MAX_ZONES_PER_GROUP "${PA_DNS_DEFAULT_MAX_ZONES_PER_GROUP:-null}" null),
        'strict_tld_check' => $(to_php_bool "${PA_DNS_STRICT_TLD_CHECK:-false}"),
        'top_level_tld_check' => $(to_php_bool "${PA_DNS_TOP_LEVEL_TLD_CHECK:-false}"),
        'third_level_check' => $(to_php_bool "${PA_DNS_THIRD_LEVEL_CHECK:-false}"),
        'txt_auto_quote' => $(to_php_bool "${PA_DNS_TXT_AUTO_QUOTE:-false}"),
        'prevent_duplicate_ptr' => $(to_php_bool "${PA_DNS_PREVENT_DUPLICATE_PTR:-true}"),
        'bump_serial_on_unchanged_save' => $(to_php_bool "${PA_DNS_BUMP_SERIAL_ON_UNCHANGED_SAVE:-true}"),
        'custom_tlds' => $(php_str_array "${PA_DNS_CUSTOM_TLDS:-}"),
        'domain_record_types' => ${domain_record_types},
        'reverse_record_types' => ${reverse_record_types},
        'top_record_types' => ${top_record_types},
    ],
    'dnssec' => [
        'enabled' => $(to_php_bool "${PA_DNSSEC_ENABLED:-false}"),
    ],
EOF
}
