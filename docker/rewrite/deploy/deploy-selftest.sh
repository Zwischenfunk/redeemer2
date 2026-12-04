#!/usr/bin/env bash
# shellcheck disable=SC2016 # many snippets are single-quoted on purpose: they run later through eval
# Self-test of the operator installer redeemer-deploy (see app/docs/deployment.md) on a simulated server layout:
# synthetic archives, a stub PHP CLI and a stub PHP-FPM reload. Needs no Docker, no network and no root.
#
# Usage: deploy-selftest.sh [WORK_DIR]   (default: dist/deploy-selftest, deleted at the end)
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
deploy=$here/redeemer-deploy
work=${1:-dist/deploy-selftest}
sha_a=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
sha_b=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
failures=0

rm -rf "$work"
mkdir -p "$work"
work=$(cd "$work" && pwd)
trap 'chmod -R u+w "$work" 2>/dev/null; rm -rf "$work"' EXIT

ok() { echo "ok   - $1"; }
bad() { echo "FAIL - $1" >&2; failures=$((failures + 1)); }

# Simulated server: base dir with releases/, external env file, session dir, stub php and stub reload.
server=$work/srv/redeemer
envfile=$work/etc/redeemer.env
sessions=$work/var/lib/redeemer/sessions
stubs=$work/stubs
reset_server() {
    chmod -R u+w "$work/srv" "$work/etc" "$work/var" 2>/dev/null || true
    rm -rf "${work:?}/srv" "${work:?}/etc" "${work:?}/var" "$work/reloads" "$stubs/fail-warmup"
    mkdir -p "$server/releases" "$(dirname "$envfile")" "$sessions"
    cat > "$envfile" <<EOF
# Synthetic values for the self-test only.
APP_ENV=prod
APP_DEBUG=0
APP_SECRET=selftest-secret
DATABASE_URL=postgresql://redeemer:selftest@db.invalid:5432/redeemer?serverVersion=13&charset=utf8
LDAP_URI=ldaps://ldap.invalid:636
LDAP_ENCRYPTION=ssl
LDAP_BASE_DN=ou=users,dc=example,dc=test
LDAP_SERVICE_DN=cn=service,dc=example,dc=test
LDAP_SERVICE_PASSWORD=selftest
MAILER_DSN=smtp://mail.invalid:25
MAIL_FROM=redeemer@example.test
SESSION_COOKIE_PATH=/wien/
SESSION_SAVE_PATH=$sessions

USER_ROLES='{"admin":["Admin",1,"1"]}'
MAIL_FROM_NAME=Funkfeuer Wien & Co
EOF
    printf '%s\n' Core ctype iconv intl ldap pdo_pgsql > "$stubs/modules"
    echo 80427 > "$stubs/version"
}

# Stub PHP CLI: answers the version and module checks from files; any other `bin/console` command records its
# directory, arguments and environment in $work/console and exits with its second argument (default 0).
# `bin/console cache:clear` writes a marker
# with its directory and environment, so the test sees where the cache was warmed and with which configuration.
# The warm-up runs with a cleared environment, so the stub reads its switches from files, not variables.
mkdir -p "$stubs"
cat > "$stubs/php" <<EOF
#!/usr/bin/env bash
case "\$1" in
    -r) cat "$stubs/version" ;;
    -m) cat "$stubs/modules" ;;
    bin/console)
        if [ "\$2" != cache:clear ]; then
            { echo "pwd=\$PWD"; echo "args=\$*"; env | sort; } > "$work/console"
            echo "console output"
            exit "\${3:-0}"
        fi
        [ ! -e "$stubs/fail-warmup" ] || { echo "stub: cache warm-up failed" >&2; exit 1; }
        mkdir -p var/cache/prod
        { echo "pwd=\$PWD"; echo "args=\$*"; env | sort; } > var/cache/prod/warmed ;;
    *) echo "stub php: unexpected \$*" >&2; exit 2 ;;
esac
EOF
cat > "$stubs/reload" <<EOF
#!/usr/bin/env bash
echo reload >> "$work/reloads"
EOF
chmod +x "$stubs/php" "$stubs/reload"

export REDEEMER_BASE=$server REDEEMER_ENV_FILE=$envfile REDEEMER_PHP=$stubs/php REDEEMER_RELOAD=$stubs/reload
export STUB_CALLER_ONLY=leak

