#!/bin/bash
# Launch the requested command as PID 1 so it receives Docker signals directly.
# Requires: libpermissions.sh, libweb.sh and su-exec.

########################
# A read-only image or a restricted capability set may prevent setcap.
# Keep an explicit port, but fail if that port requires the missing capability.
# Globals: SERVER_PORT and UNPRIVILEGED_PORT.
# Side effects: refresh the probe when selecting a fallback port.
########################
poweradmin_prepare_port() {
    if setcap cap_net_bind_service=+ep "$FRANKENPHP_BIN" 2>/dev/null; then
        return 0
    fi

    if [[ -z "${SERVER_PORT:-}" ]]; then
        export SERVER_PORT=$UNPRIVILEGED_PORT
        configure_healthcheck
        warn "Could not restore port binding capability - falling back to port $UNPRIVILEGED_PORT"
    elif [ "$SERVER_PORT" -lt 1024 ] 2>/dev/null; then
        error "Cannot bind port $SERVER_PORT - setcap failed (read-only rootfs or CAP_SETFCAP dropped). Use SERVER_PORT=$UNPRIVILEGED_PORT or grant CAP_SETFCAP."
        return 1
    fi
}

########################
# Arguments: the image CMD or the complete command supplied by the operator.
# Only a root launch needs ownership changes and a switch to www-data.
########################
poweradmin_run() {
    if [[ "$IS_ROOT" == true ]]; then
        setup_permissions
        if [[ "$1" == frankenphp ]]; then
            poweradmin_prepare_port
        fi
        exec su-exec www-data "$@"
    fi
    exec "$@"
}
