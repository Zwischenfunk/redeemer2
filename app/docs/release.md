# Release archive

Applies to issue #10. A release is one file, `redeemer-VERSION.tar.gz`, built from exactly one commit,
plus `redeemer-VERSION.tar.gz.sha256`. The target server needs neither Composer nor any download.

## Contents

The archive has one top-level directory `redeemer-VERSION/`:

| Path | Source |
|---|---|
| `bin/console`, `composer.json`, `composer.lock`, `config/`, `public/`, `src/`, `templates/` | `git archive COMMIT:app` with a fixed allowlist (`docker/rewrite/release/build.sh`) |
| `LICENSE` | `git archive COMMIT` |
| `vendor/` | `composer install --no-dev --no-interaction --prefer-dist --classmap-authoritative --no-scripts` from `composer.lock` in the `composer` container |
| `REVISION` | Identity file, written by the build |

Not included: `tests/`, fixtures, `docs/`, `phpunit.xml.dist`, `phpstan.neon.dist`, `config/services_test.yaml`,
`docker/`, `.github/`, `compose*.yaml`, `Makefile`, any `.env*` file, local settings, `var/`, caches and the
development packages (`phpunit/*`, `phpstan/*`, `symfony/http-client` and their dependencies).
The build reads only the commit, never the working tree: uncommitted or untracked files cannot get into the archive.
`composer.json` stays in the archive because Symfony uses it to find the project directory.
The build removes the package-root `tests/` and `.github/` directories and VCS/editor dot files that some
dist packages ship (for example `mikepultz/netdns2`); the autoloader does not reference them.
`Test/` directories inside Symfony and Twig packages are library code and stay.

### Identity file `REVISION`

Plain `key=value` lines:

```
version=1.2.3
commit=<full 40-hex commit SHA>
commit_time=<commit time, UTC, ISO 8601>
composer=<Composer version of the build>
php_requirement=<php constraint of composer.json>
```

`commit` is the exact commit of the sources (`git rev-parse COMMIT^{commit}`). To map an installed tree back to
the code: `git show $(sed -n 's/^commit=//p' REVISION)`. The file contains no build time, so it does not change
the bytes of a rebuild.

### Reproducibility

The tar is written with sorted names, the commit time as mtime of every entry, numeric owner and group 0,
normalised modes (`u+rwX,go+rX,go-w`), GNU format, and `gzip -9 -n` (no name, no time stamp).
Two builds of the same commit and version gave byte-identical archives (same SHA-256), also with a dirty
working tree. The bytes depend on the versions of GNU tar, gzip and Composer: a different host
(for example GitHub Actions) can give other bytes for the same content. For a release, publish exactly the
bytes that the verification and the smoke test checked; do not rebuild.

## Commands

| Command | Effect | Result |
|---|---|---|
| `make rewrite-release VERSION=x.y.z [COMMIT=<rev>] [RELEASE_DIR=dist]` | Builds `RELEASE_DIR/redeemer-VERSION.tar.gz` and `.sha256` from `COMMIT` (default `HEAD`), then runs the verification against that commit. | exit 0 = built and verified |
| `make rewrite-release-verify VERSION=x.y.z [COMMIT=<rev>]` | Verifies an existing archive (see below); `REVISION` must name `COMMIT`. | exit 0 = acceptable |
| `make rewrite-release-smoke VERSION=x.y.z` | Verifies, unpacks into `RELEASE_DIR/smoke/` and boots the archive in its own stack (see below), then tears it down. | exit 0 = all checks passed |
| `make rewrite-release-selftest` | Proves with synthetic archives that the verification rejects each kind of forbidden content. No Docker. | exit 0 = verifier OK |

Any failed check makes the target fail (make exits 2; the scripts in `docker/rewrite/release/` exit 1).
`VERSION` is required (`x.y.z` or `x.y.z-suffix`, without `v`).
The build uses the compose command `REWRITE` (like the other `rewrite-*` targets) for the `composer` container.
Behind a TLS-inspecting proxy, set `CA_CERT_FILE` to the proxy CA (PEM); the build mounts it for the downloads.

### Verification

`docker/rewrite/release/verify.sh ARCHIVE [EXPECTED_COMMIT]` checks:

* the `.sha256` file has exactly one line `<sha256>  redeemer-VERSION.tar.gz` and `sha256sum -c` passes;
* all entries are below `redeemer-VERSION/`, no `..`, no links;
* the required runtime files exist (`REVISION`, `bin/console`, `public/index.php`, `vendor/autoload.php`,
  `vendor/autoload_runtime.php`, …);
* no forbidden content (see "Contents"), `vendor/composer/installed.json` says `"dev": false` and lists no dev packages;
* `REVISION` has the version of the file name and a full 40-hex commit, equal to `EXPECTED_COMMIT` if given.

Manual check of a download: `sha256sum -c redeemer-VERSION.tar.gz.sha256` in the download directory.

### Smoke test

`make rewrite-release-smoke` uses its own compose project `redeemer-release-smoke` and the ports
`REWRITE_SMOKE_HTTP_PORT` (18482) and `REWRITE_SMOKE_MAIL_UI_PORT` (18483), so it never touches the development
stack. Override the project with `REWRITE_SMOKE="docker compose -p <name> -f compose.rewrite.yaml"`.
The script `docker/rewrite/release/smoke.sh`:

1. runs the verification and unpacks the archive;
2. sets `REWRITE_APP_DIR` to the unpacked tree and `REWRITE_APP_MOUNT=ro`, so php-fpm and nginx serve the
   unpacked tree read-only instead of `./app` (`compose.rewrite.yaml`; the defaults keep `./app` read-write);
3. warms the prod cache with `bin/console cache:clear --env=prod` into `APP_CACHE_DIR` (no Composer run);
4. checks: `/wien/` gives 200 with the login form; the login of the seed user `testuser` gives 301 with
   `X-Login-OK: User=testuser; Id=3`; the start page and the profile page work with that session; an asset
   from the unpacked `public/` gives 200; internal paths such as `/wien/../config/services.yaml`, `/REVISION`,
   `/composer.json`, `/vendor/autoload.php` and `/wien/index.php/extra` give 404;
5. tears the stack down (also on failure, after printing the php/nginx logs).

## Server requirements

* PHP 8.4 with PHP-FPM and the extensions of `docker/rewrite/php/Dockerfile`: `ldap`, `pdo_pgsql`, `intl`,
  `opcache` (plus the default extensions `ctype`, `iconv`, `mbstring`, `json`).
* nginx with the routing of `docker/rewrite/nginx.conf`: only `public/` is the HTTP tree, `/wien/` goes to
  `public/index.php`.
* Configuration only through environment variables (see `teststack.md`); the archive has no settings file.
  Set `APP_CACHE_DIR` (and optionally `APP_LOG_DIR`) to a writable directory, then the release tree can stay read-only.
* After unpacking: `php bin/console cache:clear --env=prod` with the production environment.
* No Composer, no network access for the installation.

## Publishing (GitHub Actions)

To be added by the release workflow (issue #10, follow-up ticket).