# Writes $work/dl/redeemer-$1.tar.gz(.sha256) with commit $2; $3 is a shell snippet run inside the tree.
make_archive() {
    local version=$1 commit=$2 top=redeemer-$1 tree=$work/tree
    rm -rf "$tree"
    mkdir -p "$tree/$top"/{bin,config,public,src,templates,vendor/composer} "$work/dl"
    (
        cd "$tree/$top"
        printf 'version=%s\ncommit=%s\n' "$version" "$commit" > REVISION
        touch LICENSE composer.json composer.lock bin/console public/index.php src/Kernel.php config/bundles.php \
            vendor/autoload.php vendor/autoload_runtime.php
        eval "${3:-:}"
    )
    tar -C "$tree" -czf "$work/dl/$top.tar.gz" "$top"
    (cd "$work/dl" && sha256sum "$top.tar.gz" > "$top.tar.gz.sha256")
}

# Prints the release directory that a link in the base dir points to, or "-".
target() { if [ -L "$server/$1" ]; then basename "$(readlink "$server/$1")"; else echo -; fi; }

# $1 expected result (pass|fail), $2 label, rest: redeemer-deploy arguments.
run() {
    local want=$1 label=$2 got
    shift 2
    if "$deploy" "$@" > "$work/out" 2>&1; then got=pass; else got=fail; fi
    if [ "$got" = "$want" ]; then ok "$label"; else bad "$label: expected $want, got $got: $(cat "$work/out")"; fi
}

# $1 label, $2 expected value, $3 actual value.
same() { if [ "$2" = "$3" ]; then ok "$1"; else bad "$1: expected '$2', got '$3'"; fi; }

name_a=1.0.0-${sha_a:0:12}

reset_server
make_archive 1.0.0 "$sha_a"
run pass 'first install' install "$work/dl/redeemer-1.0.0.tar.gz"
same 'current points to the new release' "$name_a" "$(target current)"
same 'release tree is unpacked' "commit=$sha_a" "$(grep commit= "$server/releases/$name_a/REVISION" 2>/dev/null)"
warmed=$server/releases/$name_a/var/cache/prod/warmed
same 'cache is warmed in the final release dir' "pwd=$server/releases/$name_a" "$(grep '^pwd=' "$warmed" 2>/dev/null)"
same 'warm-up runs cache:clear for prod' 'args=bin/console cache:clear --env=prod --no-interaction' "$(grep '^args=' "$warmed" 2>/dev/null)"
same 'warm-up gets the external configuration' 'APP_SECRET=selftest-secret' "$(grep '^APP_SECRET=' "$warmed" 2>/dev/null)"
same 'a single-quoted JSON value arrives without the quotes' 'USER_ROLES={"admin":["Admin",1,"1"]}' "$(grep '^USER_ROLES=' "$warmed" 2>/dev/null)"
same 'a plain value arrives unchanged' 'MAIL_FROM_NAME=Funkfeuer Wien & Co' "$(grep '^MAIL_FROM_NAME=' "$warmed" 2>/dev/null)"
same 'warm-up does not get the caller environment' '' "$(grep '^STUB_CALLER_ONLY=' "$warmed" 2>/dev/null)"
same 'PHP-FPM is reloaded once' 'reload' "$(cat "$work/reloads" 2>/dev/null)"

name_b=1.1.0-${sha_b:0:12}
make_archive 1.1.0 "$sha_b"
run pass 'second install with the expected commit' install "$work/dl/redeemer-1.1.0.tar.gz" "$sha_b"
same 'current points to the second release' "$name_b" "$(target current)"
same 'previous points to the first release' "$name_a" "$(target previous)"
same 'first release stays unchanged' "commit=$sha_a" "$(grep commit= "$server/releases/$name_a/REVISION" 2>/dev/null)"
same 'the link is relative, so it survives a move of the base dir' "releases/$name_b" "$(readlink "$server/current")"

touch "$server/releases/$name_b/marker"
run pass 're-install of the active release' install "$work/dl/redeemer-1.1.0.tar.gz"
same 're-install keeps the active tree' 'yes' "$([ -e "$server/releases/$name_b/marker" ] && echo yes)"
same 're-install keeps current and previous' "$name_b $name_a" "$(target current) $(target previous)"
same 're-install does not reload' '2' "$(wc -l < "$work/reloads")"

run pass 'rollback without a name' rollback
same 'rollback activates the previous release' "$name_a" "$(target current)"
same 'rollback keeps the left release as previous' "$name_b" "$(target previous)"
same 'rollback reloads PHP-FPM' '3' "$(wc -l < "$work/reloads")"
run pass 'rollback to a named release' rollback "$name_b"
same 'named rollback activates that release' "$name_b $name_a" "$(target current) $(target previous)"
run fail 'rollback to an unknown release' rollback 9.9.9-000000000000
run fail 'rollback to the active release' rollback "$name_b"
same 'refused rollbacks change nothing' "$name_b $name_a" "$(target current) $(target previous)"

