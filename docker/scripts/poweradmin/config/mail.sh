#!/bin/bash
# Render mail settings as PHP on stdout using libvalues.sh.

########################
# Mail delivery, permissions and change notifications.
# Output: PHP array entries on stdout.
########################
render_mail_config() {
    cat <<EOF || return 1
    'mail' => [
        'enabled' => $(to_php_bool "${PA_MAIL_ENABLED:-true}"),
        'transport' => $(php_sq "${PA_MAIL_TRANSPORT:-php}"),
        'host' => $(php_sq "${PA_SMTP_HOST:-}"),
        'port' => $(php_num PA_SMTP_PORT "${PA_SMTP_PORT:-587}" 587),
        'username' => $(php_sq "${PA_SMTP_USER:-}"),
        'password' => $(php_sq "${PA_SMTP_PASSWORD:-}"),
        'encryption' => $(php_sq "${PA_SMTP_ENCRYPTION:-tls}"),
        'from' => $(php_sq "${PA_MAIL_FROM:-}"),
        'from_name' => $(php_sq "${PA_MAIL_FROM_NAME:-}"),
        'return_path' => $(php_sq "${PA_MAIL_RETURN_PATH:-poweradmin@example.com}"),
        'auth' => $(to_php_bool "${PA_SMTP_AUTH:-false}"),
        'sendmail_path' => $(php_sq "${PA_SENDMAIL_PATH:-/usr/sbin/sendmail -t -i}"),
    ],
    'permissions' => [
        'show_user_access_templates' => $(to_php_bool "${PA_SHOW_USER_ACCESS_TEMPLATES:-true}"),
        'show_group_access_templates' => $(to_php_bool "${PA_SHOW_GROUP_ACCESS_TEMPLATES:-true}"),
    ],
    'notifications' => [
        'zone_access_enabled' => $(to_php_bool "${PA_NOTIFICATION_ZONE_ACCESS:-false}"),
        'change_request_enabled' => $(to_php_bool "${PA_NOTIFICATION_CHANGE_REQUEST:-false}"),
        'change_request_soa_contact' => $(to_php_bool "${PA_NOTIFICATION_CHANGE_REQUEST_SOA_CONTACT:-false}"),
    ],
    'approval' => [
        'enabled' => $(to_php_bool "${PA_APPROVAL_ENABLED:-false}"),
        'require_review_for_all' => $(to_php_bool "${PA_APPROVAL_REQUIRE_REVIEW_FOR_ALL:-false}"),
        'allow_self_approval' => $(to_php_bool "${PA_APPROVAL_ALLOW_SELF_APPROVAL:-true}"),
    ],
EOF
}
