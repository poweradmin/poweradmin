#!/usr/bin/env bash
# Exercise orchestration, failure reporting and cleanup without starting real containers.
set -euo pipefail
cd "$(dirname "$0")/../.."
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
export TMPDIR="$work" PATH="$work/bin:$PATH"
mkdir -p "$work"/{bin,vendor/bin,tests/api,.devcontainer/{scripts,conf}}
cp .devcontainer/scripts/test-backend-matrix.sh "$work/.devcontainer/scripts/"
cp .devcontainer/.env "$work/.devcontainer/"
cp .devcontainer/conf/settings-base.php "$work/.devcontainer/conf/"
cp tests/api/.env.api-test.* "$work/tests/api/"
cd "$work"
touch vendor/bin/phpunit .devcontainer/scripts/import-test-data.sh
printf '\nexport API_BASE_URL=https://example.invalid\nDB_HOST=other\n' >> tests/api/.env.api-test.mysql
cat >bin/docker <<'MOCK'
#!/usr/bin/env bash
case "$*" in
    *"config --format json") echo '{"services":{"app-mysql":{"image":"shared"},"app-mysql-api":{"image":"shared"},"app-pgsql-api":{"image":"test"}}}' ;;
    *" port "*) echo "${ADDRESS:-127.0.0.1:8080}" ;;
    *" down "*) echo "$PDNS_VERSION" >>"$TMPDIR/cleaned" ;;
    *" build app-mysql "*) echo images >>"$TMPDIR/builds" ;;
    build*) cat >/dev/null; echo runner >>"$TMPDIR/builds" ;;
    run*)
        case ${FAIL_SUITE:-} in
            integration) echo 'Tests: 740, Assertions: 4503, Errors: 2, Failures: 1.'; exit 1 ;;
            unexpected) echo 'PowerDNS API not available'; echo 'Tests: 740, Assertions: 4490, Skipped: 1.' ;;
            empty) exit 0 ;;
            *)
                echo '1) ZoneNameBackfillUpdateScriptIntegrationTest::testMissingDomainsTableIsSkippedWithoutError with data set "sqlite"'
                echo 'Tests: 740, Assertions: 4503, Skipped: 1.' ;;
        esac ;;
esac
MOCK
chmod +x bin/docker vendor/bin/phpunit
cat >tests/api/api-v2-test.sh <<'MOCK'
source "$CONFIG_FILE"
[[ $API_BASE_URL == http://127.0.0.1:8080 && $DB_HOST == localhost ]] || exit 1
echo 'Total Tests: 791'
echo -e '\033[0;31mFailed: 0\033[0m'
if [[ $CONFIG_FILE == *-api.env ]]; then
    echo '- SKIP: Atomic rollback is not available on the API backend'
    echo -e '\033[1;33mSkipped: 1\033[0m'
elif [[ ${FAIL_SUITE:-} == missing-client && $CONFIG_FILE == */mysql.env ]]; then
    echo '- SKIP: API key scope tests: database client or credentials not available to this runner'
    echo 'Skipped: 1'
else
    echo 'Skipped: 0'
fi
[[ $(basename "$CONFIG_FILE") != "${FAIL_SUITE:-}.env" ]]
MOCK
matrix=.devcontainer/scripts/test-backend-matrix.sh
logs() { awk 'NR == 1 {print $3}' summary; }
if "$matrix" 5.2 2>/dev/null; then exit 1; fi
"$matrix" --all >summary
[[ $(grep -c 'PASS$' summary) == 21 && $(wc -l <cleaned) == 3 ]]
[[ $(wc -l <builds) == 2 && ! -d $(logs) ]]
grep -Eq '^5[.]0 +integration +740 +0 +1 +[0-9]+ PASS$' summary
grep -Eq '^4[.]9 +mysql-api +791 +0 +1 +[0-9]+ PASS$' summary
for mode in integration unexpected empty missing-client pgsql-api; do
    if FAIL_SUITE="$mode" "$matrix" >summary 2>errors; then exit 1; fi
    case "$mode" in
        pgsql-api) suite=pgsql-api ;;
        missing-client) suite=mysql ;;
        *) suite=integration ;;
    esac
    grep -Eq "^5[.]1 +$suite .*FAIL$" summary
    if [[ $mode == integration ]]; then grep -Eq 'integration +740 +3 +0 ' summary; fi
    [[ $(grep -c 'PASS$' summary) == 6 && -d $(logs) ]]
done
"$matrix" --api-only --keep-logs 4.9 >summary
[[ $(grep -c 'PASS$' summary) == 6 && -d $(logs) ]]
jq -e '.services["app-mysql"].image as $image |
       ($image | startswith("pa-matrix-")) and $image == .services["app-mysql-api"].image and
       $image != .services["app-pgsql-api"].image' "$(logs)/4.9.json" >/dev/null
if ADDRESS=0.0.0.0:8080 "$matrix" --api-only >summary 2>errors; then exit 1; fi
grep -Eq '^5[.]1 +setup .*FAIL$' summary
[[ $(wc -l <cleaned) == 10 ]]
echo "Backend matrix checks passed"