run pass 're-install of the previous release switches to it' install "$work/dl/redeemer-1.0.0.tar.gz" "$sha_a"
same 're-install of the previous release swaps the links' "$name_a $name_b" "$(target current) $(target previous)"

reset_server
run fail 'rollback without any release' rollback
run fail 'unknown command' deploy

# Every refused archive leaves the active release, the links and the releases dir as they were.
reset_server
make_archive 1.0.0 "$sha_a"
"$deploy" install "$work/dl/redeemer-1.0.0.tar.gz" >/dev/null
state() { echo "$(target current) $(target previous) $(find "$server/releases" -mindepth 1 -maxdepth 1 -printf '%f\n' | sort | tr '\n' ' ')"; }
before=$(state)
reloads_before=$(wc -l < "$work/reloads")
# $1 label, $2 mutation snippet for the tree (version 2.0.0, commit sha_b), $3 snippet run on $work/dl after
# packing, rest: extra install arguments.
refused() {
    local label=$1 tree_snippet=$2 dl_snippet=$3
    shift 3
    make_archive 2.0.0 "$sha_b" "$tree_snippet"
    (cd "$work/dl" && eval "$dl_snippet")
    run fail "refused: $label" install "$work/dl/redeemer-2.0.0.tar.gz" "$@"
    same "unchanged after: $label" "$before" "$(state)"
}
top2=redeemer-2.0.0
refused 'checksum mismatch' ':' "printf x >> $top2.tar.gz"
refused 'missing checksum file' ':' "rm $top2.tar.gz.sha256"
refused 'checksum file for another name' ':' "sed -i 's/$top2/redeemer-2.0.1/' $top2.tar.gz.sha256"
refused 'checksum file with two lines' ':' "cat $top2.tar.gz.sha256 $top2.tar.gz.sha256 > x && mv x $top2.tar.gz.sha256"
refused 'symlink' 'ln -s /etc/passwd public/passwd' ':'
refused 'hard link' 'ln LICENSE public/LICENSE' ':'
refused 'fifo' 'mkfifo public/pipe' ':'
refused 'second top-level dir' ':' "mkdir -p x/other && touch x/other/f && gunzip -c $top2.tar.gz > t.tar && tar -C x -rf t.tar other && gzip -c t.tar > $top2.tar.gz && rm -r t.tar x && sha256sum $top2.tar.gz > $top2.tar.gz.sha256"
# The dots of the version are literal: a sibling tree whose name differs only there is outside the top dir.
refused 'tree whose name matches the version with other characters' ':' "mkdir -p x/redeemer-2x0x0 && touch x/redeemer-2x0x0/f && gunzip -c $top2.tar.gz > t.tar && tar -C x -rf t.tar redeemer-2x0x0 && gzip -c t.tar > $top2.tar.gz && rm -r t.tar x && sha256sum $top2.tar.gz > $top2.tar.gz.sha256"
same 'the sibling tree is refused by the archive check' 1 "$(grep -c 'FAIL: entries outside redeemer-2.0.0/' "$work/out")"
same 'an install refusal says that nothing was switched' 1 "$(grep -c 'nothing was switched; the active release is unchanged' "$work/out")"
refused 'parent path segment' ':' "mkdir -p x/$top2 && touch x/evil && gunzip -c $top2.tar.gz > t.tar && tar -P -C x -rf t.tar $top2/../evil && gzip -c t.tar > $top2.tar.gz && rm -r t.tar x && sha256sum $top2.tar.gz > $top2.tar.gz.sha256"
refused 'absolute path' ':' "mkdir -p x && touch x/abs && gunzip -c $top2.tar.gz > t.tar && tar -P -rf t.tar $work/dl/x/abs && gzip -c t.tar > $top2.tar.gz && rm -r t.tar x && sha256sum $top2.tar.gz > $top2.tar.gz.sha256"
refused 'missing REVISION' 'rm REVISION' ':'
refused 'REVISION of another version' "printf 'version=9.9.9\ncommit=$sha_b\n' > REVISION" ':'
refused 'short commit in REVISION' "printf 'version=2.0.0\ncommit=bbbbbbb\n' > REVISION" ':'
refused 'missing front controller' 'rm public/index.php' ':'
refused 'other expected commit' ':' ':' "$sha_a"
refused 'expected commit that is not 40-hex' ':' ':' bbbbbbb
refused 'empty expected commit' ':' ':' ''
make_archive 2.0.0 "$sha_b"
mv "$work/dl/$top2.tar.gz" "$work/dl/$top2.tgz" && (cd "$work/dl" && sha256sum "$top2.tgz" > "$top2.tgz.sha256")
run fail 'refused: unexpected archive name' install "$work/dl/$top2.tgz"
same 'unchanged after: unexpected archive name' "$before" "$(state)"
same 'refused archives do not reload PHP-FPM' "$reloads_before" "$(wc -l < "$work/reloads")"

