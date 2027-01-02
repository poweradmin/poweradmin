#!/bin/bash
# Keep the environment and mounted settings paths mutually exclusive.

########################
# Check the backend as the web user before creating settings or database state.
# A mounted file may contain executable PHP. Never load it as root.
########################
prepare_session_config() {
    local -a as_web_user=()
    if [[ "$IS_ROOT" == true ]]; then
        as_web_user=(su-exec www-data)
    fi

    if [[ -s "$CONFIG_FILE" ]]; then
        "${as_web_user[@]}" php -d display_errors=stderr /opt/poweradmin/scripts/poweradmin/check-session.php --file
    elif [[ "${PA_SESSION_STORAGE-native}" != native ]]; then
        "${as_web_user[@]}" php -d display_errors=stderr /opt/poweradmin/scripts/poweradmin/check-session.php --environment
    fi
}
