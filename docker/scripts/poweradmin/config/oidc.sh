#!/bin/bash
# Render OIDC settings as PHP on stdout using libvalues.sh.

########################
# Only include configured OpenID Connect providers.
# Output: PHP array entries on stdout.
########################
render_oidc_config() {
    cat <<EOF || return 1
    'oidc' => [
        'enabled' => $(to_php_bool "${PA_OIDC_ENABLED:-false}"),
        'auto_provision' => $(to_php_bool "${PA_OIDC_AUTO_PROVISION:-true}"),
        'link_by_email' => $(to_php_bool "${PA_OIDC_LINK_BY_EMAIL:-true}"),
        'require_verified_email' => $(to_php_bool "${PA_OIDC_REQUIRE_VERIFIED_EMAIL:-false}"),
        'sync_user_info' => $(to_php_bool "${PA_OIDC_SYNC_USER_INFO:-true}"),
        'verify_id_token' => $(to_php_bool "${PA_OIDC_VERIFY_ID_TOKEN:-false}"),
        'allow_superuser_provisioning' => $(to_php_bool "${PA_OIDC_ALLOW_SUPERUSER_PROVISIONING:-false}"),
        'default_permission_template' => $(php_sq "${PA_OIDC_DEFAULT_PERMISSION_TEMPLATE:-Guest}"),
        'required_claims' => [$(parse_mapping "${PA_OIDC_REQUIRED_CLAIMS:-}")],
        'permission_template_mapping' => [$(parse_mapping "${PA_OIDC_PERMISSION_TEMPLATE_MAPPING:-}")],
        'group_mapping' => [$(parse_mapping "${PA_OIDC_GROUP_MAPPING:-}")],
        'providers' => [
EOF

    if [ "$(to_php_bool "${PA_OIDC_AZURE_ENABLED:-false}")" = "true" ]; then
        cat <<EOF || return 1
            'azure' => [
                'name' => $(php_sq "${PA_OIDC_AZURE_NAME:-Microsoft Azure AD}"),
                'display_name' => $(php_sq "${PA_OIDC_AZURE_DISPLAY_NAME:-Sign in with Microsoft}"),
                'client_id' => $(php_sq "${PA_OIDC_AZURE_CLIENT_ID:-}"),
                'client_secret' => $(php_sq "${PA_OIDC_AZURE_CLIENT_SECRET:-}"),
                'tenant' => $(php_sq "${PA_OIDC_AZURE_TENANT:-common}"),
                'auto_discovery' => $(to_php_bool "${PA_OIDC_AZURE_AUTO_DISCOVERY:-true}"),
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

    if [ "$(to_php_bool "${PA_OIDC_GOOGLE_ENABLED:-false}")" = "true" ]; then
        cat <<EOF || return 1
            'google' => [
                'name' => $(php_sq "${PA_OIDC_GOOGLE_NAME:-Google}"),
                'display_name' => $(php_sq "${PA_OIDC_GOOGLE_DISPLAY_NAME:-Sign in with Google}"),
                'client_id' => $(php_sq "${PA_OIDC_GOOGLE_CLIENT_ID:-}"),
                'client_secret' => $(php_sq "${PA_OIDC_GOOGLE_CLIENT_SECRET:-}"),
                'auto_discovery' => $(to_php_bool "${PA_OIDC_GOOGLE_AUTO_DISCOVERY:-true}"),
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

    # GitHub uses OAuth 2.0 and requires explicit endpoints.
    if [ "$(to_php_bool "${PA_OIDC_GITHUB_ENABLED:-false}")" = "true" ]; then
        cat <<EOF || return 1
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

    if [ "$(to_php_bool "${PA_OIDC_GENERIC_ENABLED:-false}")" = "true" ]; then
        cat <<EOF || return 1
            'generic' => [
                'name' => $(php_sq "${PA_OIDC_GENERIC_NAME:-Generic OIDC}"),
                'display_name' => $(php_sq "${PA_OIDC_GENERIC_DISPLAY_NAME:-Sign in with OIDC}"),
                'client_id' => $(php_sq "${PA_OIDC_GENERIC_CLIENT_ID:-}"),
                'client_secret' => $(php_sq "${PA_OIDC_GENERIC_CLIENT_SECRET:-}"),
                'auto_discovery' => $(to_php_bool "${PA_OIDC_GENERIC_AUTO_DISCOVERY:-false}"),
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

    cat <<EOF || return 1
        ],
    ],
EOF
}
