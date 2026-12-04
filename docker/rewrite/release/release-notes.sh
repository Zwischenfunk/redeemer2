#!/usr/bin/env bash
# Writes the GitHub release notes of a release to stdout (used by .github/workflows/rewrite-release.yml).
# The lists of excluded matrix rows and of open operator points come from the parity matrix, so the notes
# always show its current state: section 6 (rows PAR-EXCL-*) and the section 9 points with "Blocker: Ja".
#
# Usage: release-notes.sh VERSION COMMIT SHA256 RUN_URL [PARITAET_MD]   (default: app/docs/paritaet.md)
# Exit code 1 for a malformed argument or when the matrix gives no rows.
set -euo pipefail

fail() {
    echo "release-notes: FAIL: $*" >&2
    exit 1
}

[ $# -ge 4 ] && [ $# -le 5 ] || fail "usage: release-notes.sh VERSION COMMIT SHA256 RUN_URL [PARITAET_MD]"
version=$1 commit=$2 sha256=$3 run_url=$4
matrix=${5:-app/docs/paritaet.md}
[[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]] || fail "VERSION '$version' is not x.y.z[-suffix]"
[[ $commit =~ ^[0-9a-f]{40}$ ]] || fail "COMMIT '$commit' is not a full 40-hex SHA"
[[ $sha256 =~ ^[0-9a-f]{64}$ ]] || fail "SHA256 '$sha256' is not 64 hex digits"
[[ $run_url =~ ^https://[^[:space:]]+$ ]] || fail "RUN_URL '$run_url' is not an https URL"
[ -f "$matrix" ] || fail "parity matrix not found: $matrix"

# Prints "- **ID** TEXT" for the table rows of the section that starts with "## $1." and whose first cell
# matches $2; with $3 = 1 only rows whose last cell is "Ja" (blocker).
rows() {
    awk -F'|' -v section="## $1." -v id="$2" -v blockers="$3" -v mark="$4" '
        # trim removes the spaces around a table cell.
        function trim(s) { gsub(/^[ \t]+|[ \t]+$/, "", s); return s }
        index($0, "## ") == 1 { inside = (index($0, section) == 1) }
        inside && /^\|/ && trim($2) ~ id {
            if (blockers && trim($(NF - 1)) != "Ja") next
            printf "- **%s**%s %s\n", trim($2), mark, trim($3)
        }' "$matrix"
}

excluded=$(rows 6 '^PAR-EXCL-[0-9]+$' 0 '')
open=$(rows 9 '^O-[0-9]+$' 1 ' (open, not passed)')
[ -n "$excluded" ] || fail "no PAR-EXCL rows in section 6 of $matrix"
[ -n "$open" ] || fail "no blocker rows in section 9 of $matrix"

archive=redeemer-$version.tar.gz
cat <<EOF
Release archive of the Redeemer rewrite, built by GitHub Actions from exactly one commit.

| | |
|---|---|
| Version | \`$version\` |
| Commit | \`$commit\` |
| SHA-256 of \`$archive\` | \`$sha256\` |
| Workflow run | $run_url |

Assets: \`$archive\` and \`$archive.sha256\`. The workflow published exactly the bytes that passed QA
(lint, PHPStan, dependency audit, PHPUnit on the synthetic stack), the archive verification and the smoke test.
The file \`REVISION\` in the archive names the same commit.

Check a download: \`sha256sum -c $archive.sha256\` in the download directory.
Installation and server requirements: \`app/docs/release.md\`.

## Excluded matrix rows (not part of the rewrite)

See \`app/docs/paritaet.md\`, section 6.

$excluded

## Open operator points

These points block the cutover and are **open, not passed**. This release does not prove them.
See \`app/docs/paritaet.md\`, section 9.

$open
EOF
