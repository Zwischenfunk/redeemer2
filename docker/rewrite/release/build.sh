#!/usr/bin/env bash
# Builds the release archive redeemer-VERSION.tar.gz and its .sha256 file from exactly one commit
# (see app/docs/release.md). The working tree is never read: sources come from `git archive`.
#
# Usage: build.sh VERSION [COMMIT] [OUT_DIR]   (defaults: COMMIT=HEAD, OUT_DIR=dist)
# Env:   REWRITE  compose command whose `composer` service installs vendor/
#                 (default: docker compose -p redeemer-rewrite -f compose.rewrite.yaml)
#        CA_CERT_FILE  optional PEM file with the CA of a TLS-inspecting proxy, used for the downloads
#        COMPOSER_AUTH optional Composer auth JSON (e.g. a read-only GitHub token against download rate limits)
set -euo pipefail
# shellcheck source=docker/rewrite/release/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

fail() {
    echo "build: FAIL: $*" >&2
    exit 1
}

[ $# -ge 1 ] && [ $# -le 3 ] || fail "usage: build.sh VERSION [COMMIT] [OUT_DIR]"
version=$1
out=${3:-dist}
rewrite=${REWRITE:-docker compose -p redeemer-rewrite -f compose.rewrite.yaml}
# The composer container writes vendor/ as the calling user (as the Makefile does).
export REWRITE_UID=${REWRITE_UID:-$(id -u)} REWRITE_GID=${REWRITE_GID:-$(id -g)}
[[ $version =~ ^$RELEASE_VERSION_RE$ ]] || fail "VERSION '$version' is not x.y.z[-suffix]"
commit=$(git rev-parse --verify --quiet "${2:-HEAD}^{commit}") || fail "unknown commit '${2:-HEAD}'"
commit_time=$(git show -s --format=%ct "$commit")

# Fixed allowlist of runtime paths below app/ (everything else, e.g. tests/, docs/, phpunit/phpstan config, stays out).
app_paths=(bin/console composer.json composer.lock config public src templates)
app_excludes=(':(exclude)config/services_test.yaml')

top=redeemer-$version
archive=$top.tar.gz
mkdir -p "$out"
out=$(cd "$out" && pwd)
stage=$out/.build-$version
rm -rf "${stage:?}" "${out:?}/$archive" "$out/$archive.sha256"
mkdir -p "$stage/$top"
trap 'rm -rf "$stage"' EXIT

git archive --format=tar "$commit:app" -- "${app_paths[@]}" "${app_excludes[@]}" | tar -x -C "$stage/$top"
git archive --format=tar "$commit" -- LICENSE | tar -x -C "$stage/$top"

# Optional extra CA for a TLS-inspecting proxy (CA_CERT_FILE on the host); not needed in GitHub Actions.
run_args=()
if [ -n "${CA_CERT_FILE:-}" ]; then
    run_args=(-v "$CA_CERT_FILE:/etc/redeemer-build-ca.pem:ro" -e SSL_CERT_FILE=/etc/redeemer-build-ca.pem)
fi
# Composer reads the auth JSON from the environment; it never gets into the archive.
if [ -n "${COMPOSER_AUTH:-}" ]; then
    export COMPOSER_AUTH
    run_args+=(-e COMPOSER_AUTH)
fi

# Production vendor/ from the lock file only; no scripts, so nothing from the tree runs during the build.
$rewrite run --rm --no-deps "${run_args[@]}" -v "$stage/$top:/build" -w /build composer \
    composer install --no-dev --no-interaction --no-progress --prefer-dist --classmap-authoritative --no-scripts
composer_version=$($rewrite run --rm --no-deps composer composer --version --no-ansi 2>/dev/null | sed -n 's/^Composer version \([^ ]*\).*/\1/p')

# Some dist packages ship their own test suite, CI and VCS files; they are not runtime code.
find "$stage/$top/vendor" -mindepth 3 -maxdepth 3 \
    \( -type d \( -name tests -o -name .github \) -o -type f \( -name '.git*' -o -name .editorconfig \) \) \
    -prune -exec rm -rf {} +
if grep -rqE "/(tests|\.github)/" "$stage/$top/vendor/composer/autoload_"*.php; then
    fail "the autoloader references a pruned vendor test path"
fi

# Identity file: no build time, so equal inputs give equal bytes.
cat > "$stage/$top/REVISION" <<EOF
version=$version
commit=$commit
commit_time=$(date -u -d "@$commit_time" +%Y-%m-%dT%H:%M:%SZ)
composer=$composer_version
php_requirement=$(sed -n 's/^ *"php": *"\([^"]*\)".*/\1/p' "$stage/$top/composer.json" | head -1)
EOF

# Reproducible tar: sorted names, commit time as mtime, numeric owner 0, normalised modes, gzip without name/time.
tar -C "$stage" --sort=name --format=gnu --mtime="@$commit_time" --owner=0 --group=0 --numeric-owner \
    --mode='u+rwX,go+rX,go-w' -cf - "$top" | gzip -9 -n > "$out/$archive"
(cd "$out" && sha256sum "$archive" > "$archive.sha256")

echo "build: $out/$archive commit=$commit"
cat "$out/$archive.sha256"
