#!/bin/bash
# Docker runs the probe in a separate process. Read the port and path
# selected by setup, including any fallback after dropping capabilities.
set -e
# Requires: poweradmin/env.sh and curl.

source "${BASH_SOURCE[0]%/*}/env.sh"

port=$DEFAULT_PORT
path=/
if [[ -r "$SERVER_PORT_FILE" ]]; then
    port=$(< "$SERVER_PORT_FILE")
fi
if [[ -r "$HEALTH_PATH_FILE" ]]; then
    path=$(< "$HEALTH_PATH_FILE")
fi

curl -sf "http://localhost:${port}${path}" -o /dev/null || exit 1
