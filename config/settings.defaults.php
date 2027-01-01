<?php

/**
 * Poweradmin Settings Configuration File
 *
 * Copy this file to settings.php and modify to customize your installation.
 * This file contains all configuration settings that override defaults.
 */

return [
    /**
     * Database Settings
     *
     * WARNING: Passwords containing single quotes ('), double quotes ("), backslashes (\),
     * or line breaks will cause configuration file generation to fail during installation.
     * Use only alphanumeric characters and basic symbols in passwords.
     */
    'database' => [
        'host' => 'localhost',
        'port' => '',
        'user' => 'poweradmin',
        'password' => 'your_password',  // AVOID: quotes, backslashes, line breaks
        'name' => 'powerdns',
        'type' => 'mysql',     // Options: 'mysql', 'pgsql', 'sqlite' (mysqli added in 2.1.5, sqlite in 2.1.6)
        'charset' => 'latin1', // or 'utf8' (added in 2.1.8)
        'file' => '',          // Only used for SQLite, provide full path to database file (added in 2.1.6)
        'debug' => false,      // Show all SQL queries (added in 2.1.6)
        'pdns_db_name' => '',  // Separate database for PowerDNS, MySQL/MariaDB only (added in 3.8.0)
        'sqlite_wal' => true,  // SQLite only: WAL journal mode on connect; set false on NFS (added in 4.6.0)
                               // false does not convert a file already in WAL: run PRAGMA journal_mode = DELETE once

        /**
         * SSL/TLS Settings for database connections (added in 4.1.0)
         *
         * These settings control SSL/TLS encryption for MySQL/MariaDB and PostgreSQL connections.
         * SQLite does not use SSL (file-based database).
         *
         * Note: SSL certificate verification is disabled by default for backwards
         * compatibility with servers that don't use SSL or use self-signed certificates.
         *
         * MySQL/MariaDB: Uses PDO driver attributes for SSL configuration.
         * PostgreSQL: Uses sslmode DSN parameter (disable, allow, prefer, require, verify-ca, verify-full).
         */
        'ssl' => false,              // Enable SSL/TLS connection
        'ssl_verify' => false,       // Verify server SSL certificate (requires ssl=true)
        'ssl_ca' => '',              // Path to CA certificate file for server verification
        'ssl_key' => '',             // Path to client private key file (for client certificate auth)
        'ssl_cert' => '',            // Path to client certificate file (for client certificate auth)
    ],

    /**
     * Security Settings
     */
    'security' => [
        'session_key' => 'change_this_key',      // IMPORTANT: Change this to a unique random string (default was p0w3r4dm1n, added in 2.1.6)
        'password_encryption' => 'bcrypt',       // Options: 'bcrypt', 'argon2i', 'argon2id' (md5 and md5salt removed in 4.3.0)
        'password_cost' => 12,                   // Cost factor for bcrypt (added in 2.1.8)
        'login_token_validation' => true,        // Enable token validation for login form (added in 3.9.0)
        'global_token_validation' => true,       // Enable token validation for all forms (added in 3.9.0)
        'trusted_proxies' => [],                 // Reverse proxy IPs/CIDRs/wildcards allowed to set X-Forwarded-For/X-Real-IP; private/loopback peers are always trusted (added in 4.5.0)
        'client_ip_header' => 'auto',            // Forwarded header that holds the client address: 'x-forwarded-for', 'x-real-ip', 'none' (peer address; only with no proxy in front) or 'auto' (X-Forwarded-For, then X-Real-IP) (added in 4.6.0)
        'protect_last_admin_on_edit' => false,   // Refuse a user edit that moves the last super admin to a template without super admin; delete, disable and API PATCH always refuse (added in 4.5.0)
        'strict_session_gates' => false,         // Hold internal API calls with a 403, and match API paths by segment, while required MFA setup or a user agreement is pending (added in 4.5.0)
        /**
         * Password Policy Settings
         */
        'password_policy' => [
            // Basic password rules
            'enable_password_rules' => true,    // Enable password policy enforcement
            'min_length' => 6,                   // Minimum password length
            'require_uppercase' => true,         // Require at least one uppercase letter
            'require_lowercase' => true,         // Require at least one lowercase letter
            'require_numbers' => true,           // Require at least one number
            'require_special' => false,          // Require at least one special character
            'special_characters' => '!@#$%^&*()+-=[]{}|;:,.<>?',  // Allowed special characters
        ],
        /**
         * Account Lockout Settings
         */
        'account_lockout' => [
            'enable_lockout' => false,           // Enable account lockout after failed login attempts
            'lockout_attempts' => 5,             // Number of attempts before lockout
            'lockout_duration' => 15,            // Duration in minutes
            'track_ip_address' => true,          // Lock accounts based on IP address (IPv6 counted per /64)
            'username_attempts' => 0,            // With track_ip_address: failures per account across all addresses before lockout, API and DynDNS included; 0 = off (added in 4.6.0)
            'clear_attempts_on_success' => true, // Clear failed attempts after successful login
            'whitelist_ip_addresses' => [],      // IP addresses to never lock out (supports IPs, CIDRs, wildcards) - takes priority over blacklist
            'blacklist_ip_addresses' => [],      // IP addresses to always block (supports IPs, CIDRs, wildcards)
        ],
        /**
         * Multi-Factor Authentication Settings
         */
        'mfa' => [
            'enabled' => false,                  // Enable MFA functionality
            'enforced' => false,                 // Enable MFA enforcement (requires user_enforce_mfa permission)
            'skip_for_external_auth' => false,   // Skip MFA enforcement for LDAP/OIDC/SAML logins - the IdP is trusted to enforce MFA (added in 4.5.0)
            'app_enabled' => true,               // Enable authenticator app option
            'email_enabled' => true,             // Enable email verification codes; NIST SP 800-63B does not accept email as a second factor
            'recovery_codes' => 8,               // Number of recovery codes to generate
            'recovery_code_length' => 10,        // Length of recovery codes in characters; shorter values are raised to 10
            'max_verify_attempts' => 5,          // Failed second-factor guesses before the code is refused (added in 4.5.0)
            'verify_lockout_duration' => 15,     // Minutes to refuse further attempts once the limit is hit (added in 4.5.0)
        ],
        /**
         * Password Reset Settings
         */
        'password_reset' => [
            'enabled' => false,                         // Enable/disable password reset functionality
            'token_lifetime' => 3600,                   // Token validity in seconds (1 hour default)
            'rate_limit_attempts' => 5,                 // Max reset attempts per time window
            'rate_limit_window' => 3600,                // Rate limit window in seconds (1 hour)
            'min_time_between_requests' => 60,          // Minimum seconds between requests (1 minute)
            'single_use_claim' => false,                // Claim the link before the password changes, so one link sets one password even under parallel requests (added in 4.5.0)
        ],
        /**
         * Username Recovery Settings
         */
        'username_recovery' => [
            'enabled' => false,                         // Enable/disable username recovery functionality
            'rate_limit_attempts' => 5,                 // Max recovery attempts per time window
            'rate_limit_window' => 3600,                // Rate limit window in seconds (1 hour)
            'min_time_between_requests' => 60,         // Minimum seconds between requests (1 minute)
        ],
        /**
         * Google reCAPTCHA Settings
         */
        'recaptcha' => [
            'enabled' => false,                  // Enable reCAPTCHA on login form
            'site_key' => '',                    // Your reCAPTCHA site key (public key)
            'secret_key' => '',                  // Your reCAPTCHA secret key (private key)
            'version' => 'v3',                   // reCAPTCHA version: 'v2' or 'v3'
            'v3_threshold' => 0.5,               // Score threshold for v3 (0.0 - 1.0)
        ],
    ],

    /**
     * Permissions Settings
     */
    // UI visibility only - backend always evaluates both; clean up existing assignments before disabling
    'permissions' => [
        'show_user_access_templates' => true,  // Show per-user permission template assignment (added in 4.3.0)
        'show_group_access_templates' => true,  // Show group-based permission template management (added in 4.3.0)
    ],

    /**
     * Interface Settings
     */
    'interface' => [
        'language' => 'en_EN',                // Default language for the interface
        'enabled_languages' => 'ar_SA,bg_BG,bs_BA,cs_CZ,da_DK,de_DE,el_GR,en_EN,es_ES,et_EE,fa_IR,fi_FI,fr_FR,ga_IE,he_IL,hi_IN,hr_HR,hu_HU,id_ID,it_IT,ja_JP,ko_KR,lt_LT,lv_LV,ms_MY,nb_NO,nl_NL,pl_PL,pt_BR,pt_PT,ro_RO,ru_RU,sk_SK,sl_SI,sq_AL,sr_RS,sv_SE,th_TH,tr_TR,uk_UA,vi_VN,zh_CN,zh_TW', // Added in 3.8.0
        'title' => 'Poweradmin',              // Application title (browser tab and header logo). Useful for distinguishing multiple server instances. (added in 2.1.5)
        'session_timeout' => 1800,            // Session timeout in seconds (30 minutes); must be above 0, the timeout cannot be disabled
        'session_max_lifetime' => 0,          // End a session this many seconds after sign-in, however active; 0 = off (added in 4.6.0)
        'rows_per_page' => 10,
        'theme' => 'default',                 // Theme name to use (default, custom, etc.) (added in 4.0.0)
        'style' => 'light',                   // UI Style options: 'light', 'dark' (added in 4.0.0)
        'theme_base_path' => 'templates',     // Base path for theme templates (added in 4.0.0)
        'favicon_path' => '',                 // Custom favicon path or URL; empty uses the bundled favicon.ico (added in 4.4.0)
        'logo_path' => '',                    // Custom header logo path or URL; empty uses the bundled assets/logo.png (added in 4.4.0)
        'base_url_prefix' => '',              // Base URL prefix for deployments (default: '', subdirectory example: '/poweradmin') (added in 4.1.0)
        'application_url' => '',              // Full application URL for emails and absolute links - required for password reset, OIDC and SAML (example: 'https://dns.example.com/poweradmin') (added in 4.1.0)
        'web_enabled' => true,                // Serve the web interface; false runs API-only (headless) (added in 4.5.0)
        'frame_ancestors' => [],              // Origins allowed to embed Poweradmin in a frame, e.g. ['https://portal.example.com']; empty denies all framing (added in 4.6.0)

        // UI Element Settings
        'show_record_id' => false,             // Show record ID column in edit mode (added in 3.9.0)
        'show_add_record_form' => false,      // Show or hide add record form (added in 4.1.0)
        'show_record_edit_button' => false,   // Show individual edit button per record (added in 4.1.0)
        'show_record_delete_button' => false, // Show individual delete button per record (added in 4.1.0)
        'position_record_form_top' => true,   // Position the "Add record" form at the top of the page (added in 3.9.0)
        'position_save_button_top' => false,  // Position the "Save changes" button at the top of the page (added in 3.9.0)
        'show_zone_comments' => true,         // Show or hide zone comments (added in 2.2.3)
        'show_record_comments' => false,      // Show or hide record comments (added in 3.9.0)
        'display_serial_in_zone_list' => false,
        'display_signed_serial_in_zone_list' => false, // Show serial served by PowerDNS (SOA-EDIT applied); requires API backend (added in 4.5.0)
        'display_template_in_zone_list' => false,
        'display_owner_in_zone_list' => true,      // Show owner column in zone lists (added in 4.5.0)
        'display_group_in_zone_list' => true,      // Show group column in zone lists (added in 4.5.0)
        'show_zone_record_count' => true,     // Show record count column in zone lists (added in 4.5.0)
        'show_zone_limit_column' => false,    // Show owned zones and zone limit in the users and groups lists (added in 4.6.0)
        'display_fullname_in_zone_list' => false,  // Show user's full name instead of username in zone lists (added in 4.0.0)
        'search_group_records' => false,      // Group records by name and content in search results (added in 3.8.0)
        'reverse_zone_sort' => 'natural',     // Reverse zone sorting algorithm: 'natural' (default) or 'hierarchical' (experimental) (added in 4.0.0)
        'show_pdns_status' => false,          // Show PowerDNS server status page and dashboard card (added in 4.0.0)
        'show_dashboard_stats' => true,      // Show zone, record, user, and group counts on dashboard (added in 4.3.0)
        'show_forward_zone_associations' => true, // Show associated forward zones in reverse zone list (added in 4.0.5)
        'wide_layout' => false,               // Use full browser width instead of a fixed-width page (added in 4.5.0)

        // Zone Editing Features
        'add_reverse_record' => true,         // Enable checkbox to add PTR record from regular zone view (added in 2.1.7)
        'add_domain_record' => true,          // Enable checkbox to add A/AAAA record from reverse zone view
        'display_hostname_only' => false,     // Display only hostname part in zone edit form (strips zone suffix) (added in 4.0.0)
        'enable_consistency_checks' => false, // Enable database consistency checks page (added in 4.0.0)

        // Avatar Settings
        'avatar_oauth_enabled' => false,      // Enable OAuth provider avatar images (default: false)
        'avatar_gravatar_enabled' => false,   // Enable Gravatar integration (default: false)
        'avatar_priority' => 'oauth',         // Avatar priority when both enabled: 'oauth' or 'gravatar'
        'avatar_size' => 40,                  // Default avatar size in pixels
    ],

    /**
     * DNS Settings
     */
    'dns' => [
        'backend' => 'sql',                        // DNS data backend: 'sql' (default, direct database) or 'api' (PowerDNS REST API) (added in 4.3.0)
        'hostmaster' => 'hostmaster.example.com',  // Default hostmaster email address
        'ns1' => 'ns1.example.com',
        'ns2' => 'ns2.example.com',
        'ns3' => '',
        'ns4' => '',
        'ttl' => 86400,                            // Default TTL for new records (86400 = 24 hours)
        'ttl_reverse' => null,                     // Default TTL for PTR records in reverse zones; null falls back to dns.ttl (added in 4.4.0)

        // SOA Record Settings
        'soa_refresh' => 28800,                    // 8 hours
        'soa_retry' => 7200,                       // 2 hours
        'soa_expire' => 604800,                    // 1 week
        'soa_minimum' => 86400,                    // 24 hours (SOA settings added in 2.2.3)
        'soa_edit' => '',                          // SOA-EDIT metadata for new zones, e.g. 'INCEPTION-INCREMENT'; empty = not set (added in 4.5.0)
        'soa_edit_api' => '',                      // SOA-EDIT-API metadata for new zones, e.g. 'EPOCH'; 'OFF' disables, empty = server default (added in 4.5.0)
        'soa_edit_api_options' => null,            // SOA-EDIT-API values offered in the add-zone selector and metadata editor; null = all, [] hides them (added in 4.5.0)
        'soa_edit_options' => null,                // SOA-EDIT values offered in the metadata editor; null = all, [] hides the kind (added in 4.5.0)

        'zone_type_default' => 'MASTER',           // Options: 'MASTER', 'NATIVE' (added in 2.1.9)
        'default_zone_template' => null,           // Pre-selected template on the add-zone form. Template id (int) or name (string); null for "none" (added in 4.4.0)
        'zone_ownership_mode' => 'both',           // Options: 'both', 'users_only', 'groups_only' (added in 4.4.0)
        'default_max_zones_per_user' => null,      // How many zones a user may own directly when the user has no own limit; null = unlimited, 0 = none. Superusers are never limited (added in 4.6.0)
        'default_max_zones_per_group' => null,     // How many zones a group may own when the group has no own limit; null = unlimited, 0 = none (added in 4.6.0)
        'sync_zone_owner_to_account' => false,     // Mirror the oldest zone owner's username into the PowerDNS account field on ownership changes (added in 4.4.0)
        'adopt_zone_owner_from_account' => false,  // Ownerless zones (e.g. from an autoprimary) go to the user their PowerDNS account names: API-mode zone sync, or the consistency repair (added in 4.6.0)

        // Validation Settings
        'strict_tld_check' => false,               // Strict validation of TLDs
        'top_level_tld_check' => false,            // Prevent creation of top-level domains (added in 2.1.7)
        'third_level_check' => false,              // Prevent creation of third-level domains (added in 2.1.7)
        'parent_zone_ownership_check' => true,     // Block creating a zone that overlaps an existing zone (forward or reverse) owned by another user (added in 4.5.0)
        'txt_auto_quote' => false,                 // Automatically quote TXT records (added in 3.9.2)
        'prevent_duplicate_ptr' => true,           // Prevent creation of multiple PTR records for same IP in batch operations (added in 4.0.0)
        'bump_serial_on_unchanged_save' => true,   // false = leave the SOA serial alone when a save changes no record; true keeps save-to-NOTIFY (added in 4.6.0)
        'custom_tlds' => [],                       // Whitelist of non-IANA TLDs allowed in hostnames and CNAME targets when strict_tld_check is on (e.g., ['lan', 'corp', 'dn42'])

        // Record Type Settings (added in 4.0.0)
        // Set to null to use all default types, or provide an array of the only types to show and accept on save
        // When editing zone templates, the system will automatically show the combined list
        // of both domain_record_types and reverse_record_types

        // Common record types for domain zones (forward zones)
        'domain_record_types' => null,              // Uses default domain zone record types

        // Example to restrict domain types: uncomment and adjust as needed
        //'domain_record_types' => ['A', 'AAAA', 'CNAME', 'MX', 'NS', 'SOA', 'TXT', 'SRV', 'CAA'],

        // Common record types for reverse zones
        'reverse_record_types' => null,             // Uses default reverse zone record types

        // Example to restrict reverse types: uncomment and adjust as needed
        //'reverse_record_types' => ['PTR', 'NS', 'SOA', 'TXT', 'CNAME'],

        // Pin selected types to the top of record type selectors (added in 4.4.0)
        // Listed types appear first in the given order; the rest stays alphabetical
        'top_record_types' => null,                 // null = alphabetical only
        //'top_record_types' => ['A', 'AAAA', 'CNAME', 'TXT', 'MX'],
    ],


    /**
     * Mail Settings
     */
    'mail' => [
        'enabled' => true,                          // Enable email functionality
        'from' => 'poweradmin@example.com',         // Default "from" address
        'from_name' => '',                          // Default "from" name
        'return_path' => 'poweradmin@example.com',  // Default "Return-Path" address
        'transport' => 'php',                       // Transport method: smtp, sendmail, php, or logger

        // SMTP settings
        'host' => 'smtp.example.com',              // SMTP server hostname
        'port' => 587,                             // SMTP server port
        'username' => '',                          // SMTP authentication username
        'password' => '',                          // SMTP password - AVOID: quotes, backslashes, line breaks
        'encryption' => 'tls',                     // Options: 'tls', 'ssl', ''
        'auth' => false,                           // Whether SMTP requires authentication

        // Sendmail settings
        'sendmail_path' => '/usr/sbin/sendmail -t -i', // Sendmail binary; -t reads recipients from headers (-bs is SMTP mode and drops piped messages)

        // Logger settings (for development/debugging)
        // When transport is set to 'logger', emails are logged to error_log and application logs
        // instead of being sent. This is useful for development and debugging password reset tokens.
    ],

    /**
     * Notification Settings
     */
    'notifications' => [
        'zone_access_enabled' => false,      // Enable/disable zone access change notifications
        'change_request_enabled' => false,   // Mail reviewers on new change requests and requesters on decisions (added in 4.6.0)
        'change_request_soa_contact' => false, // Also mail the zone's SOA contact about new change requests (added in 4.6.0)
    ],

    /**
     * Change Approval Settings
     */
    'approval' => [
        'enabled' => false,                  // Route changes of request-only users through review (added in 4.6.0)
        'require_review_for_all' => false,   // Record, zone comment and zone delete changes become requests for everyone; DNSSEC, metadata, owner/group and catalog changes stay direct (added in 4.6.0)
        'allow_self_approval' => true,       // False: a requester cannot approve their own change request (added in 4.6.0)
    ],

    /**
     * DNSSEC Settings
     */
    'dnssec' => [
        'enabled' => false,                        // Enable DNSSEC functionality (added in 2.1.7)
    ],

    /**
     * PowerDNS API Settings
     */
    'pdns_api' => [
        'display_name' => 'PowerDNS',              // PowerDNS name to identify server
        'url' => '',                               // PowerDNS API URL, e.g., 'http://127.0.0.1:8081' (added in 3.7.0)
        'key' => '',                               // PowerDNS API key (added in 3.7.0)
        'server_name' => 'localhost',              // PowerDNS server name used in API calls (added in 4.0.0)
        'timeout' => 10,                           // PowerDNS API request timeout in seconds (added in 4.4.0)
        'large_zone_threshold' => 0,               // API backend: zones with more records than this open on a name lookup, not the full list; needs PowerDNS 5.2; 0 = off (added in 4.6.0)
        'large_zones' => [],                       // API backend: zones that always open on a name lookup, e.g. ['rpz.example.com']; needs PowerDNS 5.0 or later, and is the way to do it before 5.2 (added in 4.6.0)
        'webserver_username' => '',                // PowerDNS webserver Basic Auth username (usually '#') (added in 4.0.3)
        'webserver_password' => '',                // PowerDNS webserver Basic Auth password (for /metrics endpoint) (added in 4.0.3)
    ],

    /**
     * Logging Settings
     *
     * There are two independent logging systems:
     *
     * 1. Audit logging (who did what) - controlled by 'database_enabled' and 'syslog_enabled'.
     *    Tracks user, zone, and group changes (create/edit/delete operations, login/logout).
     *    - database_enabled: writes audit events to log_users, log_zones, log_groups,
     *      and log_record_changes (the structured change log with before/after diffs) tables
     *    - syslog_enabled: writes audit events to syslog
     *
     * 2. Diagnostic logging (application errors and debug info) - controlled by 'type' and 'level'.
     *    Used for troubleshooting application issues (password reset flows, MFA, OIDC/SAML errors).
     *    Writes to PHP's error_log. Not related to audit logging.
     */
    'logging' => [
        // Diagnostic logging - application errors and debug info (writes to PHP error_log)
        'type' => 'null',                          // Options: 'null' (disabled), 'native' (PHP error_log) (added in 3.9.0)
        'level' => 'info',                         // Options: 'debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency' (added in 3.9.0)

        // Audit logging - tracks user, zone, and group operations
        'database_enabled' => false,               // Write audit events to database log tables (log_users, log_zones, log_groups, log_record_changes) (added in 3.2.0)
        'require_change_comment' => false,         // Require a reason for bulk record changes and change requests (added in 4.5.0)

        // Per-request API audit logging (writes to log_api; requires database_enabled)
        'api_request_logging' => false,            // Log every public API request; permission violations (401/403) are logged regardless (added in 4.5.0)
        'api_log_retention_days' => 0,             // Days to keep API log rows; 0 = keep forever (added in 4.5.0)

        // Syslog audit logging
        'syslog_enabled' => false,                 // Write audit events to syslog (added in 2.1.6)
        'syslog_identity' => 'poweradmin',         // Syslog identity (added in 2.1.6)
        'syslog_facility' => LOG_USER,             // Syslog facility (added in 2.1.6)
    ],

    /**
     * LDAP Settings
     *
     * WARNING: LDAP bind passwords containing single quotes ('), double quotes ("),
     * backslashes (\), or line breaks will cause configuration file generation to fail.
     * Use only alphanumeric characters and basic symbols in passwords.
     */
    'ldap' => [
        'enabled' => false,                        // Enable LDAP authentication (added in 2.1.7)
        'debug' => false,                          // Enable LDAP debug logging (added in 2.1.7)
        'uri' => 'ldap://domaincontroller.example.com',  // LDAP server URI (added in 2.1.7)
        'base_dn' => 'ou=users,dc=example,dc=com',      // Base DN where users are stored (added in 2.1.7)
        'bind_dn' => 'cn=admin,dc=example,dc=com',      // Bind DN for LDAP authentication (added in 2.1.7)
        'bind_password' => 'some_password',             // AVOID: quotes, backslashes, line breaks
        'user_attribute' => 'uid',                      // User attribute (uid for OpenLDAP, sAMAccountName for Active Directory) (added in 2.1.7)
        'protocol_version' => 3,                        // LDAP protocol version (added in 2.1.7)
        'search_filter' => '',                          // Additional search filter (added in 2.1.7)
        'sync_user_info' => false,                      // Sync fullname/email from LDAP on every login (added in 4.5.0)
        'fullname_attribute' => 'displayName',          // LDAP attribute for full name (displayName for AD, cn for OpenLDAP) (added in 4.5.0)
        'email_attribute' => 'mail',                    // LDAP attribute for email address (added in 4.5.0)
        'auto_provision' => false,                      // Create missing users on first successful LDAP login (added in 4.5.0)
        'allow_superuser_provisioning' => false,        // Let LDAP mappings grant user_is_ueberuser (added in 4.5.0)
        'default_permission_template' => 'Guest',       // Template for auto-provisioned users when no mapping matches (added in 4.5.0)
        'groups_attribute' => 'memberOf',               // LDAP attribute holding group memberships (added in 4.5.0)

        // Maps LDAP groups to permission template names. Keys must equal the
        // groups_attribute value exactly, so the full DN for memberOf; same
        // semantics as the oidc/saml sections (added in 4.5.0)
        'permission_template_mapping' => [
            // 'cn=dns-admins,ou=groups,dc=example,dc=com' => 'Administrator',
            // 'cn=dns-operators,ou=groups,dc=example,dc=com' => 'Viewer',
        ],

        // Maps LDAP groups to Poweradmin group name(s), 1:n supported (added in 4.5.0)
        'group_mapping' => [
            // 'cn=dns-admins,ou=groups,dc=example,dc=com' => 'Administrators',
            // 'cn=dns-operators,ou=groups,dc=example,dc=com' => ['Zone Managers', 'Editors'],
        ],
        'session_cache_timeout' => 300,                 // Session cache timeout in seconds (5 minutes). Set to 0 to disable caching. (added in 4.1.0)
        // Examples:
        // '(memberOf=cn=powerdns,ou=groups,dc=poweradmin,dc=org)'
        // '(objectClass=account)'
        // '(objectClass=person)(memberOf=cn=admins,ou=groups,dc=poweradmin,dc=org)'
        // '(cn=*admin*)'
    ],

    /**
     * Miscellaneous Settings
     */
    'misc' => [
        'display_stats' => false,                      // Display memory usage and execution time
        'timezone' => 'UTC',                           // Default timezone (e.g. 'Europe/Berlin', 'Asia/Shanghai')
        'record_comments_sync' => false,               // Enable bidirectional comment sync between A and PTR records (added in 3.9.0)
        'edit_conflict_resolution' => 'last_writer_wins', // Zone edit form saved after the SOA serial moved: 'last_writer_wins' saves it, 'only_latest_version' refuses it
        'display_errors' => false,                     // Display PHP errors (false for production) (added in 4.0.0)
        'show_generated_passwords' => true,            // Show generated passwords on user creation (added in 4.0.0)
        'template_cache' => false,                     // Cache compiled templates on disk for faster rendering (added in 4.5.0)
        'template_cache_path' => '',                   // Compiled template directory; empty means var/cache/twig (added in 4.5.0)
    ],

    /**
     * API Settings
     */
    'api' => [
        'enabled' => false,                            // Enable API functionality (including API keys)
        // Basic auth does not ask for a second factor; use API keys for MFA accounts
        'basic_auth_enabled' => false,                 // Enable HTTP Basic Authentication for public API endpoints
        'basic_auth_realm' => 'Poweradmin API',        // Realm name for HTTP Basic Authentication
        'docs_enabled' => false,                       // Enable API documentation at /api/docs endpoint
        'max_keys_per_user' => 5,                      // Maximum number of API keys per user (admin users have no limit)
        'bulk_max_operations' => 1000,                 // Maximum operations in one bulk records request, or records in one RRset replace; 0 = no limit (added in 4.6.0)
    ],

    /**
     * Health Check Settings
     *
     * Both endpoints answer without a session and without an API key, so they are
     * disabled by default. Restrict them at the reverse proxy when enabling.
     */
    'health' => [
        'enabled' => false,                            // Enable unauthenticated health endpoint at /api/health (added in 4.5.0)
        'ping_enabled' => false,                       // Enable unauthenticated liveness endpoint at /ping (added in 4.5.0)
        'db_timeout' => 2,                             // Database connect timeout in seconds used by the health check (added in 4.5.0)
        'pdns_timeout' => 2,                           // PowerDNS API timeout in seconds used by the health check (added in 4.5.0)
        'token' => '',                                 // When set, /api/health answers only requests sending it in the X-Health-Token header (added in 4.5.0)
        'cache_seconds' => 0,                          // Reuse the last /api/health result for this many seconds; 0 runs the checks on every request (added in 4.5.0)
    ],

    // Optional OpenTelemetry SDK export via OTLP/HTTP (added in 4.6.0). See DOCKER.md for OTEL_* overrides.
    'otel' => [
        'enabled' => false,
        'endpoint' => 'http://localhost:4318',
        'service_name' => 'poweradmin',
        'sample_rate' => 1.0,                         // Fraction of requests traced, independent of audit events
        'trust_incoming_context' => false,             // Only behind a gateway that sanitizes traceparent
        'audit_logs' => true,                         // Only when otel.enabled is true
    ],

    /**
     * Metrics Settings
     *
     * Prometheus text-format endpoint at /api/metrics with counts about Poweradmin
     * itself (zones, DNSSEC-signed zones, users, optionally records). Needs the
     * API to be enabled. With require_auth the caller needs an API key (or basic
     * auth) of a user with the server_status_view permission; keys restricted to
     * zones are refused.
     */
    'metrics' => [
        'enabled' => false,                            // Enable the metrics endpoint at /api/metrics (added in 4.6.0)
        'require_auth' => true,                        // Require an API key/basic auth with server_status_view (added in 4.6.0)
        'count_records' => false,                      // Also count records; database backend only, can be slow on large installs (added in 4.6.0)
    ],

    /**
     * User Agreement Settings
     */
    'user_agreement' => [
        'enabled' => false,                            // Enable user agreement system
        'current_version' => '1.0',                    // Current agreement version
        'require_on_version_change' => true,           // Require re-acceptance when version changes
    ],

    /**
     * OIDC (OpenID Connect) Authentication Settings
     */
    'oidc' => [
        'enabled' => false,                   // Enable OIDC authentication
        'auto_provision' => true,             // Automatically create user accounts from OIDC
        'link_by_email' => true,              // Link OIDC accounts by email to existing users without a local password
        'require_verified_email' => false,    // Only link by email when the provider sends email_verified (added in 4.5.0)
        'allow_superuser_provisioning' => false, // Let OIDC mappings grant user_is_ueberuser (added in 4.5.0)
        'sync_user_info' => true,             // Sync user information (name, email) from OIDC provider
        'verify_id_token' => false,           // Verify the ID token signature, issuer, audience, expiry and nonce; a provider can override it (added in 4.6.0)
        'default_permission_template' => 'Guest',  // Default permission template for new OIDC users (minimal access until assigned proper role)

        // Only admit logins whose claims match, for every OIDC provider. Claims are read from the
        // userinfo response and the ID token. Each one must be present and equal the value, or
        // contain it when the claim is a list (groups, roles). Checked before account lookup, so
        // it also gates existing accounts. Empty admits everyone the provider authenticates.
        'required_claims' => [  // Claim name => required value (added in 4.6.0)
            // 'department' => 'it',
            // 'groups' => 'dns-admins',
        ],

        // Permission template mapping for automatic role assignment
        // Maps OIDC groups to existing user permission template names
        // Note: Users can only have one permission template assigned
        // Configure your actual group mappings in config/settings.php
        //
        // Predefined user permission templates:
        //   - 'Administrator' - Full administrative rights
        //   - 'Viewer' - Read-only access to own zones
        //   - 'Guest' - Temporary access with no permissions (awaiting approval)
        'permission_template_mapping' => [
            // Examples (configure your actual mappings in settings.php):
            // 'poweradmin-admins' => 'Administrator',    // Full admin access
            // 'dns-operators' => 'Viewer',               // Read-only zone access
            // 'dns-viewers' => 'Guest',                  // Minimal access (awaiting approval)
        ],

        // Group membership mapping for automatic group assignment
        // Maps OIDC groups to Poweradmin groups (users can belong to multiple groups)
        // Configure your actual group mappings in config/settings.php
        //
        // Each value can be a single group name or a list of group names so one
        // OIDC group can grant access to several Poweradmin groups (1:n mapping).
        //
        // Predefined Poweradmin groups:
        //   - 'Administrators' - Full administrative access to all system functions
        //   - 'Zone Managers' - Full zone management including creation, editing, and deletion
        //   - 'Editors' - Edit zone records but cannot modify SOA and NS records
        //   - 'Viewers' - Read-only access to zones with search capability
        //   - 'Guests' - Temporary group with no permissions (awaiting approval)
        'group_mapping' => [
            // Examples (configure your actual mappings in settings.php):
            // 'poweradmin-admins' => 'Administrators',         // Single mapping
            // 'dns-managers' => 'Zone Managers',
            // 'dns-editors' => 'Editors',
            // 'dns-viewers' => 'Viewers',
            // 'dns-guests' => 'Guests',
            // 'team1' => ['Editors', 'Viewers'],               // 1:n mapping (added in 4.4.0)
        ],

        // Provider configurations
        'providers' => [
            // Example Azure AD configuration
            /*
            'azure' => [
                'name' => 'Microsoft Azure AD',
                'display_name' => 'Sign in with Microsoft',
                'client_id' => '',                     // Application (client) ID from Azure
                'client_secret' => '',                 // Client secret from Azure
                'tenant' => 'common',                  // Tenant ID or 'common' for multi-tenant
                'response_mode' => 'query',            // 'query' (default) or 'form_post' (HTTPS only, works with any provider; added in 4.5.0)
                'auto_discovery' => true,
                'metadata_url' => 'https://login.microsoftonline.com/{tenant}/v2.0/.well-known/openid-configuration',
                'logout_url' => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/logout',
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
            */

            // Example Google configuration
            /*
            'google' => [
                'name' => 'Google',
                'display_name' => 'Sign in with Google',
                'client_id' => '',                     // Client ID from Google Cloud Console
                'client_secret' => '',                 // Client secret from Google Cloud Console
                'auto_discovery' => true,
                'metadata_url' => 'https://accounts.google.com/.well-known/openid-configuration',
                'logout_url' => 'https://accounts.google.com/logout',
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
            */

            // Example Keycloak configuration
            /*
            'keycloak' => [
                'name' => 'Keycloak',
                'display_name' => 'Sign in with Keycloak',
                'client_id' => '',                     // Client ID from Keycloak
                'client_secret' => '',                 // Client secret from Keycloak
                'base_url' => 'https://keycloak.example.com',
                'realm' => 'master',                   // Keycloak realm name
                'auto_discovery' => true,
                'metadata_url' => '{base_url}/realms/{realm}/.well-known/openid-configuration',
                'logout_url' => '{base_url}/realms/{realm}/protocol/openid-connect/logout',
                'scopes' => 'openid profile email groups',
                'user_mapping' => [
                    'username' => 'preferred_username',
                    'email' => 'email',
                    'first_name' => 'given_name',
                    'last_name' => 'family_name',
                    'display_name' => 'name',
                    'groups' => 'groups',
                ],
            ],
            */

            // Example Okta configuration
            /*
            'okta' => [
                'name' => 'Okta',
                'display_name' => 'Sign in with Okta',
                'client_id' => '',                     // Client ID from Okta
                'client_secret' => '',                 // Client secret from Okta
                'domain' => 'your-org.okta.com',      // Your Okta domain
                'auto_discovery' => true,
                'metadata_url' => 'https://{domain}/.well-known/openid-configuration',
                'logout_url' => 'https://{domain}/oauth2/v1/logout',
                'scopes' => 'openid profile email groups',
                'user_mapping' => [
                    'username' => 'preferred_username',
                    'email' => 'email',
                    'first_name' => 'given_name',
                    'last_name' => 'family_name',
                    'display_name' => 'name',
                    'groups' => 'groups',
                    'subject' => 'sub',
                ],
            ],
            */

            // Example Authentik configuration
            /*
            'authentik' => [
                'name' => 'Authentik',
                'display_name' => 'Sign in with Authentik',
                'client_id' => '',                     // Client ID from Authentik
                'client_secret' => '',                 // Client secret from Authentik
                'base_url' => 'https://authentik.example.com',
                'application_slug' => 'poweradmin',    // Application slug in Authentik
                'auto_discovery' => true,
                'metadata_url' => '{base_url}/application/o/{application_slug}/.well-known/openid-configuration',
                'logout_url' => '{base_url}/application/o/{application_slug}/end-session/',
                'scopes' => 'openid profile email',
                'user_mapping' => [
                    'username' => 'preferred_username',
                    'email' => 'email',
                    'first_name' => 'given_name',
                    'last_name' => 'family_name',
                    'display_name' => 'name',
                    'groups' => 'groups',
                ],
            ],
            */

            // Example Auth0 configuration
            /*
            'auth0' => [
                'name' => 'Auth0',
                'display_name' => 'Sign in with Auth0',
                'client_id' => '',                     // Client ID from Auth0
                'client_secret' => '',                 // Client secret from Auth0
                'domain' => 'your-domain.auth0.com',  // Your Auth0 domain
                'auto_discovery' => true,
                'metadata_url' => 'https://{domain}/.well-known/openid-configuration',
                'logout_url' => 'https://{domain}/v2/logout',
                'scopes' => 'openid profile email',
                'user_mapping' => [
                    'username' => 'nickname',
                    'email' => 'email',
                    'first_name' => 'given_name',
                    'last_name' => 'family_name',
                    'display_name' => 'name',
                    'groups' => 'groups',
                    'subject' => 'sub',
                ],
            ],
            */

            // Example GitHub configuration (OAuth 2.0, not OIDC; added in 4.6.0). Register an
            // OAuth App with the callback {interface.application_url}/oidc/callback.
            // emails_url reads the verified address, also when the profile email is private.
            /*
            'github' => [
                'name' => 'GitHub',
                'display_name' => 'Sign in with GitHub',
                'client_id' => '',                     // Client ID of the GitHub OAuth App
                'client_secret' => '',                 // Client secret of the GitHub OAuth App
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
            */

            // Generic OIDC provider configuration
            /*
            'generic' => [
                'name' => 'Generic OIDC',
                'display_name' => 'Sign in with OIDC',
                'client_id' => '',
                'client_secret' => '',
                'auto_discovery' => false,             // Set to false for manual endpoint configuration
                'authorize_url' => '',                 // Authorization endpoint URL
                'token_url' => '',                     // Token endpoint URL
                'userinfo_url' => '',                  // UserInfo endpoint URL
                'logout_url' => '',                    // Logout endpoint URL (optional)
                'emails_url' => '',                    // OAuth 2.0 email list such as GitHub's /user/emails (optional)
                'verify_id_token' => true,             // Overrides oidc.verify_id_token for this provider (added in 4.6.0)
                'jwks_url' => '',                      // Signing keys URL; required with verification unless auto_discovery finds it
                'issuer' => '',                        // Expected iss; required with verification unless auto_discovery finds it
                'scopes' => 'openid profile email',
                'user_mapping' => [
                    'username' => 'preferred_username',
                    'email' => 'email',
                    'first_name' => 'given_name',
                    'last_name' => 'family_name',
                    'display_name' => 'name',
                    'groups' => 'groups',
                ],
            ],
            */
        ],
    ],

    /**
     * SAML (Security Assertion Markup Language) Authentication Settings
     */
    'saml' => [
        'enabled' => false,                   // Enable SAML authentication
        'auto_provision' => true,             // Automatically create user accounts from SAML
        'link_by_email' => true,              // Link SAML accounts by email to existing users without a local password
        'allow_superuser_provisioning' => false, // Let SAML mappings grant user_is_ueberuser (added in 4.5.0)
        'sync_user_info' => true,             // Sync user information (name, email) from SAML provider
        'default_permission_template' => 'Guest',  // Default permission template for new SAML users (minimal access until assigned proper role)

        // Only admit logins whose attributes match. SAML sends every attribute as a list, so
        // the value must be one of its entries. Use the attribute names your IdP sends.
        'required_attributes' => [  // Attribute name => required value (added in 4.6.0)
            // 'department' => 'it',
        ],

        // Permission template mapping for automatic role assignment
        // Maps SAML groups/roles to existing user permission template names
        // Note: Users can only have one permission template assigned
        // Configure your actual group mappings in config/settings.php
        //
        // Predefined user permission templates:
        //   - 'Administrator' - Full administrative rights
        //   - 'Viewer' - Read-only access to own zones
        //   - 'Guest' - Temporary access with no permissions (awaiting approval)
        'permission_template_mapping' => [
            // Examples (configure your actual mappings in settings.php):
            // 'poweradmin-admins' => 'Administrator',    // Full admin access
            // 'dns-operators' => 'Viewer',               // Read-only zone access
            // 'dns-viewers' => 'Guest',                  // Minimal access (awaiting approval)
        ],

        // Group membership mapping for automatic group assignment
        // Maps SAML groups/roles to Poweradmin groups (users can belong to multiple groups)
        // Configure your actual group mappings in config/settings.php
        //
        // Each value can be a single group name or a list of group names so one
        // SAML group can grant access to several Poweradmin groups (1:n mapping).
        //
        // Predefined Poweradmin groups:
        //   - 'Administrators' - Full administrative access to all system functions
        //   - 'Zone Managers' - Full zone management including creation, editing, and deletion
        //   - 'Editors' - Edit zone records but cannot modify SOA and NS records
        //   - 'Viewers' - Read-only access to zones with search capability
        //   - 'Guests' - Temporary group with no permissions (awaiting approval)
        'group_mapping' => [
            // Examples (configure your actual mappings in settings.php):
            // 'poweradmin-admins' => 'Administrators',         // Single mapping
            // 'dns-managers' => 'Zone Managers',
            // 'dns-editors' => 'Editors',
            // 'dns-viewers' => 'Viewers',
            // 'dns-guests' => 'Guests',
            // 'team1' => ['Editors', 'Viewers'],               // 1:n mapping (added in 4.4.0)
        ],

        // Service Provider (SP) Settings - Your PowerAdmin instance
        'sp' => [
            'entity_id' => '',                // SP Entity ID (usually your PowerAdmin URL)
            'assertion_consumer_service_url' => '', // ACS URL (leave empty for auto-generation)
            'single_logout_service_url' => '',      // SLO URL (leave empty for auto-generation)
            'name_id_format' => 'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress',
            'x509cert' => '',                // SP X.509 Certificate (optional, for signing requests)
            'private_key' => '',             // SP Private Key (optional, for signing requests)
        ],

        // Provider configurations
        'providers' => [
            // Example Azure AD SAML configuration
            /*
            'azure' => [
                'name' => 'Microsoft Azure AD',
                'display_name' => 'Sign in with Microsoft (SAML)',
                'entity_id' => 'https://sts.windows.net/{tenant-id}/',
                'sso_url' => 'https://login.microsoftonline.com/{tenant-id}/saml2',
                'slo_url' => 'https://login.microsoftonline.com/{tenant-id}/saml2',
                'x509cert' => '',             // IdP X.509 Certificate (required)
                'allow_idp_initiated' => false, // Accept responses not tied to a sign-in started here: IdP-initiated, or no HTTPS (added in 4.4.3; true by default on 4.4.x and 4.5.x, false from 4.6.0)
                'x509cert_multi' => [         // Multiple certificates for rollover (optional)
                    'signing' => [],
                    'encryption' => []
                ],
                'user_mapping' => [
                    'username' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name',
                    'email' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress',
                    'first_name' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname',
                    'last_name' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname',
                    'display_name' => 'http://schemas.microsoft.com/identity/claims/displayname',
                    'groups' => 'http://schemas.microsoft.com/ws/2008/06/identity/claims/groups',
                ],
            ],
            */

            // Example Okta SAML configuration
            /*
            'okta' => [
                'name' => 'Okta',
                'display_name' => 'Sign in with Okta (SAML)',
                'entity_id' => 'http://www.okta.com/{app-id}',
                'sso_url' => 'https://{domain}.okta.com/app/{app-name}/{app-id}/sso/saml',
                'slo_url' => 'https://{domain}.okta.com/app/{app-name}/{app-id}/slo/saml',
                'x509cert' => '',             // Okta X.509 Certificate
                'allow_idp_initiated' => false, // Accept responses not tied to a sign-in started here: IdP-initiated, or no HTTPS (added in 4.4.3; true by default on 4.4.x and 4.5.x, false from 4.6.0)
                'user_mapping' => [
                    'username' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name',
                    'email' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress',
                    'first_name' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname',
                    'last_name' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname',
                    'display_name' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name',
                    'groups' => 'http://schemas.xmlsoap.org/claims/Group',
                ],
            ],
            */

            // Example Auth0 SAML configuration
            /*
            'auth0' => [
                'name' => 'Auth0',
                'display_name' => 'Sign in with Auth0 (SAML)',
                'entity_id' => 'urn:auth0:{tenant}:{connection}',
                'sso_url' => 'https://{tenant}.auth0.com/samlp/{client-id}',
                'slo_url' => 'https://{tenant}.auth0.com/samlp/{client-id}/logout',
                'x509cert' => '',             // Auth0 X.509 Certificate
                'allow_idp_initiated' => false, // Accept responses not tied to a sign-in started here: IdP-initiated, or no HTTPS (added in 4.4.3; true by default on 4.4.x and 4.5.x, false from 4.6.0)
                'user_mapping' => [
                    'username' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/nameidentifier',
                    'email' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress',
                    'first_name' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname',
                    'last_name' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname',
                    'display_name' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name',
                    'groups' => 'http://schemas.auth0.com/roles',
                ],
            ],
            */

            // Example Keycloak SAML configuration
            /*
            'keycloak' => [
                'name' => 'Keycloak',
                'display_name' => 'Sign in with Keycloak (SAML)',
                'entity_id' => 'https://keycloak.example.com/realms/{realm}',
                'sso_url' => 'https://keycloak.example.com/realms/{realm}/protocol/saml',
                'slo_url' => 'https://keycloak.example.com/realms/{realm}/protocol/saml',
                'x509cert' => '',             // Keycloak X.509 Certificate
                'allow_idp_initiated' => false, // Accept responses not tied to a sign-in started here: IdP-initiated, or no HTTPS (added in 4.4.3; true by default on 4.4.x and 4.5.x, false from 4.6.0)
                'user_mapping' => [
                    'username' => 'username',
                    'email' => 'email',
                    'first_name' => 'firstName',
                    'last_name' => 'lastName',
                    'display_name' => 'name',
                    'groups' => 'groups',
                ],
            ],
            */

            // Generic SAML provider configuration template
            // Copy and modify this template for your SAML Identity Provider
            /*
            'generic_saml' => [
                'enabled' => false,                // Set to true to enable this provider
                'name' => 'Generic SAML IdP',      // Internal provider name
                'display_name' => 'Sign in with SAML', // Text shown on login button

                // Identity Provider settings (get these from your IdP metadata)
                'entity_id' => 'https://your-idp.example.com/metadata',
                'sso_url' => 'https://your-idp.example.com/sso',
                'slo_url' => 'https://your-idp.example.com/slo',
                'x509cert' => '',              // Required: IdP X.509 Certificate (without headers/footers)
                'allow_idp_initiated' => false, // Accept responses not tied to a sign-in started here: IdP-initiated, or no HTTPS (added in 4.4.3; true by default on 4.4.x and 4.5.x, false from 4.6.0)

                // Attribute mapping - map SAML attributes to Poweradmin user fields
                'user_mapping' => [
                    'username' => 'uid',               // SAML attribute for username
                    'email' => 'email',                // SAML attribute for email
                    'first_name' => 'firstName',       // SAML attribute for first name
                    'last_name' => 'lastName',         // SAML attribute for last name
                    'display_name' => 'displayName',   // SAML attribute for display name
                    'groups' => 'groups',              // SAML attribute for groups/roles
                ],

                // Security settings (recommended for production)
                'security' => [
                    'nameIdEncrypted' => false,        // Whether NameID should be encrypted
                    'authnRequestsSigned' => false,    // Whether to sign authentication requests
                    'logoutRequestSigned' => false,    // Whether to sign logout requests
                    'logoutResponseSigned' => false,   // Whether to sign logout responses
                    'signMetadata' => false,           // Whether to sign SP metadata
                    'wantAssertionsSigned' => true,    // Require signed assertions from IdP
                    'wantNameId' => true,              // Require NameID in assertions
                    'wantAssertionsEncrypted' => false, // Require encrypted assertions
                    'wantNameIdEncrypted' => false,    // Require encrypted NameID
                    'requestedAuthnContext' => true,   // Request specific authentication context
                    'signatureAlgorithm' => 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256',
                    'digestAlgorithm' => 'http://www.w3.org/2001/04/xmlenc#sha256',
                ],
            ],
            */
        ],
    ],

    /**
     * Web Server Authentication (REMOTE_USER) Settings (added in 4.6.0)
     *
     * Signs users in as the user the web server or an authenticating reverse proxy
     * has already verified (Apache or nginx basic auth, Kerberos, mod_auth_mellon,
     * Authelia, oauth2-proxy). Enable it only when Poweradmin cannot be reached
     * except through that server: anyone who reaches PHP directly could claim any name.
     * nginx fills $remote_user from any client's Authorization header, so pass it to PHP
     * only where auth_basic checks it; behind auth_request use 'header' mode instead.
     * Only accounts created here or set to web server sign-in by an administrator
     * can sign in this way; a local, LDAP or SSO account with the same name is refused.
     * The user form shows the web server box only while this is on, so move accounts
     * back to a password before turning it off.
     */
    'remote_user' => [
        'enabled' => false,                   // Sign users in from the web server's authenticated user (added in 4.6.0)
        'server_variable' => 'REMOTE_USER',   // Server variable the web server sets to the user name (client-settable HTTP_* and PHP_AUTH_* names are refused) (added in 4.6.0)
        'header' => '',                       // Read the user from this proxy header instead (e.g. 'Remote-User'), which the proxy must overwrite, not append to; empty = use server_variable (added in 4.6.0)
        'trusted_proxies' => [],              // Proxy IPs/CIDRs allowed to send 'header', as PHP sees them (::ffff:10.0.0.5 is not 10.0.0.5); empty = header ignored (added in 4.6.0)
        'strip_realm' => false,               // Turn user@REALM and DOMAIN\user into user (one realm only: alice@A and alice@B become the same account) (added in 4.6.0)
        'email_attribute' => '',              // Variable (or header, in header mode) holding the email address, e.g. 'Remote-Email' (added in 4.6.0)
        'name_attribute' => '',               // Variable (or header) holding the full name, e.g. 'Remote-Name' (added in 4.6.0)
        'groups_attribute' => '',             // Variable (or header) holding the groups, e.g. 'Remote-Groups' (added in 4.6.0)
        'groups_separator' => ',',            // Separator between groups in groups_attribute (added in 4.6.0)
        'logout_url' => '',                   // Where to send users after logout to end the web server's own session; empty = Poweradmin login page (added in 4.6.0)
        'hide_login_form' => false,           // Hide the password form while the web server signs someone in (posted passwords still work) (added in 4.6.0)
        'auto_provision' => true,             // Create an account on first sign-in (added in 4.6.0)
        'allow_superuser_provisioning' => false, // Let mappings grant user_is_ueberuser (added in 4.6.0)
        'sync_user_info' => true,             // Update name and email from the attributes on each sign-in (added in 4.6.0)
        'default_permission_template' => 'Guest', // Permission template for new accounts (no permissions until an admin assigns a role) (added in 4.6.0)
        'permission_template_mapping' => [],  // Group => permission template name, as for 'saml' (added in 4.6.0)
        'group_mapping' => [],                // Group => Poweradmin group name or list of names, as for 'saml' (added in 4.6.0)
    ],

    // Module configuration
    // Each module can be enabled/disabled and may have additional settings.
    'modules' => [
        'csv_export' => [
            'enabled' => true,
        ],
        'zone_import_export' => [
            'enabled' => false,
            'auto_ttl_value' => 300,
            'max_file_size' => 1048576,
            // Records allowed in one import; 0 removes the cap
            'max_records' => 5000,
        ],
        'whois' => [
            'enabled' => false,
            'default_server' => '',
            'custom_servers' => [],
            'socket_timeout' => 10,
            'restrict_to_admin' => true,
        ],
        'rdap' => [
            'enabled' => false,
            'default_server' => '',
            'custom_servers' => [],
            'request_timeout' => 10,
            'restrict_to_admin' => true,
        ],
        'email_previews' => [
            'enabled' => false,
            'restrict_to_admin' => true,
        ],
        'dns_wizards' => [
            'enabled' => false,
            'available_types' => ['DMARC', 'SPF', 'DKIM', 'CAA', 'TLSA', 'SRV'],
            'caa_providers' => [
                'letsencrypt.org' => "Let's Encrypt",
                'digicert.com' => 'DigiCert',
                'sectigo.com' => 'Sectigo (Comodo)',
                'comodoca.com' => 'Sectigo (legacy domain)',
                'awstrust.com' => 'Amazon Trust Services',
                'amazontrust.com' => 'Amazon Trust Services (alt)',
                'amazonaws.com' => 'AWS Certificate Manager',
                'pki.goog' => 'Google Trust Services',
                'cloudflare.com' => 'Cloudflare',
                'godaddy.com' => 'GoDaddy',
                'globalsign.com' => 'GlobalSign',
                'entrust.com' => 'Entrust',
                'entrust.net' => 'Entrust (legacy)',
                'ssl.com' => 'SSL.com',
                'buypass.com' => 'Buypass',
                'usertrust.com' => 'USERTrust (Sectigo)',
                // RFC 8659: ";" as the issuer domain forbids issuance by every CA
                ';' => 'Disallow all CAs (no issuance permitted)',
            ],
        ],
        'secondary_zone_import' => [
            'enabled' => false,                         // Import a zone from a live primary over AXFR (API backend only)
        ],
    ],
];
