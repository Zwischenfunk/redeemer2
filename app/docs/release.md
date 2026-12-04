# Release archive

Applies to issue #10. A release is one file, `redeemer-VERSION.tar.gz`, built from exactly one commit,
plus `redeemer-VERSION.tar.gz.sha256`. The target server needs neither Composer nor any download.
Installing it on a server and switching back is in [deployment.md](deployment.md) (#11).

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
`VERSION` is required (`x.y.z` or `x.y.z-suffix`, without `v`; one pattern for all release scripts in `docker/rewrite/release/lib.sh`).
The build uses the compose command `REWRITE` (like the other `rewrite-*` targets) for the `composer` container.
Behind a TLS-inspecting proxy, set `CA_CERT_FILE` to the proxy CA (PEM); the build mounts it for the downloads.
If GitHub answers the dist downloads with HTTP 403 (anonymous rate limit), set `COMPOSER_AUTH`, e.g.
`COMPOSER_AUTH='{"github-oauth":{"github.com":"'"$(gh auth token)"'"}}'`; the build passes it to Composer only.

### Verification

`docker/rewrite/release/verify.sh ARCHIVE [EXPECTED_COMMIT]` checks:

* the `.sha256` file has exactly one line `<sha256>  redeemer-VERSION.tar.gz` and `sha256sum -c` passes;
* all entries are below `redeemer-VERSION/`, no `..`, no links;
* the required runtime files exist (`REVISION`, `bin/console`, `public/index.php`, `vendor/autoload.php`,
  `vendor/autoload_runtime.php`, …);
* no forbidden content (see "Contents"), `vendor/composer/installed.json` says `"dev": false` and lists no dev packages;
* `REVISION` has the version of the file name and a full 40-hex commit, equal to `EXPECTED_COMMIT` if given.

A given `EXPECTED_COMMIT` must be a full 40-hex SHA; an empty value fails and never skips the commit check.
`make rewrite-release-verify` resolves `COMMIT` first and stops if it is not a known commit.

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

The full one-time setup and the release switch are in [deployment.md](deployment.md). In short:

* PHP 8.4 with PHP-FPM and the extensions of `docker/rewrite/php/Dockerfile`: `ldap`, `pdo_pgsql`, `intl`,
  `opcache` (plus the default extensions `ctype`, `iconv`, `mbstring`, `json`), for PHP-FPM and the PHP CLI.
* nginx with the snippet `docker/rewrite/deploy/nginx-redeemer.conf`: only `public/` of the active release is the
  HTTP tree, `/wien/` goes to `public/index.php`, PHP gets the resolved release path (`$realpath_root`).
* Configuration only through environment variables (see `teststack.md`) in an external file; the archive has no
  settings file. On a server, do not set `APP_CACHE_DIR`: `redeemer-deploy` warms the cache of each release in
  its own `var/`, so the previous release stays ready for a rollback (the smoke test above uses `APP_CACHE_DIR`
  only because it serves the tree read-only).
* No Composer, no network access for the installation: `sudo redeemer-deploy install redeemer-VERSION.tar.gz COMMIT`.

## Publishing (GitHub Actions)

The workflow `.github/workflows/rewrite-release.yml` ("Rewrite Release") publishes a GitHub release with
`redeemer-VERSION.tar.gz` and `redeemer-VERSION.tar.gz.sha256`. Only the push of a tag `v*` starts it.
Pull requests and branch pushes never start it, so they never publish. The workflow builds and checks;
it never deploys to or activates a server. An operator installs a published release by hand (deployment.md).

### Cut a release

1. Merge everything into `main` and wait for a green "Rewrite QA" run on `main`.
2. Tag a commit of `main` and push only the tag:
   ```
   git fetch origin && git tag -a v1.2.3 -m "Redeemer 1.2.3" origin/main && git push origin v1.2.3
   ```
   The tag must be `vX.Y.Z` or `vX.Y.Z-suffix` (`-suffix` gives a GitHub pre-release). VERSION is the tag without `v`.
3. If the environment `release` has required reviewers, approve the `publish` job in the run.
4. Check the result (see "Evidence" below). A failed run publishes nothing: fix the cause on `main` and use a
   new tag. Do not move or re-push a tag that has a release.

### Jobs

| Job | Needs | What it proves |
|---|---|---|
| `prepare` | – | The tag has the format `vX.Y.Z[-suffix]` (`docker/rewrite/release/tag-version.sh`), the tagged commit is reachable from `origin/main`, and no release for the tag exists yet. |
| `qa` | `prepare` | Calls `rewrite-qa.yml` for the tagged commit: `static` (`make rewrite-lint`, includes `make rewrite-release-selftest`), `audit` (`make rewrite-audit`), `test` (`make rewrite-test`, full PHPUnit suite on the synthetic stack). |
| `build` | `prepare` | `make rewrite-release VERSION=… COMMIT=<tag commit>` (with the read-only job token as `COMPOSER_AUTH`, up to 3 attempts against transient Composer/GitHub download errors), `make rewrite-release-selftest`, `make rewrite-release-verify`. Uploads the archive and the `.sha256` file as the artifact `redeemer-VERSION` and gives the SHA-256 as the job output `sha256`. This is the only job that builds the archive. |
| `smoke` | `build` | Downloads the artifact, checks that the `.sha256` file is the build output and that `sha256sum -c` passes, then `make rewrite-release-smoke` boots the unpacked archive under `/wien/`. |
| `publish` | `prepare`, `qa`, `build`, `smoke` | Runs only for tag refs, in the environment `release`, and is the only job with `contents: write`. Downloads the same artifact, compares its SHA-256 and `.sha256` file with the `sha256` output of `build`, runs `verify.sh` against the tagged commit, writes the notes with `docker/rewrite/release/release-notes.sh` and runs `gh release create --verify-tag`. It fails if a release for the tag exists, so published bytes are never replaced. |

Every other job has `contents: read` only, every checkout uses `persist-credentials: false`, and every action is
pinned by its full commit SHA. If any job fails, `publish` does not run. The archive bytes come from one build
on GitHub Actions; `smoke` and `publish` use those bytes (artifact) and compare the digest, they do not rebuild.

### Release notes

`docker/rewrite/release/release-notes.sh VERSION COMMIT SHA256 RUN_URL` writes the notes: version, the full
40-hex commit, the SHA-256 of the archive, the link to the workflow run, and the status lists of `paritaet.md`
section 7.6: the excluded matrix rows (`PAR-EXCL-*`) and all open points (`O-*` and further open items), each
marked "open, not passed" and the blockers marked "blocker". It reads the current `paritaet.md` and fails if
the IDs or blockers of 7.6 differ from the tables in sections 6 and 9, so the notes follow the matrix.
Try it locally:

```
docker/rewrite/release/release-notes.sh 1.2.3 "$(git rev-parse HEAD)" "$(printf '0%.0s' {1..64})" https://example.org/run
```

`make rewrite-release-selftest` also tests the tag check and the notes (`docker/rewrite/release/publish-selftest.sh`).

### Evidence

* Workflow run: repository → Actions → "Rewrite Release" → the run for the tag (the notes link it).
* Assets: repository → Releases → `vX.Y.Z` (`https://github.com/<owner>/<repo>/releases/tag/vX.Y.Z`).
* Commit: in the release notes, in `REVISION` inside the archive and as the tag target
  (`git rev-parse vX.Y.Z^{commit}`). All three must be the same.

Status for #10 (**open, not passed**; also listed in `paritaet.md`, section 7.6):

* No `v*` tag has been pushed yet. The link to a green release run, the download assets and the released commit id
  are still missing. Maintainer step: push the first tag on `main` and add the three items here.
* The test run against the original schema dump (`REWRITE_SCHEMA_FILE`, see `teststack.md`) was not done for #10.
  Maintainer step in an environment that is authorised to hold the dump: `REWRITE_SCHEMA_FILE=… make rewrite-down rewrite-test`.

### Maintainer steps (open)

These settings are outside the repository files. The workflow does not depend on them to run, but without them
the publish rights are weaker than intended. They are **open** until a maintainer sets them in the GitHub settings:

* **Tag ruleset for `v*`** (Settings → Rules → Rulesets, target tags `v*`): restrict creation, update and
  deletion to maintainers, block force pushes. Then only maintainers can start a release, and a published tag
  cannot move.
* **Environment `release`** (Settings → Environments): add required reviewers, allow deployments only from tags
  `v*` (deployment branch and tag rule), optionally forbid self-review. GitHub creates the environment without
  protection on the first run if it does not exist.
* **Actions permissions** (Settings → Actions → General): default `GITHUB_TOKEN` permissions "read repository
  contents"; do not let Actions create or approve pull requests; allow only GitHub-owned actions (or
  the pinned ones); require approval for workflows from fork pull requests.
* Optionally **immutable releases** (Settings → General → Releases), so release assets cannot change after publishing.
