#!/bin/bash
# Render SAML settings as PHP on stdout using libvalues.sh.

########################
# Arguments: PHP setting, explicit URL and the fallback route below /saml.
# Omit absent URLs so application-level discovery still works.
########################
render_saml_url() {
    local key="$1" url="$2" route="$3"
    if [[ -z "$url" && -n "${PA_BASE_URL:-}" ]]; then
        url="${PA_BASE_URL}/saml/$route"
    fi
    if [[ -n "$url" ]]; then
        printf "            '%s' => %s,\n" "$key" "$(php_sq "$url")"
    fi
}

########################
# SAML service provider settings and enabled identity providers.
# Output: PHP array entries on stdout.
########################
render_saml_config() {
    # Braces cannot sit inside a ${VAR:-default} expansion, so these defaults are assigned first
    local saml_azure_entity_id='https://sts.windows.net/{tenant}/'
    local saml_azure_sso_url='https://login.microsoftonline.com/{tenant}/saml2'
    local saml_azure_slo_url='https://login.microsoftonline.com/{tenant}/saml2'
    [ -n "${PA_SAML_AZURE_ENTITY_ID:-}" ] && saml_azure_entity_id="${PA_SAML_AZURE_ENTITY_ID}"
    [ -n "${PA_SAML_AZURE_SSO_URL:-}" ] && saml_azure_sso_url="${PA_SAML_AZURE_SSO_URL}"
    [ -n "${PA_SAML_AZURE_SLO_URL:-}" ] && saml_azure_slo_url="${PA_SAML_AZURE_SLO_URL}"

    cat <<EOF || return 1
    'saml' => [
        'enabled' => $(to_php_bool "${PA_SAML_ENABLED:-false}"),
        'auto_provision' => $(to_php_bool "${PA_SAML_AUTO_PROVISION:-true}"),
        'link_by_email' => $(to_php_bool "${PA_SAML_LINK_BY_EMAIL:-true}"),
        'sync_user_info' => $(to_php_bool "${PA_SAML_SYNC_USER_INFO:-true}"),
        'allow_superuser_provisioning' => $(to_php_bool "${PA_SAML_ALLOW_SUPERUSER_PROVISIONING:-false}"),
        'default_permission_template' => $(php_sq "${PA_SAML_DEFAULT_PERMISSION_TEMPLATE:-Guest}"),
        'required_attributes' => [$(parse_mapping "${PA_SAML_REQUIRED_ATTRIBUTES:-}")],
        'permission_template_mapping' => [$(parse_mapping "${PA_SAML_PERMISSION_TEMPLATE_MAPPING:-}")],
        'group_mapping' => [$(parse_mapping "${PA_SAML_GROUP_MAPPING:-}")],

        // Service Provider (SP) Settings - Your PowerAdmin instance
        'sp' => [
EOF

    render_saml_url entity_id "${PA_SAML_SP_ENTITY_ID:-}" metadata || return 1
    render_saml_url assertion_consumer_service_url "${PA_SAML_SP_ACS_URL:-}" acs || return 1
    render_saml_url single_logout_service_url "${PA_SAML_SP_SLS_URL:-}" sls || return 1
    cat <<EOF || return 1
            'name_id_format' => $(php_sq "${PA_SAML_SP_NAME_ID_FORMAT:-urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress}"),
            'x509cert' => $(php_sq "${PA_SAML_SP_X509_CERT:-}"),
            'private_key' => $(php_sq "${PA_SAML_SP_PRIVATE_KEY:-}"),
        ],

        // Provider configurations
        'providers' => [
EOF

    if [ "$(to_php_bool "${PA_SAML_AZURE_ENABLED:-false}")" = "true" ]; then
        cat <<EOF || return 1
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

    if [ "$(to_php_bool "${PA_SAML_OKTA_ENABLED:-false}")" = "true" ]; then
        cat <<EOF || return 1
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

    if [ "$(to_php_bool "${PA_SAML_AUTH0_ENABLED:-false}")" = "true" ]; then
        cat <<EOF || return 1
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

    if [ "$(to_php_bool "${PA_SAML_KEYCLOAK_ENABLED:-false}")" = "true" ]; then
        cat <<EOF || return 1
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

    if [ "$(to_php_bool "${PA_SAML_GENERIC_ENABLED:-false}")" = "true" ]; then
        cat <<EOF || return 1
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

    cat <<EOF || return 1
        ],
    ],
EOF
}
