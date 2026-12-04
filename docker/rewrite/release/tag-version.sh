#!/usr/bin/env bash
# Maps a release tag to the release VERSION (see app/docs/release.md, "Publishing").
#
# Usage: tag-version.sh TAG   e.g. v1.2.3 or v1.2.3-rc.1 (the short tag name, not refs/tags/...)
# Prints VERSION (the tag without the leading v). Exit code 1 for any other tag format.
set -euo pipefail

[ $# -eq 1 ] || { echo "tag-version: FAIL: usage: tag-version.sh TAG" >&2; exit 1; }
# Same version format as build.sh and verify.sh, with a leading v.
if [[ ! $1 =~ ^v([0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?)$ ]]; then
    echo "tag-version: FAIL: tag '$1' is not vX.Y.Z[-suffix]" >&2
    exit 1
fi
echo "${BASH_REMATCH[1]}"
