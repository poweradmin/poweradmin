#!/usr/bin/env bash
# Run against each supported store with two independent web servers and one application database.
set -euo pipefail

image=${1:?Usage: docker-session-smoke.sh IMAGE [redis:7-alpine|valkey/valkey:8-alpine]}
store=${2:-redis:7-alpine}
net="pa-session-$$"
tmp=$(mktemp -d)
jar="$tmp/cookies"
admin='Smoke-Test-12345!'
secret='Session-test&?=+%#'
key=$(openssl rand -hex 32)
api_key=$(openssl rand -hex 32)

log() {
    printf '[%s +%ss] %s\n' "${store%@*}" "$SECONDS" "$*" >&2
}

cleanup() {
    local rc=$?
    if (( rc != 0 )); then
        log "Failed with exit code $rc"
        # Full logs, request headers and response bodies may contain credentials.
        docker inspect --format '{{.Name}} status={{.State.Status}} exit={{.State.ExitCode}} oom={{.State.OOMKilled}}' \
            "$net-a" "$net-b" "$net-c" "$net-store" "$net-endpoint" >&2 2>/dev/null || true
    fi
    docker rm -fv "$net-a" "$net-b" "$net-c" "$net-store" >/dev/null 2>&1 || true
    docker rm -fv "$net-endpoint" >/dev/null 2>&1 || true
    docker volume rm "$net" "$net-config" >/dev/null 2>&1 || true
    docker network rm "$net" >/dev/null 2>&1 || true
    rm -rf "$tmp"
}
trap cleanup EXIT
trap 'log "Command failed at line $LINENO"' ERR

log "Checking startup validation"
docker network create "$net" >/dev/null
docker volume create "$net" >/dev/null
docker volume create "$net-config" >/dev/null
# Retrying on the same volumes must not reuse a broken configuration or a provisioned database.
if docker run --rm -v "$net:/db" -v "$net-config:/app/config" -e DB_TYPE=sqlite -e PA_CREATE_ADMIN=1 \
    -e PA_SESSION_STORAGE=redis -e PA_SESSION_REDIS_HOST=store -e PA_SESSION_REDIS_TLS=typo "$image" true >"$tmp/startup" 2>&1; then
    exit 1
fi
grep -q 'Invalid session.redis_tls' "$tmp/startup"
docker run --rm --entrypoint sh -v "$net:/db" -v "$net-config:/app/config" "$image" -ec 'test ! -e /app/config/settings.php && test ! -e /db/pdns.db'

openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=store -addext subjectAltName=DNS:store \
    -keyout "$tmp/server.key" -out "$tmp/server.crt" 2>/dev/null
printf '%s' "$secret" >"$tmp/password"
printf 'user default off\nuser web on >%s ~test:* +ttl +get +set +setex +expire +exists +del +eval +evalsha\n' "$secret" >"$tmp/users.acl"
printf 'user monitor on >%s +acl|setuser\n' "$secret" >>"$tmp/users.acl"
# These are short-lived test fixtures in a private directory.
chmod 644 "$tmp"/{server.key,server.crt,password,users.acl}
# Keep the DNS aliases alive when the store stops. Otherwise Docker forwards
# the missing name to the runner's DNS and a lookup can outlast the HTTP test.
docker run -d --name "$net-endpoint" --network "$net" --network-alias store --network-alias alias \
    --entrypoint sleep "$store" 1800 >/dev/null
docker run -d --name "$net-store" --network "container:$net-endpoint" \
    -v "$tmp/server.key:/tls/server.key:ro" -v "$tmp/server.crt:/tls/server.crt:ro" -v "$tmp/users.acl:/tls/users.acl:ro" \
    "$store" --port 0 --tls-port 6379 --tls-auth-clients no \
    --tls-cert-file /tls/server.crt --tls-key-file /tls/server.key --tls-ca-cert-file /tls/server.crt \
    --aclfile /tls/users.acl >/dev/null

# Only retry idempotent probes during startup or recovery. A published port can
# reset connections while the entrypoint is still checking the session store.
wait_for_http() {
    local replica=$1 base=$2 path=$3 status rc state
    local deadline=$((SECONDS + 60))
    log "Waiting for replica $replica $path"
    while (( SECONDS < deadline )); do
        rc=0
        status=$(curl -s --connect-timeout 2 --max-time 5 -o "$tmp/probe" -w '%{http_code}' "$base$path") || rc=$?
        if (( rc == 0 )) && [[ "$status" == 200 ]]; then
            if [[ "$path" == /ping ]] || grep -q '"session":"ok"' "$tmp/probe"; then
                log "Replica $replica $path ready"
                return 0
            fi
        fi
        state=$(docker inspect -f '{{.State.Status}}' "$net-$replica") || return 1
        log "Replica $replica $path not ready (curl=$rc HTTP=$status container=$state)"
        [[ "$state" == running ]] || return 1
        sleep 1
    done
    log "Timed out waiting for replica $replica $path"
    return 1
}

