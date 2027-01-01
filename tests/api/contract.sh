# The functional suite uses curl's HTTP code write-out and discards some probe bodies.
# Capture those too, including requests made in pipelines and command substitutions.
contract_request() {
    local args=() format="" discard=false file metadata method status url media
    while (( $# )); do
        case "$1" in
            -w) format="$2"; shift ;;
            -o) discard=true; shift ;;
            *) args+=("$1") ;;
        esac
        shift
    done

    file=$(mktemp "$contract_dir/response.XXXXXXXX") || return 1
    metadata=$(curl "${args[@]}" -o "$file" -w '%{method} %{http_code} %{url_effective} %{content_type}') || return 1
    read -r method status url media <<< "$metadata"
    printf '%s\n' "$method" "$status" "${url%%\?*}" "$media" "${ROUTER_ERROR:-}" > "$file.meta"
    if ! "$discard"; then
        cat "$file"
    fi
    printf '%b' "${format//\%\{http_code\}/$status}"
}

start_contract_checks() {
    command -v php >/dev/null || { echo "API v2 contract checks require PHP CLI" >&2; return 1; }
    contract_dir=$(mktemp -d)
    trap 'rm -rf -- "$contract_dir"' EXIT
    if [[ -n "${OPENAPI_SPEC:-}" ]]; then
        cp "$OPENAPI_SPEC" "$contract_dir/spec.json"
    else
        (cd "$SCRIPT_DIR/../.." && composer docs:api) > "$contract_dir/spec.json"
    fi
    jq -e '.paths and .components.schemas.ApiError' "$contract_dir/spec.json" >/dev/null
    trap 'delete_created_zones; finish_contract_checks' EXIT
}

finish_contract_checks() {
    local result=0
    php "$SCRIPT_DIR/validate-responses.php" "$contract_dir" || result=$?
    rm -rf -- "$contract_dir"
    return "$result"
}
