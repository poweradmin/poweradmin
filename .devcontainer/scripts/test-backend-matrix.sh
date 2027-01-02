#!/usr/bin/env bash
# Run the integration suite once per PowerDNS version and API v2 on all six frontends.
set -euo pipefail
cd "$(dirname "$0")/../.."

api_only=0
keep_logs=0
while (( $# )); do
    case "$1" in
        --api-only) api_only=1 ;;
        --keep-logs) keep_logs=1 ;;
        *) break ;;
    esac
    shift
done
versions=("${@:-5.1}")
if [[ ${1:-} == --all && $# == 1 ]]; then versions=(4.9 5.0 5.1); fi
for version in "${versions[@]}"; do
    case "$version" in
        4.9|5.0|5.1) ;;
        *) echo "Usage: composer tests:backends [-- [--api-only] [--keep-logs] [--all | 4.9 5.0 5.1]]" >&2; exit 2 ;;
    esac
done
for tool in docker jq curl; do command -v "$tool" >/dev/null || { echo "Missing $tool" >&2; exit 2; }; done
if (( ! api_only )) && [[ ! -x vendor/bin/phpunit ]]; then
    echo "Run composer install first." >&2
    exit 2
fi
logs=$(mktemp -d)
echo "Logs in $logs"
prefix="pa-matrix-$(basename "$logs" | tr '[:upper:]' '[:lower:]' | tr -cd 'a-z0-9')"
runner="$prefix-runner"
# shellcheck disable=SC2317 # Called by the EXIT trap.
finish() {
    local rc=$?
    docker image rm "$runner" "$prefix-fpm-"{mysql,pgsql,sqlite} >/dev/null 2>&1 || true
    if (( ! rc && ! keep_logs )); then rm -rf "$logs"; fi
}
trap finish EXIT
results="$logs/results"
row() {
    printf '%-8s %-16s %7s %7s %7s %8s %s\n' "$@" >>"$results"
}
row PowerDNS Suite Tests Failed Skipped Seconds Result
failed=0
run_suite() {
    local name=$1 status=PASS start=$SECONDS file="$logs/$version-$1.log"
    local total=0 errors=0 skipped=0 allowed=0
    shift
    echo "Running $version $name"
    if ! "$@" >"$file" 2>&1; then status=FAIL; fi

    # Both suites exit successfully on skips, including when a required backend is missing.
    if [[ $name == integration ]]; then
        read -r total errors skipped < <(awk '
            /^OK \([0-9]+ tests?,/ { total = substr($2, 2) }
            /^Tests: / {
                gsub(/[,.]/, "")
                total = $2
                for (i = 3; i <= NF; i++) {
                    if ($i == "Failures:" || $i == "Errors:") errors += $(i + 1)
                    if ($i == "Skipped:") skipped = $(i + 1)
                }
            }
            END {print total + 0, errors + 0, skipped + 0}' "$file")
        if grep -Fq 'ZoneNameBackfillUpdateScriptIntegrationTest::testMissingDomainsTableIsSkippedWithoutError with data set "sqlite"' "$file"; then
            allowed=1
        fi
    else
        read -r total errors skipped < <(awk '
            { gsub(/\033\[[0-9;]*m/, "") }
            /^Total Tests: / { total = $3 }
            /^Failed: / { errors = $2 }
            /^Skipped: / { skipped = $2 }
            END {print total + 0, errors + 0, skipped + 0}' "$file")
        if [[ $name == *-api ]] && grep -Fq 'SKIP: Atomic rollback is not available on the API backend' "$file"; then
            allowed=1
        fi
    fi
    if (( total <= skipped || skipped != allowed || errors > 0 )); then
        echo "Missing tests, failures or unexpected skips in $name" >&2
        status=FAIL
    fi
    if [[ $status == FAIL ]]; then failed=1; fi
    row "$version" "$name" "$total" "$errors" "$skipped" "$((SECONDS - start))" "$status"
}

integration() {
    # Integration fixtures use loopback ports. Forward them inside a disposable runner.
    local base
    base=$(jq -r '.services["app-pgsql-api"].image' "$config")
    if [[ ! -f $logs/runner-ready ]]; then
        docker build --build-arg "BASE=$base" -t "$runner" - <<'BUILD'
ARG BASE=poweradmin-devcontainer-fpm:8.4
FROM ${BASE}
RUN apt-get update && apt-get install -y socat && docker-php-ext-install pcntl
BUILD
        touch "$logs/runner-ready"
    fi
    # shellcheck disable=SC2016 # Expanded by the container shell.
    run_suite integration docker run --rm --network "${project}_internal" -v "$PWD:/app" -w /app "$runner" sh -ec '
        for pair in 3306:mysql:3306 5432:pgsql:5432 8181:pdns-mysql:8081 8186:pdns-mysql-api:8081 389:ldap:389; do
            target=${pair#*:}
            ip=$(getent ahostsv4 "${target%:*}" | head -1 | cut -d" " -f1)
            test -n "$ip"
            socat TCP4-LISTEN:${pair%%:*},bind=127.0.0.1,reuseaddr,fork TCP4:$ip:${pair##*:} &
        done
        sleep 1
        php -d memory_limit=-1 -d opcache.enable_cli=1 vendor/bin/phpunit --testsuite integration --exclude-group network --display-skipped --colors=never --no-progress --do-not-cache-result'
}

run_version() (
    local project="$prefix-${version/./}" config="$logs/$version.json" failed=0
    export PDNS_BRANCH="${version/./}" PDNS_EXTRA_ARG=--disable-syslog
    # The devcontainer lists alternate PowerDNS pins as commented-out assignments.
    PDNS_VERSION=$(awk -F '[=.]' -v branch="$PDNS_BRANCH" '
        /^#?PDNS_VERSION=[0-9]+\.[0-9]+\.[0-9]+$/ && $2 $3 == branch {print $2 "." $3 "." $4}
    ' .devcontainer/.env)
    [[ $PDNS_VERSION =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Expected one PowerDNS $version pin in .devcontainer/.env" >&2; exit 1; }
    export PDNS_VERSION
    if [[ $version == 5.1 ]]; then export PDNS_EXTRA_ARG=--enable-lua-record-updates=yes; fi
    # Retain the devcontainer DNS aliases, but never import fixtures into the developer's stack.
    # The API suite edits zone descriptions. Leave the interactive stack's defaults alone.
    sed "s/'show_zone_comments' => false/'show_zone_comments' => true/" .devcontainer/conf/settings-base.php >"$logs/settings-base.php"
    chmod 644 "$logs/settings-base.php"
    docker compose -p "$project" -f .devcontainer/docker-compose.yml config --format json |
        jq --arg prefix "$prefix" --arg project "$project" --arg settings "$logs/settings-base.php" '
        .services |= with_entries(
            if (.key | test("^app-(mysql|pgsql|sqlite)(-api)?$")) then
                .value.image = ($prefix + "-fpm-" + (.key | split("-")[1]))
            else . end |
            .value.networks.internal.aliases = [.value.container_name] |
            .value.container_name = ($project + "-" + .key) |
            .value.volumes |= ((. // []) | map(select(.target != "/workspaces"))) |
            if (.key == "apache" or (.key | startswith("app-"))) then
                .value.volumes += [{type:"bind", source:$settings, target:"/app/.devcontainer/conf/settings-base.php", read_only:true}]
            else . end |
            .value.ports |= ((. // []) | map(select(.target == 80) | .host_ip = "127.0.0.1" | del(.published)))
        )' >"$config"
    compose() { docker compose -p "$project" -f "$config" "$@"; }
    # shellcheck disable=SC2317 # Called by the EXIT trap.
    cleanup() {
        compose down -v --remove-orphans
        docker image rm "$project-apache" >/dev/null 2>&1 || true
    }
    trap cleanup EXIT
    export MYSQL_CONTAINER="$project-mysql" PGSQL_CONTAINER="$project-pgsql" SQLITE_CONTAINER="$project-sqlite"
    compose up -d --wait --wait-timeout 180 mysql pgsql sqlite ldap
    bash .devcontainer/scripts/import-test-data.sh
    if [[ ! -f $logs/images-ready ]]; then
        compose build app-mysql app-sqlite app-pgsql-api
        touch "$logs/images-ready"
    fi
    local fronts=(webserver apache caddy web-mysql-api web-pgsql-api web-sqlite-api)
    local targets=(mysql pgsql sqlite mysql-api pgsql-api sqlite-api)
    compose up -d --wait --wait-timeout 180 "${fronts[@]}" pdns-{mysql,pgsql,sqlite}{,-api}
    if (( ! api_only )); then
        integration
    fi
    # The API suite inspects fixtures using the database CLIs.
    for client in mysql psql sqlite3; do
        case "$client" in
            mysql) container=$MYSQL_CONTAINER ;;
            psql) container=$PGSQL_CONTAINER ;;
            sqlite3) container=$SQLITE_CONTAINER ;;
        esac
        printf '#!/bin/sh\nexec docker exec -i -e PGPASSWORD %s %s "$@"\n' "$container" "$client" >"$logs/$client"
        chmod +x "$logs/$client"
    done
    export PATH="$logs:$PATH"
    local pids=()
    for i in "${!targets[@]}"; do
        target=${targets[i]}
        address=$(compose port "${fronts[i]}" 80)
        [[ $address =~ ^127\.0\.0\.1:[0-9]+$ ]]
        export CONFIG_FILE="$logs/$target.env"
        # Override both hosts last, including when a developer customized the fixture file.
        {
            cat "tests/api/.env.api-test.$target"
            printf '\nAPI_BASE_URL=http://%s\nDB_HOST=localhost\n' "$address"
        } >"$CONFIG_FILE"
        (failed=0; run_suite "$target" bash tests/api/api-v2-test.sh; exit "$failed") &
        pids+=("$!")
    done
    for pid in "${pids[@]}"; do
        wait "$pid" || failed=1
    done
    exit "$failed"
)

for version in "${versions[@]}"; do
    echo "PowerDNS $version"
    started=$SECONDS
    set +e
    (set -e; run_version) >"$logs/$version-setup.log" 2>&1
    rc=$?
    set -e
    if (( rc != 0 )); then
        failed=1
        if ! grep -q "^$version .*FAIL" "$results"; then
            row "$version" setup - - - "$((SECONDS - started))" FAIL
        fi
        echo "Check $logs/$version-setup.log and suite logs" >&2
    fi
done
cat "$results"
exit "$failed"
