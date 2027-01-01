#!/bin/bash
# Keep diagnostics out of command substitutions that produce PHP or SQL.

info() {
    printf '[%(%Y-%m-%d %H:%M:%S)T] %s\n' -1 "$*"
}

debug() {
    if [[ "${DEBUG:-false}" == true ]]; then
        info "DEBUG: $*" >&2
    fi
}

warn() {
    info "WARNING: $*" >&2
}

error() {
    info "ERROR: $*" >&2
}
