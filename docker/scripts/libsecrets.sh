#!/bin/bash
# Resolve file-backed environment variables before reading any configuration.
# Requires: liblog.sh.

########################
# Use positional parameters so generic names like name, path and value
# always refer to the caller's environment, even inside this function.
# Arguments: source variable, target variable and path.
########################
load_secret_file() {
    [[ -n "$3" ]] || return 0
    if [[ -n "${!2:-}" ]]; then
        error "Both $2 and $1 are set but are exclusive"
        return 1
    fi
    if [[ ! -f "$3" || ! -r "$3" ]]; then
        error "$1 does not point to a readable file"
        return 1
    fi

    debug "Loading $2 from $1"
    local __pa_secret_contents
    __pa_secret_contents=$(< "$3") || return 1
    declare -gx "$2=$__pa_secret_contents" || return 1
    unset "$1"
}

########################
# Enumerate exported names only. Values may contain whitespace and newlines.
# Side effects: export each target and remove its __FILE variable.
# Returns: nonzero on conflicting values or unreadable files.
########################
process_secret_files() {
    local __pa_secret_source
    while IFS= read -r __pa_secret_source; do
        [[ "$__pa_secret_source" == ?*__FILE ]] || continue
        load_secret_file "$__pa_secret_source" "${__pa_secret_source%__FILE}" "${!__pa_secret_source}" || return 1
    done < <(compgen -e)
}
