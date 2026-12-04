#!/usr/bin/env bash
# Verifies a release archive before anybody unpacks or publishes it (see app/docs/release.md).
#
# Usage: verify.sh <dir>/redeemer-VERSION.tar.gz [EXPECTED_COMMIT_SHA]
#
# Checks: the SHA-256 file next to the archive, the top-level directory, the required runtime files,
# the identity file REVISION (version, 40-hex commit, optional expected commit) and the absence of
# development and local content. Exit code 0 means the archive is acceptable, 1 means it is not.
# When EXPECTED_COMMIT_SHA is given, it must be a full 40-hex SHA: an empty value (e.g. from a failed
# `git rev-parse` in the caller) fails instead of skipping the commit check.
set -euo pipefail
# shellcheck source=docker/rewrite/release/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

fail() {
    echo "verify: FAIL: $*" >&2
    exit 1
}

[ $# -ge 1 ] && [ $# -le 2 ] || fail "usage: verify.sh <dir>/redeemer-VERSION.tar.gz [EXPECTED_COMMIT_SHA]"
archive=$1
expected_commit=${2-}
if [ $# -eq 2 ] && [[ ! $expected_commit =~ ^[0-9a-f]{40}$ ]]; then
    fail "EXPECTED_COMMIT_SHA '$expected_commit' is not a full 40-hex SHA"
fi
name=$(basename "$archive")
dir=$(dirname "$archive")

[[ $name =~ ^redeemer-($RELEASE_VERSION_RE)\.tar\.gz$ ]] || fail "unexpected archive name: $name"
version=${BASH_REMATCH[1]}
top="redeemer-$version"
[ -f "$archive" ] || fail "archive not found: $archive"
[ -f "$archive.sha256" ] || fail "checksum file not found: $archive.sha256"

# The checksum file must name exactly this archive (sha256sum format, relative file name).
# shellcheck disable=SC2015 # fail exits, so A && B || fail is safe
[ "$(wc -l < "$archive.sha256")" -eq 1 ] && grep -Eqx "[0-9a-f]{64}  ${name//./\\.}" "$archive.sha256" \
    || fail "checksum file is not exactly one line '<sha256>  $name'"
(cd "$dir" && sha256sum --check --strict --quiet "$name.sha256") || fail "checksum mismatch"

entries=$(tar -tzf "$archive") || fail "archive is not a readable tar.gz"

# Every entry lives below the single top-level directory; no absolute paths, no parent references, no links.
outside=$(grep -Ev "^$top(/|$)" <<<"$entries" || true)
[ -z "$outside" ] || fail "entries outside $top/: $(printf '%s' "$outside" | head -5 | tr '\n' ' ')"
if grep -Eq '(^|/)\.\.(/|$)' <<<"$entries"; then fail "entry with a '..' path segment"; fi
links=$(grep -E "^[lh]" <<<"$(tar -tvzf "$archive")" || true)
[ -z "$links" ] || fail "archive contains links: $(printf '%s' "$links" | head -3)"

for required in REVISION LICENSE composer.json composer.lock bin/console public/index.php src/Kernel.php \
    config/bundles.php templates vendor/autoload.php vendor/autoload_runtime.php vendor/composer/installed.json; do
    grep -Eqx "$top/$required/?" <<<"$entries" || fail "missing $required"
done

# Paths that must never ship: tests, fixtures, QA tools and their config, docs, container/CI setup,
# local settings and secrets, caches, editor folders, and the development packages of composer.json.
forbidden='^[^/]+/(tests|fixtures|docs|docker|var|node_modules)/'
forbidden+='|(^|/)\.(github|git|idea|vscode|phpunit\.cache)(/|$)'
forbidden+='|(^|/)\.env[^/]*$'
forbidden+='|phpunit|phpstan|(^|/)compose[^/]*\.ya?ml$|(^|/)Makefile$'
forbidden+='|^[^/]+/config/services_test\.yaml$'
forbidden+='|^[^/]+/vendor/(phpunit|phpstan|sebastian|phar-io|theseer|myclabs)/'
forbidden+='|^[^/]+/vendor/symfony/http-client/'
forbidden+='|\.(pem|key|p12|sql|ldif|dump)$'
hits=$(grep -E "$forbidden" <<<"$entries" || true)
[ -z "$hits" ] || fail "forbidden content: $(printf '%s' "$hits" | head -10 | tr '\n' ' ')"

# Composer must have installed without development packages.
installed=$(tar -xzOf "$archive" "$top/vendor/composer/installed.json")
grep -Eq '"dev": *false' <<<"$installed" || fail "vendor/ was installed with development packages"
grep -Eq '"dev-package-names": *\[\]' <<<"$installed" || fail "vendor/ lists development packages"

# Identity file: key=value lines with the exact version and the full commit SHA.
revision=$(tar -xzOf "$archive" "$top/REVISION")
field() { sed -n "s/^$1=//p" <<<"$revision"; }
[ "$(field version)" = "$version" ] || fail "REVISION version '$(field version)' does not match $version"
commit=$(field commit)
[[ $commit =~ ^[0-9a-f]{40}$ ]] || fail "REVISION commit '$commit' is not a full 40-hex SHA"
if [ -n "$expected_commit" ] && [ "$commit" != "$expected_commit" ]; then
    fail "REVISION commit $commit is not the expected commit $expected_commit"
fi

echo "verify: OK $name version=$version commit=$commit entries=$(wc -l <<<"$entries")"
