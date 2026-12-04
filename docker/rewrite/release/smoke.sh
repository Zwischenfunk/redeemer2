#!/usr/bin/env bash
# Release smoke test (see app/docs/release.md): verifies the archive, unpacks it and boots it in an
# isolated stack whose php-fpm and nginx serve the unpacked tree (read-only) under /wien/. Composer does not run.
# Checks the login page, a real login, a protected page and blocked internal paths, then tears the stack down.
#
# Usage: smoke.sh <dir>/redeemer-VERSION.tar.gz [WORK_DIR]   (default WORK_DIR: dist/smoke, replaced on each run)
# Env:   REWRITE               compose command with its own project (required, e.g. docker compose -p x -f compose.rewrite.yaml)
#        REWRITE_HTTP_PORT     host port of nginx (default 18480)
#        REWRITE_MAIL_UI_PORT  host port of the Mailpit UI (default 18481)
# Exit code 0: all checks passed. Any other code: a check failed (the stack is torn down in both cases).
set -euo pipefail

fail() {
    echo "smoke: FAIL: $*" >&2
    exit 1
}

[ $# -ge 1 ] && [ $# -le 2 ] || fail "usage: smoke.sh <dir>/redeemer-VERSION.tar.gz [WORK_DIR]"
[ -n "${REWRITE:-}" ] || fail "REWRITE must name the compose command of the smoke stack"
here=$(cd "$(dirname "$0")" && pwd)
archive=$1
work=${2:-dist/smoke}
top=$(basename "$archive" .tar.gz)
base="http://127.0.0.1:${REWRITE_HTTP_PORT:-18480}"

"$here/verify.sh" "$archive"

rm -rf "$work"
mkdir -p "$work"
work=$(cd "$work" && pwd)
tar -xzf "$archive" -C "$work"
export REWRITE_APP_DIR="$work/$top" REWRITE_APP_MOUNT=ro

teardown() {
    status=$?
    [ $status -eq 0 ] || $REWRITE logs --no-color --tail 50 php nginx >&2 || true
    $REWRITE --profile tools down --volumes --remove-orphans >/dev/null 2>&1 || true
    exit $status
}
trap teardown EXIT

$REWRITE build php
# Warm the prod cache from the unpacked tree into APP_CACHE_DIR, like rewrite-up clears it.
$REWRITE run --rm --no-deps tools php bin/console cache:clear --env=prod
$REWRITE up -d --wait nginx

[ "$($REWRITE exec -T php sed -n 's/^commit=//p' /srv/app/REVISION)" = "$(tar -xzOf "$archive" "$top/REVISION" | sed -n 's/^commit=//p')" ] \
    || fail "php-fpm does not serve the unpacked archive"

jar=$work/cookies.txt
headers=$work/headers.txt
# Prints the HTTP status of a request; extra curl options follow the path.
status() {
    local path=$1
    shift
    curl -sS --path-as-is -o "$work/body.html" -D "$headers" -w '%{http_code}' -b "$jar" -c "$jar" "$@" "$base$path"
}
expect() {
    local want=$1 label=$2 got
    shift 2
    got=$(status "$@")
    [ "$got" = "$want" ] || fail "$label: expected HTTP $want, got $got"
    echo "ok   $label ($got)"
}

expect 200 'login form under /wien/' /wien/
grep -q 'name="password"' "$work/body.html" || fail 'login form has no password field'
token=$(sed -n 's/.*name="CSRFtoken" value="\([^"]*\)".*/\1/p' "$work/body.html" | head -1)
[ -n "$token" ] || fail 'login form has no CSRFtoken'

expect 301 'login of the seed user' /wien/ --data-urlencode nickname=testuser \
    --data-urlencode password=rewrite-test-only --data-urlencode "CSRFtoken=$token"
grep -qi '^X-Login-OK: User=testuser; Id=3' "$headers" || fail 'login response has no X-Login-OK header for testuser'

expect 200 'protected start page' /wien/
grep -q 'Willkommen im Redeemer' "$work/body.html" || fail 'start page is not the member view'
expect 200 'protected profile page' '/wien/index.php?section=member&action=update'
grep -q 'testuser@example.test' "$work/body.html" || fail 'profile page does not show the member'
expect 200 'asset from the unpacked public/' /wien/assets/redeemer.css

for path in /wien/../config/services.yaml /config/services.yaml /wien/../REVISION /REVISION /composer.json \
    /wien/assets/../../config/services.yaml /wien/index.php/extra /vendor/autoload.php /wien/../src/Kernel.php; do
    expect 404 "blocked $path" "$path"
done

echo "smoke: OK $(basename "$archive")"