start() {
    local name="$net-$1" url
    local -a mounts=()
    if [[ "$1" == a ]]; then mounts=(-v "$net-config:/app/config"); fi
    docker run -d "${mounts[@]}" --name "$name" --network "$net" -p 127.0.0.1::80 -v "$net:/db" \
        -v "$PWD/tests/helpers/FakeConfiguration.php:/test-config.php:ro" -v "$tmp/server.crt:/ca.crt:ro" -v "$tmp/password:/run/secrets/password:ro" \
        -e DB_TYPE=sqlite -e DNS_HOSTMASTER=hostmaster.example.com -e DNS_NS1=ns1.example.com -e DNS_NS2=ns2.example.com \
        -e PA_CREATE_ADMIN=1 -e "PA_ADMIN_PASSWORD=$admin" -e PA_API_ENABLED=true -e PA_MFA_ENABLED=true \
        -e PA_HEALTH_ENABLED=true -e PA_HEALTH_PING_ENABLED=true -e "PA_SESSION_KEY=${2:-$key}" \
        -e PA_SESSION_STORAGE=redis -e PA_SESSION_TIMEOUT=480 -e PA_SESSION_MAX_LIFETIME=900 -e PA_SESSION_REDIS_HOST=store -e PA_SESSION_REDIS_PREFIX=test: \
        -e PA_SESSION_REDIS_USERNAME=web -e PA_SESSION_REDIS_PASSWORD__FILE=/run/secrets/password \
        -e PA_SESSION_REDIS_TLS=true -e PA_SESSION_REDIS_CA=/ca.crt "$image" >/dev/null || return 1
    url="http://$(docker port "$name" 80/tcp)" || return 1
    wait_for_http "$1" "$url" /api/health || return 1
    echo "$url"
}

request() {
    local expected=$1 status rc
    shift
    rc=0
    status=$(curl --max-time 10 -sS -b "$jar" -c "$jar" -o "$tmp/body" -w '%{http_code}' "$@") || rc=$?
    if (( rc != 0 )); then
        log "Request to $1 failed (curl=$rc, expected HTTP $expected)"
        return "$rc"
    fi
    if [[ "$status" != "$expected" ]]; then
        log "Expected $expected from $1, got $status"
        exit 1
    fi
}

token() {
    sed -n "s/.*name=\"$1\" value=\"\([^\"]*\)\".*/\1/p" "$tmp/body" | head -1
}

worker() {
    timeout 10 docker exec -i -u www-data -e "MODE=$2" -e "SID=${3:-}" "$net-$1" php <.github/scripts/session-request.php
}

wait_for_file() {
    for _ in {1..30}; do
        if docker exec "$net-a" test -e "$1"; then return 0; fi
        sleep 0.05
    done
    return 1
}

cli=redis-cli
if [[ "$store" == *valkey* ]]; then cli=valkey-cli; fi
command_on_store() {
    docker exec "$net-store" "$cli" --tls --cacert /tls/server.crt -h store --user web --no-auth-warning -a "$secret" "$@"
}

set_acl_permission() {
    docker exec "$net-store" "$cli" --tls --cacert /tls/server.crt -h store --user monitor --no-auth-warning -a "$secret" acl setuser web "$1" | grep -qx OK
}

a=$(start a)
b=$(start b)
log "Checking denied writes and deletes"
set_acl_permission -setex
request 503 "$a/login"
if grep -q PHPSESSID "$jar"; then exit 1; fi
request 503 "$b/api/health"
set_acl_permission +setex
set_acl_permission -del
request 503 "$b/api/health"
set_acl_permission +del
request 200 "$b/api/health"

# These CLI requests use the same credentials and INI as the HTTP workers.
log "Checking TLS, credentials, key isolation and locking"
for mode in untrusted wrong-name unauthorized; do
    if worker b "$mode" >"$tmp/error" 2>&1; then exit 1; fi
    grep -qx 'Redis session operation failed.' "$tmp/error"
done
sid=$(worker a start | cut -d' ' -f1)
test -n "$sid"
isolated=$(worker b isolated "$sid")
[[ "$isolated" != "$sid "* && "$isolated" == *" 1" ]]
worker a hold "$sid" >"$tmp/first" &
pid=$!
wait_for_file /tmp/holding
second=$(worker b update "$sid")
wait "$pid"
test "$(cat "$tmp/first")" = "$sid 2"
test "$second" = "$sid 3"

