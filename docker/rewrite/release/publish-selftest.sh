#!/usr/bin/env bash
# Self-test of the publishing helpers of the release workflow (.github/workflows/rewrite-release.yml):
# tag-version.sh (tag -> VERSION) and release-notes.sh (release notes). Needs no Docker and no network.
#
# Usage: publish-selftest.sh [WORK_DIR]   (default: dist/publish-selftest, deleted at the end)
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../../.." && pwd)
work=${1:-dist/publish-selftest}
failures=0

rm -rf "$work"
mkdir -p "$work"
trap 'rm -rf "$work"' EXIT

ok() { echo "ok   - $1"; }
bad() { echo "FAIL - $1" >&2; failures=$((failures + 1)); }

# Expects tag-version.sh to map tag $1 to version $2.
expect_version() {
    local got
    if got=$("$here/tag-version.sh" "$1" 2>/dev/null) && [ "$got" = "$2" ]; then
        ok "tag $1 gives version $2"
    else
        bad "tag $1 should give version $2, got '${got:-<failure>}'"
    fi
}

# Expects tag-version.sh to reject tag $1.
expect_tag_rejected() {
    if "$here/tag-version.sh" "$1" >/dev/null 2>&1; then
        bad "tag '$1' should be rejected"
    else
        ok "tag '$1' is rejected"
    fi
}

expect_version v1.2.3 1.2.3
expect_version v10.0.12 10.0.12
expect_version v1.2.3-rc.1 1.2.3-rc.1
expect_tag_rejected 1.2.3
expect_tag_rejected v1.2
expect_tag_rejected v1.2.3.4
expect_tag_rejected vfoo
expect_tag_rejected "v1.2.3 "
expect_tag_rejected v1.2.3/evil
# shellcheck disable=SC2016 # the literal $(id) must not expand
expect_tag_rejected 'v1.2.3-$(id)'
expect_tag_rejected refs/tags/v1.2.3

commit=0123456789abcdef0123456789abcdef01234567
sha=$(printf 'a%.0s' {1..64})
run=https://github.com/Zwischenfunk/redeemer2/actions/runs/123456789

# Release notes from the real parity matrix (app/docs/paritaet.md).
if notes=$("$here/release-notes.sh" 1.2.3 "$commit" "$sha" "$run" "$root/app/docs/paritaet.md" 2>"$work/err"); then
    ok "release notes are generated"
else
    bad "release notes failed: $(cat "$work/err")"
    notes=
fi

# Expects the notes to contain the fixed string $1.
expect_in_notes() {
    if grep -qF -- "$1" <<<"$notes"; then ok "notes contain '$1'"; else bad "notes miss '$1'"; fi
}

# Expects the notes to have a line that matches the regular expression $1.
expect_line() {
    if grep -qE -- "$1" <<<"$notes"; then ok "notes have a line /$1/"; else bad "notes have no line /$1/"; fi
}

# Expects the notes not to mention the item $1 as a list entry.
expect_not_listed() {
    if grep -qE -- "^- \*\*$1\*\*" <<<"$notes"; then bad "notes must not list $1"; else ok "notes do not list $1"; fi
}

expect_in_notes "redeemer-1.2.3.tar.gz"
expect_in_notes "redeemer-1.2.3.tar.gz.sha256"
expect_line "Commit.*\`$commit\`"
expect_line "SHA-256.*\`$sha\`"
expect_in_notes "$run"
for id in PAR-EXCL-01 PAR-EXCL-02 PAR-EXCL-03; do expect_line "^- \*\*$id\*\*: [^ ]"; done
for id in O-1 O-2 O-3 O-5 O-8 O-10; do expect_line "^- \*\*$id\*\* \(blocker; open, not passed\): [^ ]"; done
for id in O-4 O-6 O-7 O-9 O-11 O-12 O-13; do expect_line "^- \*\*$id\*\* \(open, not passed\): [^ ]"; done
expect_line "^- \(open, not passed\) No rate limit on the password reset"
expect_line "^- \(open, not passed\) Test run against the original schema dump .*REWRITE_SCHEMA_FILE"
expect_line "^- \(open, not passed\) Release evidence of #10: .*no .v\*. tag was pushed"
# A wrapped list item of the matrix stays one line in the notes.
expect_line "^- \*\*O-8\*\* .*smokeping6.*update_lastseen"
expect_not_listed "PAR-EXCL-04"
expect_line "sha256sum -c redeemer-1.2.3\.tar\.gz\.sha256"

# Expects release-notes.sh to fail for the arguments "$@" (after the description $1).
expect_notes_rejected() {
    local what=$1
    shift
    if "$here/release-notes.sh" "$@" >/dev/null 2>&1; then bad "notes should fail: $what"; else ok "notes fail: $what"; fi
}

expect_notes_rejected "bad version" 1.2 "$commit" "$sha" "$run" "$root/app/docs/paritaet.md"
expect_notes_rejected "short commit" 1.2.3 0123456 "$sha" "$run" "$root/app/docs/paritaet.md"
expect_notes_rejected "bad sha256" 1.2.3 "$commit" abc "$run" "$root/app/docs/paritaet.md"
expect_notes_rejected "run URL not https" 1.2.3 "$commit" "$sha" "http://example.org/run" "$root/app/docs/paritaet.md"
expect_notes_rejected "missing matrix file" 1.2.3 "$commit" "$sha" "$run" "$work/none.md"
printf '# Matrix\n\n### 7.6 Acceptance in #10\n\nnothing\n\n## 8. Next\n' > "$work/empty.md"
expect_notes_rejected "matrix without 7.6 lists" 1.2.3 "$commit" "$sha" "$run" "$work/empty.md"
# The blocker marks of 7.6 must agree with the "Blocker" column of section 9.
sed 's/^- O-10 (blocker):/- O-10:/' "$root/app/docs/paritaet.md" > "$work/unmarked.md"
expect_notes_rejected "7.6 misses a blocker of section 9" 1.2.3 "$commit" "$sha" "$run" "$work/unmarked.md"
sed 's/^- O-4:/- O-4 (blocker):/' "$root/app/docs/paritaet.md" > "$work/extra.md"
expect_notes_rejected "7.6 marks a non-blocker as blocker" 1.2.3 "$commit" "$sha" "$run" "$work/extra.md"

if [ "$failures" -ne 0 ]; then
    echo "publish-selftest: $failures check(s) failed" >&2
    exit 1
fi
echo "publish-selftest: OK"
