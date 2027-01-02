#!/usr/bin/env bash
# Run the unit test suite on every supported PHP version (8.2, 8.3, 8.4, 8.5).
#
# Usage: .devcontainer/scripts/test-php-matrix.sh [version ...]
#        composer tests:matrix
#
# Local only. Uses the devcontainer images poweradmin-devcontainer-fpm:<version> and builds a
# missing one from .devcontainer/Dockerfile with the same tag the compose stack uses. The container mounts this
# checkout, so run `composer install` on the host first: the dev dependencies
# (phpunit and friends) must be present in ./vendor. Pass versions to run a subset.
# MATRIX_JOBS sets how many versions run at the same time (default 2).
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
versions=("$@")
if [ "${#versions[@]}" -eq 0 ]; then
    versions=(8.2 8.3 8.4 8.5)
fi

jobs="${MATRIX_JOBS:-2}"
if ! [[ "$jobs" =~ ^[1-9][0-9]?$ ]]; then
    echo "MATRIX_JOBS must be a number from 1 to 99, got: $jobs" >&2
    exit 2
fi

if [ ! -x "$root/vendor/bin/phpunit" ]; then
    echo "vendor/bin/phpunit not found: run 'composer install' first (dev dependencies required)." >&2
    exit 2
fi

# Last assignment wins, as in compose; quotes, CR and inline comments are dropped
env_value() {
    [ -f "$root/.devcontainer/.env" ] || return 0
    sed -n "s/^$1=//p" "$root/.devcontainer/.env" | tail -n 1 | tr -d "\r\"'" |
        sed 's/[[:space:]]*#.*$//; s/[[:space:]]*$//' || true
}
debian_version="${DEBIAN_VERSION:-$(env_value DEBIAN_VERSION)}"
debian_version="${debian_version:-bookworm}"
xdebug="${PHP_XDEBUG:-$(env_value PHP_XDEBUG)}"
xdebug="${xdebug:-0}"

log_dir="$(mktemp -d)"
failed=0

# Writes its result line to a file: a background job cannot set variables in this shell
run_version() {
    local version="$1" log="$log_dir/php-$1.log" status result
    if docker run --rm --user "$(id -u):$(id -g)" -v "$root:/app" -w /app \
        "poweradmin-devcontainer-fpm:${version}" php -d memory_limit=-1 vendor/bin/phpunit --testsuite unit --do-not-cache-result >"$log" 2>&1; then
        status="PASS"
    else
        status="FAIL"
    fi
    result="$(grep -E '^(OK|FAILURES!|ERRORS!|Tests:)' "$log" | tr '\n' ' ' || true)"
    [ -n "$result" ] || result="$(tail -n 3 "$log" | tr '\n' ' ')"
    echo "PHP ${version}: ${status} ${result}" | tee "$log_dir/result-${version}"
}

# Images are built one by one before any test starts
runnable=()
for version in "${versions[@]}"; do
    image="poweradmin-devcontainer-fpm:${version}"
    if ! docker image inspect "$image" >/dev/null 2>&1; then
        echo "Building ${image} (php:${version}-fpm-${debian_version})"
        if ! docker build -q --build-arg "VARIANT=${version}-fpm-${debian_version}" \
            --build-arg "XDEBUG=${xdebug}" -t "$image" \
            "$root/.devcontainer" >"$log_dir/build-${version}.log" 2>&1; then
            echo "PHP ${version}: FAIL image build failed, see $log_dir/build-${version}.log" | tee "$log_dir/result-${version}"
            continue
        fi
    fi
    runnable+=("$version")
done

# Batches rather than `wait -n`, which the bash 3.2 on macOS does not have
for ((i = 0; i < ${#runnable[@]}; i += jobs)); do
    batch=("${runnable[@]:i:jobs}")
    echo "=== PHP ${batch[*]} ==="
    for version in "${batch[@]}"; do
        run_version "$version" &
    done
    wait
done

echo
echo "=== Summary (logs in $log_dir) ==="
for version in "${versions[@]}"; do
    line="$(cat "$log_dir/result-${version}" 2>/dev/null || true)"
    echo "${line:-PHP ${version}: FAIL no result}"
    [[ "$line" == "PHP ${version}: PASS "* ]] || failed=1
done
exit "$failed"
