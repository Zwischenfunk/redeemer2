#!/usr/bin/env bash
# Self-test of verify.sh with small synthetic archives: a clean archive must pass and every
# known kind of forbidden or broken content must fail. Needs no Docker and no network.
#
# Usage: verify-selftest.sh [WORK_DIR]   (default: dist/verify-selftest, deleted at the end)
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
work=${1:-dist/verify-selftest}
version=0.0.0-selftest
top=redeemer-$version
sha=0123456789abcdef0123456789abcdef01234567
failures=0

rm -rf "$work"
mkdir -p "$work"
trap 'rm -rf "$work"' EXIT

# Writes a minimal archive that has every required file; $1 is a shell snippet run inside the tree to mutate it.
make_archive() {
    local tree=$work/tree
    rm -rf "$tree" "$work/$top.tar.gz" "$work/$top.tar.gz.sha256"
    mkdir -p "$tree/$top"/{bin,config,public,src,templates,vendor/composer}
    (
        cd "$tree/$top"
        printf 'version=%s\ncommit=%s\n' "$version" "$sha" > REVISION
        touch LICENSE composer.json composer.lock bin/console public/index.php src/Kernel.php config/bundles.php \
            templates/base.html.twig vendor/autoload.php vendor/autoload_runtime.php
        printf '{"packages": [], "dev": false, "dev-package-names": []}\n' > vendor/composer/installed.json
        eval "$1"
    )
    tar -C "$tree" -czf "$work/$top.tar.gz" "$top"
    (cd "$work" && sha256sum "$top.tar.gz" > "$top.tar.gz.sha256")
}

# $1 expected result (pass|fail), $2 label, $3 mutation snippet, $4 optional expected commit.
check() {
    make_archive "$3"
    if "$here/verify.sh" "$work/$top.tar.gz" ${4:+"$4"} >/dev/null 2>"$work/err"; then actual=pass; else actual=fail; fi
    if [ "$actual" = "$1" ]; then
        echo "ok   $2"
    else
        echo "FAIL $2: expected $1, got $actual $(cat "$work/err")"
        failures=$((failures + 1))
    fi
}

check pass 'clean archive' ':'
check pass 'clean archive with expected commit' ':' "$sha"
check fail 'other expected commit' ':' "${sha//0/f}"
check fail 'missing REVISION' 'rm REVISION'
check fail 'short commit' "printf 'version=$version\ncommit=0123456\n' > REVISION"
check fail 'wrong version' "printf 'version=9.9.9\ncommit=$sha\n' > REVISION"
check fail 'missing vendor' 'rm -r vendor'
check fail 'tests directory' 'mkdir tests && touch tests/AppTest.php'
check fail 'fixtures directory' 'mkdir fixtures && touch fixtures/seed.php'
check fail 'phpunit config' 'touch phpunit.xml.dist'
check fail 'phpstan config' 'touch phpstan.neon.dist'
check fail 'dotenv file' 'touch .env.local'
check fail 'dotenv in config' 'touch config/.env'
check fail 'docker directory' 'mkdir docker && touch docker/Dockerfile'
check fail 'github directory' 'mkdir -p .github/workflows && touch .github/workflows/ci.yml'
check fail 'test service config' 'touch config/services_test.yaml'
check fail 'phpunit package' 'mkdir -p vendor/phpunit/phpunit && touch vendor/phpunit/phpunit/x.php'
check fail 'http-client package' 'mkdir -p vendor/symfony/http-client && touch vendor/symfony/http-client/x.php'
check fail 'dev install' "printf '{\"dev\": true, \"dev-package-names\": []}' > vendor/composer/installed.json"
check fail 'dev package names' "printf '{\"dev\": false, \"dev-package-names\": [\"phpunit/phpunit\"]}' > vendor/composer/installed.json"
check fail 'private key' 'touch config/server.key'
check fail 'SQL dump' 'touch dump.sql'
check fail 'symlink' 'ln -s /etc/passwd public/passwd'
# Many entries: guards against SIGPIPE false negatives of `grep -q` with pipefail.
# shellcheck disable=SC2016 # the snippet runs later inside the archive tree
many='mkdir -p src/Big && for i in $(seq 1 3000); do : > "src/Big/File$i.php"; done'
check pass 'large archive' "$many"
check fail 'large archive without REVISION' "rm REVISION && $many"

# An explicitly given but empty expected commit (e.g. a failed `git rev-parse` in the caller) must not skip the check.
make_archive ':'
if "$here/verify.sh" "$work/$top.tar.gz" "" >/dev/null 2>&1; then echo "FAIL empty expected commit passed"; failures=$((failures + 1)); else echo "ok   empty expected commit"; fi

# Tampered bytes and a wrong top-level directory.
make_archive ':'
printf 'x' >> "$work/$top.tar.gz"
if "$here/verify.sh" "$work/$top.tar.gz" >/dev/null 2>&1; then echo "FAIL checksum mismatch passed"; failures=$((failures + 1)); else echo "ok   checksum mismatch"; fi
make_archive ':'
mv "$work/tree/$top" "$work/tree/other" && tar -C "$work/tree" -czf "$work/$top.tar.gz" other
(cd "$work" && sha256sum "$top.tar.gz" > "$top.tar.gz.sha256")
if "$here/verify.sh" "$work/$top.tar.gz" >/dev/null 2>&1; then echo "FAIL wrong top-level dir passed"; failures=$((failures + 1)); else echo "ok   wrong top-level dir"; fi

[ "$failures" -eq 0 ] || { echo "verify-selftest: $failures failure(s)" >&2; exit 1; }
echo "verify-selftest: OK"