ttl=$(command_on_store ttl "test:$sid")
(( ttl > 740 && ttl <= 780 ))
command_on_store set "test:${sid}_LOCK" busy EX 15 >/dev/null
if worker b update "$sid" >"$tmp/error" 2>&1; then exit 1; fi
grep -qx 'Redis session operation failed.' "$tmp/error"
command_on_store del "test:${sid}_LOCK" >/dev/null
# A failed SET must surface even when PHP reports success from session_write_close().
worker a lose-lock "$sid" >"$tmp/error" 2>&1 &
pid=$!
wait_for_file /tmp/writing
command_on_store del "test:${sid}_LOCK" >/dev/null
docker exec "$net-a" touch /tmp/release
if wait "$pid"; then exit 1; fi
grep -qx 'Redis session operation failed.' "$tmp/error"
test "$(worker b update "$sid")" = "$sid 4"
# Kill only the disposable worker and shorten its abandoned lock after checking the real expiry.
worker a crash "$sid" >"$tmp/crash" 2>&1 &
pid=$!
wait_for_file /tmp/worker-pid
docker exec -u www-data "$net-a" sh -ec 'kill -KILL "$(cat /tmp/worker-pid)"'
if wait "$pid"; then exit 1; fi
ttl=$(command_on_store ttl "test:${sid}_LOCK")
(( ttl > 50 ))
command_on_store expire "test:${sid}_LOCK" 1 >/dev/null
sleep 2
test "$(worker b update "$sid")" = "$sid 5"
command_on_store expire "test:$sid" 0 >/dev/null
fresh=$(worker b update "$sid")
[[ "$fresh" != "$sid "* && "$fresh" == *" 1" ]]

# Backdate only the application timestamps, leaving the store TTL intact.
log "Checking expiration and mismatched application keys"
c=$(start c "$(openssl rand -hex 32)")
for mode in idle absolute wrong-key; do
    : >"$jar"
    request 200 "$a/login"
    request 302 "$a/login" -d username=admin --data-urlencode "password=$admin" --data-urlencode "_token=$(token _token)" -d authenticate=1
    request 200 "$b/zones/add/master"
    if [[ "$mode" == wrong-key ]]; then
        request 302 "$c/zones/add/master"
    else
        worker a "$mode" "$(awk '/PHPSESSID/{print $NF}' "$jar")"
        request 302 "$b/zones/add/master"
    fi
done
: >"$jar"
log "Checking cross-replica MFA and CSRF"
totp=$(docker exec "$net-a" php -r 'require "vendor/autoload.php"; echo (new PragmaRX\Google2FA\Google2FA())->generateSecretKey(32);')
docker exec "$net-a" sqlite3 /db/pdns.db "INSERT INTO user_mfa (user_id,enabled,secret) VALUES (1,1,'$totp');
    INSERT INTO api_keys (name,secret_key,created_by) VALUES ('smoke','$api_key',1);"

request 200 "$a/login"
old_id=$(awk '/PHPSESSID/{print $NF}' "$jar")
test -n "$old_id"
request 302 "$a/login" -d username=admin --data-urlencode "password=$admin" --data-urlencode "_token=$(token _token)" -d authenticate=1
request 200 "$b/mfa/verify"
code=$(docker exec "$net-b" php -r 'require "vendor/autoload.php"; echo (new PragmaRX\Google2FA\Google2FA())->getCurrentOtp($argv[1]);' "$totp")
request 302 "$b/mfa/verify" -d username=admin --data-urlencode "mfa_token=$(token mfa_token)" -d "mfa_code=$code" -d verify_mfa=1
new_id=$(awk '/PHPSESSID/{print $NF}' "$jar")
[[ -n "$new_id" && "$old_id" != "$new_id" ]]
request 200 "$a/zones/add/master"
csrf=$(token _token)
test -n "$csrf"
docker stop "$net-a" >/dev/null
request 302 "$b/zones/add/master" --data-urlencode "_token=$csrf" -d 'domain=shared.example&dom_type=MASTER&owner=1&zone_template=none&submit=1'
test "$(docker exec "$net-b" sqlite3 /db/pdns.db "SELECT count(*) FROM domains WHERE name='shared.example'")" = 1

log "Restarting replica b with the session store offline"
docker stop "$net-store" >/dev/null
cp "$jar" "$tmp/active"
# An unavailable store during boot still allows authenticated API requests.
docker restart "$net-b" >/dev/null
b="http://$(docker port "$net-b" 80/tcp)"
wait_for_http b "$b" /ping
request 503 "$b/api/health"
request 200 "$b/ping"
request 200 "$b/api/v2/zones" -H "X-API-Key: $api_key"
request 503 "$b/"
cmp "$jar" "$tmp/active"
log "Restoring the session store"
docker start "$net-store" >/dev/null
wait_for_http b "$b" /api/health
request 200 "$b/zones/add/master"
request 302 "$b/logout"
log "Checking logout after restarting replica a"
docker start "$net-a" >/dev/null
a="http://$(docker port "$net-a" 80/tcp)"
wait_for_http a "$a" /ping
cp "$tmp/active" "$jar"
request 302 "$a/zones/add/master"
docker logs "$net-a" >"$tmp/log" 2>&1
docker logs "$net-b" >>"$tmp/log" 2>&1
if grep -Fq 'Session-test' "$tmp/log"; then
    echo "Session password leaked to container logs" >&2
    exit 1
fi
echo "$store session smoke test passed"
