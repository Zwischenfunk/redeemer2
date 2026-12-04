#!/usr/bin/env bash
# Deployment demo (see app/docs/deployment.md, "Demonstration"): installs two real release archives with the operator
# installer on a simulated target server (docker/rewrite/deploy/compose.demo.yaml: PHP-FPM + nginx with the
# production snippet, PostgreSQL, OpenLDAP, Mailpit of the isolated test stack) and checks the HTTP result after
# each step: install, corrupt archive, missing rights, switch while serving, re-install, rollback.
#
# Usage: demo.sh <dir>/redeemer-A.tar.gz <dir>/redeemer-B.tar.gz [WORK_DIR]   (default WORK_DIR: dist/deploy-demo)
# Env:   DEPLOY_DEMO            compose command with its own project (required)
#        DEPLOY_DEMO_HTTP_PORT  host port of nginx (default 18484)
# Exit code 0: all checks passed. The stack is torn down in every case.
set -euo pipefail

fail() {
    echo "demo: FAIL: $*" >&2
    exit 1
}

[ $# -ge 2 ] && [ $# -le 3 ] || fail "usage: demo.sh <dir>/redeemer-A.tar.gz <dir>/redeemer-B.tar.gz [WORK_DIR]"
[ -n "${DEPLOY_DEMO:-}" ] || fail "DEPLOY_DEMO must name the compose command of the demo stack"
here=$(cd "$(dirname "$0")" && pwd)
archive_a=$1
archive_b=$2
work=${3:-dist/deploy-demo}
base="http://127.0.0.1:${DEPLOY_DEMO_HTTP_PORT:-18484}"

step() { echo; echo "== $*"; }
ok() { echo "ok   $*"; }

# The demo installs exactly the download packages: both must pass the release verification first.
"$here/../release/verify.sh" "$archive_a"
"$here/../release/verify.sh" "$archive_b"
revision() { tar -xzOf "$1" "$(basename "$1" .tar.gz)/REVISION" | sed -n "s/^$2=//p"; }
release_a=$(revision "$archive_a" version)-$(revision "$archive_a" commit | cut -c1-12)
release_b=$(revision "$archive_b" version)-$(revision "$archive_b" commit | cut -c1-12)
[ "$release_a" != "$release_b" ] || fail "A and B must be different releases"

rm -rf "$work"
mkdir -p "$work/downloads/corrupt"
work=$(cd "$work" && pwd)
dl=$work/downloads
cp "$archive_a" "$archive_a.sha256" "$archive_b" "$archive_b.sha256" "$dl/"
export DEPLOY_DEMO_DOWNLOADS=$dl

teardown() {
    status=$?
    [ $status -eq 0 ] || $DEPLOY_DEMO logs --no-color --tail 40 server web >&2 || true
    $DEPLOY_DEMO --profile tools down --volumes --remove-orphans >/dev/null 2>&1 || true
    exit $status
}
trap teardown EXIT

$DEPLOY_DEMO build php
$DEPLOY_DEMO up -d --wait db ldap mail
$DEPLOY_DEMO up -d server web

# Runs redeemer-deploy on the server as root (as an operator does with sudo); the demo FPM runs as www-data
# and PHP-FPM is PID 1 of the container, so USR2 is its graceful reload.
deploy() {
    $DEPLOY_DEMO exec -T -e REDEEMER_RUNTIME_USER=www-data -e REDEEMER_RELOAD='kill -USR2 1' server redeemer-deploy "$@"
}
on_server() { $DEPLOY_DEMO exec -T server "$@"; }

jar=$work/cookies.txt
headers=$work/headers.txt
body=$work/body.html
# Prints the HTTP status of a request; extra curl options follow the path.
http() {
    local path=$1
    shift
    curl -sS --path-as-is -o "$body" -D "$headers" -w '%{http_code}' -b "$jar" -c "$jar" "$@" "$base$path"
}
expect() {
    local want=$1 label=$2 got
    shift 2
    got=$(http "$@") || got=000
    [ "$got" = "$want" ] || fail "$label: expected HTTP $want, got $got"
    ok "$label (HTTP $got)"
}
# Fails unless the last response was served from releases/$1.
served_by() {
    local root
    root=$(sed -n 's/^X-Demo-Release-Root: *\([^[:space:]]*\).*/\1/Ip' "$headers")
    [ "$root" = "/srv/redeemer/releases/$1/public" ] || fail "served by '$root', expected release $1"
    ok "served by release $1"
}
active() {
    local got
    got=$(on_server readlink /srv/redeemer/current)
    [ "$got" = "releases/$1" ] || fail "current is '$got', expected releases/$1"
    ok "current -> releases/$1"
}
releases() { on_server sh -c 'ls -A /srv/redeemer/releases | tr "\n" " "'; }
# Logs in the seed user with a fresh session.
login() {
    rm -f "$jar"
    expect 200 'login form under /wien/' /wien/
    grep -q 'name="password"' "$body" || fail 'login form has no password field'
    local token
    token=$(sed -n 's/.*name="CSRFtoken" value="\([^"]*\)".*/\1/p' "$body" | head -1)
    [ -n "$token" ] || fail 'login form has no CSRFtoken'
    expect 301 'login of the seed user testuser' /wien/ --data-urlencode nickname=testuser \
        --data-urlencode password=rewrite-test-only --data-urlencode "CSRFtoken=$token"
    grep -qi '^X-Login-OK: User=testuser; Id=3' "$headers" || fail 'no X-Login-OK header for testuser'
    ok 'X-Login-OK: User=testuser; Id=3'
}
# Core read page with the current session.
read_page() {
    expect 200 "core read page (profile) $1" '/wien/index.php?section=member&action=update'
    grep -q 'testuser@example.test' "$body" || fail 'profile page does not show the member'
    # The role groups come from the single-quoted JSON value USER_ROLES of the external configuration.
    grep -q 'Mitgliedschaft' "$body" || fail 'profile page does not show the role group of USER_ROLES'
}
# $1 label, $2 expected text in the installer output, rest: redeemer-deploy arguments. Expects a refusal.
refused() {
    local label=$1 want=$2
    shift 2
    if deploy "$@" > "$work/out" 2>&1; then cat "$work/out"; fail "$label: the installer did not refuse"; fi
    grep -q "$want" "$work/out" || { cat "$work/out"; fail "$label: refusal without '$want'"; }
    ok "$label refused: $(grep -m1 'FAIL' "$work/out" | sed 's/^redeemer-deploy: //')"
}

step "One-time setup (simulated): base dir with releases/, runtime dirs owned by the PHP-FPM user"
on_server mkdir -p /srv/redeemer/releases
on_server ls -ld /srv/redeemer /srv/redeemer/releases /var/lib/redeemer/sessions

step "1. Install release A ($release_a) from the download package"
deploy install "/downloads/$(basename "$archive_a")" "$(revision "$archive_a" commit)"
active "$release_a"
login
served_by "$release_a"
read_page "on A"
served_by "$release_a"
expect 200 'asset of the active release' /wien/assets/redeemer.css
for path in /wien/../REVISION /REVISION /composer.json /vendor/autoload.php /wien/index.php/extra; do
    expect 404 "blocked $path" "$path"
done
before=$(releases)

step "2. Corrupt download of release B (one byte appended, original .sha256)"
cp "$archive_b" "$archive_b.sha256" "$dl/corrupt/"
printf 'x' >> "$dl/corrupt/$(basename "$archive_b")"
refused 'corrupt archive' 'checksum mismatch' install "/downloads/corrupt/$(basename "$archive_b")"
active "$release_a"
[ "$(releases)" = "$before" ] || fail "releases changed: $(releases)"
ok "releases unchanged: $before"
read_page "still on A"
served_by "$release_a"

step "3. Missing rights by mistake"
mode=$(on_server stat -c '%U:%G %a' /var/lib/redeemer/sessions)
on_server sh -c 'chown root:root /var/lib/redeemer/sessions && chmod 755 /var/lib/redeemer/sessions'
refused 'session dir not writable for PHP-FPM' 'PHP-FPM user cannot write to /var/lib/redeemer/sessions' install "/downloads/$(basename "$archive_b")"
on_server sh -c "chown ${mode% *} /var/lib/redeemer/sessions && chmod ${mode#* } /var/lib/redeemer/sessions"
if $DEPLOY_DEMO exec -T -u www-data -e REDEEMER_RUNTIME_USER=www-data server redeemer-deploy install \
    "/downloads/$(basename "$archive_b")" > "$work/out" 2>&1; then
    cat "$work/out"; fail 'install without sudo was not refused'
fi
grep -q 'no write permission' "$work/out" || { cat "$work/out"; fail 'install without sudo: wrong reason'; }
ok "install without sudo refused: $(grep -m1 FAIL "$work/out" | sed 's/^redeemer-deploy: //')"
active "$release_a"
[ "$(releases)" = "$before" ] || fail "releases changed: $(releases)"
ok "releases unchanged: $before"
read_page "still on A"
served_by "$release_a"

step "4. Install release B ($release_b) while A serves requests"
# Anonymous requests run in a loop during the whole install; every one must succeed.
(
    while [ ! -e "$work/stop" ]; do
        curl -sS -o /dev/null -D - -w 'status=%{http_code}\n' "$base/wien/" 2>&1 \
            | sed -n 's/^X-Demo-Release-Root: *\([^[:space:]]*\).*/root=\1/Ip; /^status=/p'
        sleep 0.05
    done
) > "$work/load" &
loader=$!
sleep 1
deploy install "/downloads/$(basename "$archive_b")" "$(revision "$archive_b" commit)"
sleep 1
touch "$work/stop"
wait "$loader"
total=$(grep -c '^status=' "$work/load")
good=$(grep -c '^status=200$' "$work/load" || true)
[ "$total" -gt 0 ] && [ "$good" = "$total" ] || fail "requests during the switch: $good of $total gave 200"
ok "requests during the switch: $good of $total gave HTTP 200"
grep -q "^root=/srv/redeemer/releases/$release_a/public" "$work/load" || fail 'no request was served by A during the install'
grep -q "^root=/srv/redeemer/releases/$release_b/public" "$work/load" || fail 'no request was served by B after the switch'
ok "requests before the switch served by A, after it by B"
active "$release_b"
read_page "on B with the session from A"
served_by "$release_b"
[ "$(on_server readlink /srv/redeemer/previous)" = "releases/$release_a" ] || fail 'previous does not point to A'
ok "previous -> releases/$release_a"

step "5. Re-install of the active release B"
deploy install "/downloads/$(basename "$archive_b")" | tee "$work/out"
grep -q 'is already active; nothing to do' "$work/out" || fail 're-install was not a no-op'
active "$release_b"
read_page "still on B"

step "6. Rollback to the previous release A"
deploy rollback
active "$release_a"
read_page "on A after the rollback"
served_by "$release_a"
login
served_by "$release_a"
deploy status
# CLI and cron jobs run through the installer with the external configuration of the server.
deploy console about > "$work/out"
grep -Eq 'Environment +prod' "$work/out" || { cat "$work/out"; fail 'console about does not run in prod'; }
deploy console debug:container --parameter=kernel.project_dir > "$work/out"
grep -q "/srv/redeemer/releases/$release_a\b" "$work/out" || { cat "$work/out"; fail 'console does not run the active release'; }
ok "console runs bin/console of the active release in prod"

step "7. Named rollback to B and back with an install of A (re-uses the unpacked tree)"
deploy rollback "$release_b"
active "$release_b"
expect 200 'login form on B' /wien/
served_by "$release_b"
deploy install "/downloads/$(basename "$archive_a")"
active "$release_a"
expect 200 'login form on A' /wien/
served_by "$release_a"

echo
echo "demo: OK ($release_a, $release_b)"