# Missing rights and broken configuration are found before anything changes. Each case starts from the
# installed release A, breaks one thing, expects the refusal of release B and then repairs the server.
# $1 label, $2 snippet that breaks the server, $3 snippet that repairs it.
refused_setup() {
    make_archive 2.0.0 "$sha_b"
    eval "$2"
    run fail "refused: $1" install "$work/dl/redeemer-2.0.0.tar.gz"
    eval "$3"
    same "unchanged after: $1" "$before" "$(state)"
}
cp "$envfile" "$work/env.good"
restore_env='rm -f "$envfile"; cp "$work/env.good" "$envfile"'
refused_setup 'missing env file' 'rm "$envfile"' "$restore_env"
refused_setup 'env line that is not KEY=value' 'echo "export FOO=bar" >> "$envfile"' "$restore_env"
# PHP-FPM gets the file through systemd (EnvironmentFile), which treats quotes and backslashes specially.
# Only values that both read the same way are allowed: plain values without quotes or backslashes, or a whole
# value in single quotes.
refused_setup 'env value with an unquoted double quote' "echo 'USER_ROLES={\"a\":1}' >> \"\$envfile\"" "$restore_env"
refused_setup 'env value with a backslash' "echo 'LDAP_SERVICE_PASSWORD=a\\b' >> \"\$envfile\"" "$restore_env"
refused_setup 'env value in double quotes' "echo 'MAIL_FROM_NAME=\"Funkfeuer\"' >> \"\$envfile\"" "$restore_env"
refused_setup 'env value with a single quote inside single quotes' "echo \"MAIL_FROM_NAME='a'b'\" >> \"\$envfile\"" "$restore_env"
refused_setup 'env value with a space at the end' "echo 'MAIL_FROM_NAME=a ' >> \"\$envfile\"" "$restore_env"
refused_setup 'env without DATABASE_URL' 'sed -i /^DATABASE_URL=/d "$envfile"' "$restore_env"
refused_setup 'env with a shared APP_CACHE_DIR' 'echo APP_CACHE_DIR=/var/cache/redeemer >> "$envfile"' "$restore_env"
refused_setup 'env with APP_ENV=dev' 'sed -i s/^APP_ENV=prod/APP_ENV=dev/ "$envfile"' "$restore_env"
refused_setup 'env with APP_DEBUG=1' 'sed -i s/^APP_DEBUG=0/APP_DEBUG=1/ "$envfile"' "$restore_env"
refused_setup 'env with an empty APP_SECRET' 'sed -i s/^APP_SECRET=.*/APP_SECRET=/ "$envfile"' "$restore_env"
refused_setup 'missing session dir' 'rmdir "$sessions"' 'mkdir "$sessions"'
refused_setup 'APP_LOG_DIR that is missing' "echo APP_LOG_DIR=$work/var/log/redeemer >> \"\$envfile\"" "$restore_env"
refused_setup 'releases dir missing' 'mv "$server/releases" "$work/releases.away"' 'mv "$work/releases.away" "$server/releases"'
refused_setup 'PHP CLI without ldap' 'sed -i /^ldap$/d "$stubs/modules"' 'echo ldap >> "$stubs/modules"'
refused_setup 'PHP CLI older than 8.4' 'echo 80312 > "$stubs/version"' 'echo 80427 > "$stubs/version"'
refused_setup 'PHP CLI missing' 'export REDEEMER_PHP=$work/no-php' 'export REDEEMER_PHP=$stubs/php'
refused_setup 'another run holds the lock' \
    '(flock "$server/.deploy.lock" sleep 3 &) ; sleep 0.3' 'flock "$server/.deploy.lock" true'
refused_setup 'current is a directory, not a link' \
    'mv "$server/current" "$work/current.away" && mkdir "$server/current"' 'rmdir "$server/current" && mv "$work/current.away" "$server/current"'
