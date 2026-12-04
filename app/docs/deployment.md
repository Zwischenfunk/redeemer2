# Deployment: install a release and switch back

Applies to issue #11. This guide is for the person who runs the server. You do not need programming skills.
You copy the commands in the grey boxes and check the results against the lists.

There are three parts:

1. **[One-time server setup](#1-one-time-server-setup)**: done once, before the first release (and checked again
   before the cutover).
2. **[Release switch](#2-release-switch)**: done for every new release: download two files, run one command, tick
   the smoke checklist.
3. **[Rollback](#3-rollback)**: one command that switches back to the release before.

On the server you never run Composer, Node, database migrations or test data. A release is the file
`redeemer-VERSION.tar.gz` with its checksum file `redeemer-VERSION.tar.gz.sha256` (see [release.md](release.md)).
The tool `redeemer-deploy` checks it, unpacks it next to the running release and switches only when everything is
ready. Your existing data (database, LDAP) is not changed by an install; the schema stays as it is.

Status: the procedure is demonstrated only in the isolated test stack ([section 5](#5-demonstration)). **No server
has been set up and no operator approval is given yet** ([section 4](#4-before-the-cutover-owners-and-approvals)).

## Words used in this guide

| Word | Meaning |
|---|---|
| Release | One version of Redeemer, unpacked in its own directory `/srv/redeemer/releases/<version>-<commit>/`. |
| Active release | The release that the web server serves. The link `/srv/redeemer/current` points to it. |
| Previous release | The release that was active before. The link `/srv/redeemer/previous` points to it; a rollback goes there. |
| External configuration | The file `/etc/redeemer/redeemer.env` with passwords and addresses. It is never inside a release. |
| Commit id | 40 characters `0-9a-f` that identify the exact source of a release. The release notes show it. |

## 1. One-time server setup

The examples use Debian 13 with nginx and PHP 8.4 from Debian, the PHP-FPM user `www-data`, and these paths.
If you use other paths, change them in every file of this section the same way.

| Path | Owner, mode | Purpose |
|---|---|---|
| `/usr/local/sbin/redeemer-deploy` | `root`, `0755` | The installer (one file). |
| `/srv/redeemer/` and `/srv/redeemer/releases/` | `root`, `0755` | Releases and the links `current`, `previous`. Only root (sudo) writes here. |
| `/etc/redeemer/redeemer.env` | `root:root`, `0600` | External configuration (secrets). |
| `/var/lib/redeemer/sessions/` | `www-data`, `0700` | PHP sessions (logins). They stay valid across a release switch. |
| `/srv/redeemer/releases/<release>/var/` | `www-data` | Cache of one release. The installer creates it. |

### 1.1 Packages

PHP 8.4 must have the same extensions for the command line (used by the installer and cron jobs) and for PHP-FPM
(used by the web server). The old server lacked `pgsql` and `ldap` on the command line; the installer refuses to
continue until they are there.

```sh
sudo apt install nginx php8.4-fpm php8.4-cli php8.4-pgsql php8.4-ldap php8.4-intl php8.4-mbstring php8.4-opcache
php -m | grep -E '^(ctype|iconv|intl|ldap|mbstring|pdo_pgsql|Zend OPcache)$'
```

The second command must list all seven names.

### 1.2 Get the installer

`redeemer-deploy` is not inside the release archive: the tool that checks an archive must not come from that same
archive. Take it from the same release tag on GitHub (replace `vX.Y.Z` with the tag of the release you install):

```sh
curl -fLO https://raw.githubusercontent.com/Zwischenfunk/redeemer2/vX.Y.Z/docker/rewrite/deploy/redeemer-deploy
sudo install -o root -g root -m 0755 redeemer-deploy /usr/local/sbin/redeemer-deploy
```

The file is also in "Source code (tar.gz)" of every GitHub release, at `docker/rewrite/deploy/redeemer-deploy`.
Install it again in the same way when the release notes or this guide say that the installer changed.

### 1.3 Directories

```sh
sudo mkdir -p /srv/redeemer/releases /etc/redeemer
sudo install -d -o www-data -g www-data -m 0700 /var/lib/redeemer/sessions
```

Debian deletes old PHP sessions only in its own session directory. Add a daily cleanup for this one
(`/etc/cron.d/redeemer-sessions`, logins older than one day are removed):

```
17 4 * * * root find /var/lib/redeemer/sessions -type f -name 'sess_*' -mmin +1440 -delete
```

### 1.4 External configuration

Create `/etc/redeemer/redeemer.env` (`sudo nano /etc/redeemer/redeemer.env`), then
`sudo chmod 0600 /etc/redeemer/redeemer.env`. One `KEY=value` per line, no spaces around `=`.
A value with quotes or backslashes (such as the JSON of `USER_ROLES`) goes in single quotes; the installer refuses
other forms because systemd would read them differently. All values below are **examples**; the real values come
from the owners in [section 4](#4-before-the-cutover-owners-and-approvals).

```sh
APP_ENV=prod
APP_DEBUG=0
APP_SECRET=<long random value, e.g. from: openssl rand -hex 32>
DATABASE_URL=postgresql://<db user>:<db password>@<db host>:5432/<db name>?serverVersion=13&charset=utf8
LDAP_URI=ldaps://<ldap host>:636
LDAP_ENCRYPTION=ssl
LDAP_BASE_DN=ou=users,dc=funkfeuer,dc=at
LDAP_SERVICE_DN=<service account DN>
LDAP_SERVICE_PASSWORD=<service account password>
MAILER_DSN=smtp://<relay host>:25
MAIL_FROM=<sender address>
MAIL_FROM_NAME=Funkfeuer Redeemer
PORTAL_URL=https://<host>/wien/
MEMBER_SUBSCRIBE_MAIL=1
USER_ROLES='{"admin":["Admin",1,"1"],"superuser":["Superuser",1,"2"]}'
SESSION_COOKIE_PATH=/wien/
SESSION_SAVE_PATH=/var/lib/redeemer/sessions
```

The meaning of each key is in [teststack.md](teststack.md) (table of environment variables). Rules that the
installer checks: `APP_ENV` is `prod`, `APP_DEBUG` is `0`, the keys above up to `SESSION_SAVE_PATH` are not empty,
and **`APP_CACHE_DIR` is not set** (each release keeps its own cache, so the previous release stays ready for a
rollback). `APP_LOG_DIR` is optional; if you set it, the directory must exist and be writable for `www-data`.
`SESSION_COOKIE_SECURE` stays unset (secure cookies, HTTPS only).

### 1.5 PHP-FPM

PHP-FPM gets the external configuration as environment through systemd. Create
`/etc/systemd/system/php8.4-fpm.service.d/redeemer.conf`:

```ini
[Service]
EnvironmentFile=/etc/redeemer/redeemer.env
```

Create the pool `/etc/php/8.4/fpm/pool.d/redeemer.conf`. `clear_env = no` passes the configuration to Redeemer;
other pools keep the default `clear_env = yes` and do not see it.

```ini
[redeemer]
user = www-data
group = www-data
listen = /run/php/redeemer.sock
listen.owner = www-data
listen.group = www-data
pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
clear_env = no
php_admin_value[expose_php] = Off
php_admin_value[date.timezone] = Europe/Vienna
php_admin_flag[log_errors] = on
```

Then:

```sh
sudo systemctl daemon-reload
sudo systemctl restart php8.4-fpm
```

Keep `opcache.validate_timestamps` at the Debian default (`1`). A release switch reloads PHP-FPM gracefully
(`systemctl reload php8.4-fpm`): running requests finish, new requests use the new release.

### 1.6 nginx under `https://<host>/wien/`

Copy [`docker/rewrite/deploy/nginx-redeemer.conf`](../../docker/rewrite/deploy/nginx-redeemer.conf) (same tag as the
installer) to `/etc/nginx/snippets/redeemer.conf`. Add the upstream in the `http` block, e.g. in
`/etc/nginx/conf.d/redeemer-upstream.conf`:

```nginx
upstream redeemer_fpm { server unix:/run/php/redeemer.sock; }
```

Include the snippet in the existing HTTPS `server` block of the host (TLS certificates stay as they are):

```nginx
include /etc/nginx/snippets/redeemer.conf;
```

Check and load: `sudo nginx -t && sudo systemctl reload nginx`. The snippet serves only `public/` of the active
release and passes the real release path to PHP (`$realpath_root`), so OPcache never mixes two releases.
The base path `/wien/` is the current assumption; it is open point O-3 ([section 4](#4-before-the-cutover-owners-and-approvals)).
If another reverse proxy is in front of this nginx, report it to the developers: Redeemer then needs the proxy
addresses as trusted proxies, which is not set up yet.

### 1.7 Cron and command-line jobs

The external configuration is readable only by root, and a plain `php bin/console` would neither see it nor know
the active release. For that reason `redeemer-deploy console` exists: it runs `bin/console` of the active release
as `www-data` with the external configuration only. Use it **only** for the jobs this guide or the release notes
name (today: the mailbox probe `app:mailbox:verify`, and later the reminder job of O-4 if it is rebuilt), not for
other console commands:

```sh
sudo redeemer-deploy console app:mailbox:verify <email>
```

In a cron file the user is `root`, e.g. `... root /usr/local/sbin/redeemer-deploy console <command>`. The old
`php verifymail.php` and `sendactivatemail.php` do not exist any more (open points O-4 and O-13).

### 1.8 Check the setup

After the first install ([section 2](#2-release-switch)) this shows the active release:

```sh
sudo redeemer-deploy status
```

## 2. Release switch

Do it at a time with few users. Have this guide and the release notes open.

1. **Download** both files of the release from the GitHub release page into one directory, e.g. your home directory:

   ```sh
   curl -fLO https://github.com/Zwischenfunk/redeemer2/releases/download/vX.Y.Z/redeemer-X.Y.Z.tar.gz
   curl -fLO https://github.com/Zwischenfunk/redeemer2/releases/download/vX.Y.Z/redeemer-X.Y.Z.tar.gz.sha256
   ```

2. **Install** with the commit id from the release notes (line "Commit"):

   ```sh
   sudo redeemer-deploy install redeemer-X.Y.Z.tar.gz <commit id from the release notes>
   ```

   Before it changes anything, the installer checks the checksum, the archive content, the commit id, the
   directories and their rights, the external configuration and PHP. Then it unpacks the release into
   `/srv/redeemer/releases/`, prepares its cache, switches `current` to it in one step, keeps the release before
   as `previous`, and reloads PHP-FPM. Running the same command again is safe: an active release is not
   installed twice.

3. **Read the last lines.** Success looks like:

   ```text
   redeemer-deploy: release X.Y.Z-0123456789ab is active (previous: ...)
   redeemer-deploy: PHP-FPM reloaded (systemctl reload php8.4-fpm)
   ```

   | Exit code (`echo $?`) | Meaning | What to do |
   |---|---|---|
   | 0 | Done, or the release was already active. | Go to the smoke checklist. |
   | 1 | Refused, `FAIL: ...` says why. **Nothing was switched; the active release is unchanged.** | Fix the cause (table below) and run the same command again. |
   | 2 | Wrong command. | Check the command against this guide. |
   | 3 | The new release is active, but the PHP-FPM reload failed. | Run `sudo systemctl reload php8.4-fpm`, then the smoke checklist. |

   | `FAIL:` message contains | Cause and fix |
   |---|---|
   | `checksum mismatch` | Damaged or wrong download. Download both files again. |
   | `cannot read the checksum file` | The `.sha256` file is missing next to the archive. |
   | `archive commit ... is not the expected commit`, `REVISION ...`, `entries ...`, `the archive has no ...` | The archive is not the published release or is damaged. Stop; tell the developers. |
   | `no write permission ... run the command with sudo` | Run it with `sudo`. |
   | `the PHP-FPM user cannot write to ...` | Fix the owner, e.g. `sudo chown www-data: /var/lib/redeemer/sessions`. |
| `... does not exist (see the one-time setup ...)`, `... is not a link` | Repeat the step of section 1.3. |
   | `/etc/redeemer/redeemer.env` (any message naming it) | Fix the line or key it names (section 1.4). |
   | `PHP CLI ...` (`not found`, `older than 8.4`, `has no extension ...`) | Install the packages of section 1.1. |
   | `another redeemer-deploy run is active` | Wait until the other run ends. |
   | `the cache warm-up of ... failed` | The release cannot start with this configuration; the output above it says why (e.g. a wrong value). |

4. **Smoke checklist** (in a browser, logged out first). Tick every line:

   - [ ] `https://<host>/wien/` shows the login form (fields "Nickname" and "Passwort", button "Anmelden").
   - [ ] Login with your own account works; the start page shows "Willkommen im Redeemer!".
   - [ ] Role check: an admin account sees the bar "Mitgliederverwaltung: Admin" with "Benutzer anlegen" and
         "Mitglieder suchen"; a normal member account does not see it.
   - [ ] Core read page: the menu entry "Benutzerdaten" opens the page "Benutzerdaten" with your nickname and
         "E-Mail-Adresse"; the menu entry "Nodes" opens the node list, and one node page opens.
   - [ ] One controlled write that the board approved before, with your own account only: on "Benutzerdaten"
         change one harmless field (e.g. "Ort"), click "Speichern", check the new value, set the old value back.
   - [ ] `sudo redeemer-deploy status` names the new release as `current`.

5. **Abort criteria.** Roll back at once ([section 3](#3-rollback)) if any of these happens after the switch:
   a page gives an error (500/502/503) or a blank page; nobody can log in; a page shows data of the wrong person;
   the profile write fails or saves something else; mails that should go out do not arrive (check after the
   write test, if it sends mail). Note the time and what you saw for the developers.

The previous releases stay in `/srv/redeemer/releases/`. Keep at least the active and the previous one. To free
space, delete an older one that `status` does not name as `current` or `previous`:
`sudo rm -rf /srv/redeemer/releases/<release>`.

## 3. Rollback

```sh
sudo redeemer-deploy rollback
```

switches `current` back to `previous` (and `previous` to the release you leave), then reloads PHP-FPM. Running it
again switches forward again. To go to a named release from `status`:

```sh
sudo redeemer-deploy rollback 1.2.3-0123456789ab
```

After a rollback, tick the smoke checklist again (without the write if it is not needed).

**What a rollback does not undo.** It only changes which program serves the pages. It does **not** undo:

- database writes made by the new release (members, nodes, devices, IP addresses, handovers);
- LDAP writes (passwords, new or deleted accounts, LDAP ids);
- mails that were sent (welcome, password reset, handover).

These stay as they are and the old release works with them. If the new release wrote wrong data, the database and
LDAP owners must repair it from their backups; the rollback state of database and LDAP is open point O-10.

## 4. Before the cutover: owners and approvals

The cutover from the old PHP system to this release must not happen before every line is answered and signed by
its owner. The O-numbers are the open points of the parity matrix ([paritaet.md](paritaet.md), section 9).
**All approvals are open, none is passed.**

| Topic | Question to answer | Owner | Status |
|---|---|---|---|
| External login callers (O-1, blocker) | Which programs call the login and read `X-Login-OK` without a browser session? | to be named | open |
| LDAP and TLS (O-2, blocker) | LDAP product, `LDAP_URI`/TLS mode, CA trust on the server, rights of the service account (search, change password, create, delete, set id). | to be named | open |
| Base path and proxy (O-3, blocker) | Is the public path `/wien/`? Is there a reverse proxy in front of nginx? | to be named | open |
| Database rights (O-8, blocker) | Database user of `DATABASE_URL` with the needed grants only; consumers of the views and the cron `update_lastseen` keep working; no schema change. | to be named | open |
| Mail operation (O-5, blocker) | Relay host of `MAILER_DSN`, sender `MAIL_FROM`, outgoing port 25/587 for the mailbox probe. | to be named | open |
| Rollback of data (O-10, blocker) | Backups of database and LDAP right before the cutover, and who restores them. | to be named | open |
| Reminder and probe jobs (O-4, O-13) | Does a cron job run `sendactivatemail.php` or `php verifymail.php`? It must be stopped or moved to `redeemer-deploy console`. | to be named | open |
| Maintenance without writes (O-14, blocker) | Can the old system stay available until the switch? If not: who shows a maintenance page without writes (e.g. nginx `return 503` for `/wien/`) during the cutover, and for how long? | to be named | open |
| One-time setup | Section 1 done and checked on the target server; first install of a release and smoke checklist passed. | to be named | open |

## 5. Demonstration

`make rewrite-deploy-demo` proves the procedure with the real download packages in the isolated test stack (no
production access, synthetic data only). It builds two release archives (`make rewrite-release`,
`DEPLOY_DEMO_VERSION_A`/`_B`, default `0.0.0-demo.a`/`0.0.0-demo.b`) if `dist/` does not have them, then
`docker/rewrite/deploy/demo.sh`:

* starts its own compose project `redeemer-deploy-demo` (`compose.rewrite.yaml` plus
  `docker/rewrite/deploy/compose.demo.yaml`; ports 18484 HTTP and 18485 Mailpit, both on `127.0.0.1`) with
  PostgreSQL, OpenLDAP and Mailpit of the test stack and a simulated target server: PHP-FPM 8.4 with
  `/srv/redeemer`, `/etc/redeemer/redeemer.env` ([`demo.env`](../../docker/rewrite/deploy/demo.env), synthetic) and
  the installer in `/usr/local/sbin`, plus nginx with the production snippet `nginx-redeemer.conf` unchanged;
* runs `redeemer-deploy` as root inside the server (`REDEEMER_RELOAD='kill -USR2 1'`, the graceful reload of the
  PHP-FPM main process in the container) and checks HTTP after each step. The demo nginx adds the header
  `X-Demo-Release-Root` with the release that served a request;
* tears the stack down (also on failure, after printing the logs).

Evidence of the run on branch `rewrite/11-installer` at commit `350d68e81919fa4f6a61a7a2301f9ca3ec15ba4a` (the
commit before this evidence was recorded): installer `redeemer-deploy` of that commit, both archives built locally
from that commit with `make rewrite-release`, both `verify.sh` OK, 46 checks `ok`, result `demo: OK`. In the same
state `make rewrite-lint` passed (including `deploy-selftest: OK`).

| Step | Result |
|---|---|
| One-time setup | `mkdir /srv/redeemer/releases`; sessions dir owned by `www-data`. |
| 1. Install A with the expected commit | `current -> releases/0.0.0-demo.a-350d68e81919`; login form 200, login 301 with `X-Login-OK: User=testuser; Id=3`, profile 200 with the member and the role group from the single-quoted `USER_ROLES`, asset 200, internal paths 404; served by A. |
| 2. Corrupt archive (one byte appended) | Refused: `checksum mismatch`; `current` and `releases/` unchanged; profile 200, served by A. |
| 3a. Session dir not writable (`chown root`, `chmod 755`) | Refused: `the PHP-FPM user cannot write to /var/lib/redeemer/sessions`; nothing changed; served by A. |
| 3b. Install without sudo (as `www-data`) | Refused: `no write permission on /srv/redeemer ...`; nothing changed; served by A. |
| 4. Install B while A serves | 63 of 63 requests in a loop during the install gave 200; requests before the switch served by A, after it by B; the login session from A stays valid on B; `previous -> A`. |
| 5. Re-install B | `release ... is already active; nothing to do`, no reload. |
| 6. Rollback | `current -> A`, `previous -> B`; profile and a new login work, served by A; `redeemer-deploy console` runs `bin/console` of A in `prod`. |
| 7. Named rollback to B, install of A again | B active and served; the install of A re-uses the unpacked tree and makes A active again. |

What the demo does **not** prove (**open, not passed**): it uses archives built locally with `make rewrite-release`
and the installer from the working tree. No `v*` tag exists yet, so these steps of the guide are not tried:

- downloading a real release asset and its `.sha256` from a GitHub release page (section 2, step 1);
- getting the installer and the nginx snippet from a tag URL (sections 1.2 and 1.6);
- the release notes as the source of the commit id (section 2, step 2).

Maintainer and operator step: after the first `v*` tag, repeat the install on a test server with the published
files and record the result here.

The demo is not part of the CI: it builds two archives with Composer, which takes minutes. The CI runs
`make rewrite-deploy-selftest` (part of `make rewrite-lint`): the installer on a simulated layout with synthetic
archives, a stub PHP and no Docker. It covers every refusal of section 2 (each leaves `current`, `previous` and
`releases/` unchanged), unsafe archives (a `..` segment, entries outside the one top-level directory, symbolic and hard links, a fifo;
only plain files and directories pass, so device files fail the same way; a wrong version or commit in `REVISION`), the lock, a failing cache warm-up, re-install, rollback and `console`.

## 6. Design notes (for developers)

* **Installer outside the archive.** The archive allowlist and `verify.sh` of #10 stay unchanged, and the program
  that checks an archive does not come from it. The operator takes the one file from the same tag.
* **Layout.** `releases/<version>-<commit12>/` per release; `current` and `previous` are relative links. The switch
  is `ln -sfn releases/<new> .current.new` plus `mv -T .current.new current` (one `rename`, atomic).
  All checks run before the first change; a failed install removes only the directory it created.
  A lock (`/srv/redeemer/.deploy.lock`) stops two runs at the same time.
* **Cache per release.** The cache is warmed in `releases/<release>/var/` with the external configuration
  (`bin/console cache:clear --env=prod`, as `www-data`, with only the variables of the env file). The compiled
  container holds absolute paths, so it is built in the final directory. A shared `APP_CACHE_DIR` would be
  overwritten while the old release still serves and would break a rollback, so the installer refuses it.
* **OPcache and the realpath cache.** nginx passes `$realpath_root/index.php`, the resolved release path, to
  PHP-FPM. OPcache and the realpath cache therefore key every file by its release directory: a request that started
  in the old release finishes there, new requests use the new release, and the graceful reload drops the old entries.
* **Configuration format.** systemd reads `/etc/redeemer/redeemer.env` for PHP-FPM; the installer reads it for the
  warm-up and `console` without a shell. Only values that both read the same way are accepted.
