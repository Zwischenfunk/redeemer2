#!/usr/bin/env bash
# Writes the GitHub release notes of a release to stdout (used by .github/workflows/rewrite-release.yml).
# The lists of excluded matrix rows and of open points come from the status lists of section 7.6 of the parity
# matrix, so the notes always show its current state. The IDs and blockers must agree with the tables of
# sections 6 (PAR-EXCL-*) and 9 (O-*, "Blocker: Ja").
#
# Usage: release-notes.sh VERSION COMMIT SHA256 RUN_URL [PARITAET_MD]   (default: app/docs/paritaet.md)
# Exit code 1 for a malformed argument or when the matrix gives no rows.
set -euo pipefail
# shellcheck source=docker/rewrite/release/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

fail() {
    echo "release-notes: FAIL: $*" >&2
    exit 1
}

[ $# -ge 4 ] && [ $# -le 5 ] || fail "usage: release-notes.sh VERSION COMMIT SHA256 RUN_URL [PARITAET_MD]"
version=$1 commit=$2 sha256=$3 run_url=$4
matrix=${5:-app/docs/paritaet.md}
[[ $version =~ ^$RELEASE_VERSION_RE$ ]] || fail "VERSION '$version' is not x.y.z[-suffix]"
[[ $commit =~ ^[0-9a-f]{40}$ ]] || fail "COMMIT '$commit' is not a full 40-hex SHA"
[[ $sha256 =~ ^[0-9a-f]{64}$ ]] || fail "SHA256 '$sha256' is not 64 hex digits"
[[ $run_url =~ ^https://[^[:space:]]+$ ]] || fail "RUN_URL '$run_url' is not an https URL"
[ -f "$matrix" ] || fail "parity matrix not found: $matrix"

# Prints the first cell of the table rows of the section that starts with "## $1." and whose first cell
# matches $2; with $3 = 1 only rows whose last cell is "Ja" (blocker).
table_ids() {
    awk -F'|' -v section="## $1." -v id="$2" -v blockers="$3" '
        # trim removes the spaces around a table cell.
        function trim(s) { gsub(/^[ \t]+|[ \t]+$/, "", s); return s }
        index($0, "## ") == 1 { inside = (index($0, section) == 1) }
        inside && /^\|/ && trim($2) ~ id && (!blockers || trim($(NF - 1)) == "Ja") { print trim($2) }
        ' "$matrix"
}

# Prints the list items of section 7.6 that follow the line starting with $1, up to the next paragraph
# that is not a list; a wrapped item becomes one line.
status_items() {
    awk -v lead="$1" '
        index($0, "#") == 1 { inside = (index($0, "### 7.6 ") == 1); listing = 0; next }
        !inside { next }
        index($0, lead) == 1 { listing = 1; next }
        !listing { next }
        /^- / { if (item != "") print item; item = $0; next }
        /^  +[^ ]/ && item != "" { sub(/^ +/, " "); item = item $0; next }
        /^$/ { next }
        { listing = 0 }
        END { if (item != "") print item }
        ' "$matrix"
}

# Fails unless the ID lists $2 and $3 (one ID per line) are equal; $1 names the lists.
same_ids() {
    [ "$(sort <<<"$2")" = "$(sort <<<"$3")" ] || fail "$1 differ: '$(tr '\n' ' ' <<<"$2")' vs '$(tr '\n' ' ' <<<"$3")'"
}

excluded_items=$(status_items "Excluded from the rewrite")
open_items=$(status_items "Open operator points")
[ -n "$excluded_items" ] || fail "no excluded rows in section 7.6 of $matrix"
[ -n "$open_items" ] || fail "no open operator points in section 7.6 of $matrix"

# Section 7.6 must name exactly the rows of the tables in sections 6 and 9, with the same blockers.
same_ids "excluded rows of 6 and 7.6" "$(table_ids 6 '^PAR-EXCL-[0-9]+$' 0)" \
    "$(sed -nE 's/^- (PAR-EXCL-[0-9]+):.*/\1/p' <<<"$excluded_items")"
same_ids "operator points of 9 and 7.6" "$(table_ids 9 '^O-[0-9]+$' 0)" \
    "$(sed -nE 's/^- (O-[0-9]+)( \(blocker\))?:.*/\1/p' <<<"$open_items")"
same_ids "blockers of 9 and 7.6" "$(table_ids 9 '^O-[0-9]+$' 1)" \
    "$(sed -nE 's/^- (O-[0-9]+) \(blocker\):.*/\1/p' <<<"$open_items")"

excluded=$(sed -E 's/^- (PAR-EXCL-[0-9]+):/- **\1**:/' <<<"$excluded_items")
open=$(sed -E -e 's/^- (O-[0-9]+) \(blocker\):/- **\1** (blocker; open, not passed):/' \
    -e 't' -e 's/^- (O-[0-9]+):/- **\1** (open, not passed):/' -e 't' -e 's/^- /- (open, not passed) /' <<<"$open_items")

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

See \`app/docs/paritaet.md\`, sections 6 and 7.6.

$excluded

## Open operator points

All points below are **open, not passed**; this release does not prove them. A blocker must be answered
before the production cutover. See \`app/docs/paritaet.md\`, sections 7.6 and 9.

$open
EOF