refused_setup 'cache warm-up fails' 'touch "$stubs/fail-warmup"' 'rm "$stubs/fail-warmup"'
# Root may write everywhere, so the permission cases only run as a normal user (as in CI).
if [ "$(id -u)" -ne 0 ]; then
    refused_setup 'unreadable env file' 'chmod 000 "$envfile"' "$restore_env"
    refused_setup 'releases dir not writable' 'chmod 555 "$server/releases"' 'chmod 755 "$server/releases"'
    refused_setup 'base dir not writable' 'chmod 555 "$server"' 'chmod 755 "$server"'
    refused_setup 'session dir not writable' 'chmod 555 "$sessions"' 'chmod 755 "$sessions"'
fi
same 'refused setups do not reload PHP-FPM' "$reloads_before" "$(wc -l < "$work/reloads")"
run pass 'install works again after the repairs' install "$work/dl/redeemer-2.0.0.tar.gz"

# A failed warm-up of an already unpacked, inactive release keeps that release for a later rollback.
before=$(state)
touch "$stubs/fail-warmup"
run fail 'refused: re-install of the previous release with a failing warm-up' install "$work/dl/redeemer-1.0.0.tar.gz"
rm "$stubs/fail-warmup"
same 'the previous release stays after a failed re-install' "$before" "$(state)"

run pass 'status' status
same 'status names the active release' "current:  2.0.0-${sha_b:0:12}" "$(grep '^current:' "$work/out")"
same 'status names the previous release' "previous: $name_a" "$(grep '^previous:' "$work/out")"
same 'status lists the installed releases with their commits' "2" "$(grep -c "^  .*  commit=" "$work/out")"

before=$(state)
(flock "$server/.deploy.lock" sleep 3 &)
sleep 0.3
run fail 'refused: rollback while another run holds the lock' rollback
flock "$server/.deploy.lock" true
if [ "$(id -u)" -ne 0 ]; then
    chmod 555 "$server"
    run fail 'refused: rollback without write permission on the base dir' rollback
    chmod 755 "$server"
fi
same 'refused rollbacks keep the links' "$before" "$(state)"

# console runs a bin/console command of the active release with the external configuration (cron jobs, CLI calls).
run pass 'console runs a command of the active release' console app:mailbox:verify 0 a@example.test
same 'console prints the command output' 'console output' "$(cat "$work/out")"
same 'console runs in the active release dir' "pwd=$server/releases/2.0.0-${sha_b:0:12}" "$(grep '^pwd=' "$work/console" 2>/dev/null)"
same 'console passes the arguments unchanged' 'args=bin/console app:mailbox:verify 0 a@example.test' "$(grep '^args=' "$work/console" 2>/dev/null)"
same 'console gets the external configuration' 'APP_SECRET=selftest-secret' "$(grep '^APP_SECRET=' "$work/console" 2>/dev/null)"
same 'console does not get the environment of the caller' '' "$(grep '^STUB_CALLER_ONLY=' "$work/console" 2>/dev/null)"
run fail 'console returns the exit code of the command' console app:mailbox:verify 7
same 'console exit code is the one of the command' 7 "$("$deploy" console app:mailbox:verify 7 >/dev/null 2>&1; echo $?)"
run fail 'refused: console without a command' console
# systemd ignores lines with only spaces; the installer must read the file the same way.
cp "$envfile" "$work/env.saved"
printf '   \n\t\n' >> "$envfile"
run pass 'env lines with only spaces are skipped' console about
echo 'BROKEN' >> "$envfile"
run fail 'refused: console with a broken env file' console about
same 'console refusal has one FAIL line and no switch note' '1 0' \
    "$(grep -c FAIL "$work/out") $(grep -c 'nothing was switched' "$work/out")"
cp "$work/env.saved" "$envfile"
mv "$server/current" "$server/current.off"
run fail 'refused: console without an active release' console about
mv "$server/current.off" "$server/current"

# The installer is self-contained, so it has its own copy of the version pattern of the release build.
# shellcheck source=docker/rewrite/release/lib.sh
source "$here/../release/lib.sh"
same 'version pattern equals RELEASE_VERSION_RE of release/lib.sh' "$RELEASE_VERSION_RE" \
    "$(sed -n "s/^version_re='\(.*\)'$/\1/p" "$deploy")"

[ "$failures" -eq 0 ] || { echo "deploy-selftest: $failures failure(s)" >&2; exit 1; }
echo "deploy-selftest: OK"
