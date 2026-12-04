# Single VPS operator reference

This kit targets one x86_64 or arm64 Ubuntu 24.04 server. nginx serves the
static PWA and sends API and panel requests directly to separate PHP-FPM
pools. PostgreSQL 16 binds to localhost. The server clock stays in UTC.

## First setup

1. Point `app`, `api`, and `admin` DNS names at the VPS. Create a private
   Backblaze B2 bucket and a restricted application key for it. Use the
   bucket's S3 endpoint and region in the config.
2. Copy `deploy/config.example` to `/etc/clintra/clintra.conf` as root,
   set its values, and use mode `0644`. Keep all actual secrets out of git.
3. Run `bash deploy/bootstrap.sh` as root from a checkout. The script checks
   Ubuntu and root, creates accounts, installs packages, provisions the
   production roles, configures pgBackRest, makes the first full backup,
   obtains TLS certificates, and enables timers. It prompts without echo for
   the B2 credentials. Record the one-time printed backup passphrase offline.
4. Open a second SSH session as `clintra` and verify its sudo access before
   closing the root session. Run `sudo -iu clintra` and then
   `/opt/clintra/deploy/deploy.sh feat/deploy-kit` (or an immutable SHA).
5. Run `sudo /srv/clintra/current/deploy/selftest.sh`. Resolve every FAIL
   before onboarding a clinic. Create the first panel account using the
   API CLI environment and `php artisan clintra:admin:create`.

The bootstrap is safe to repeat; it keeps existing keys and passwords.
Review changes to `/etc/clintra/clintra.conf` and generated environment
files manually; rerunning bootstrap never rotates secrets. Any deployment
failure before the symlink switch leaves the current release active. A
post-switch preflight or smoke failure is visible as a nonzero exit and
requires immediate rollback or correction.

## Release operations

Run `deploy.sh <git-ref>` as `clintra` for a new release. It installs
locked dependencies, builds the web client against `https://API_HOST/api`,
takes an incremental backup before migrations and another after them, runs plain owner migrations, creates separate
HTTP and CLI configuration caches, and switches `current` atomically. The
five newest release directories are retained. Run `deploy.sh --rollback`
as `clintra` to switch back to `previous`; it does not reverse database
migrations. Migrations must therefore stay backward-compatible with the
previous release. Do not use `migrate:fresh`, `db:wipe`, DROP, or TRUNCATE
against the production `clintra` database.

The API CLI environment is `/etc/clintra/secrets/api-cli.env`, readable
only by root and `clintra`. The two HTTP environments hold only their
respective app credentials and keys. FPM workers cannot read the owner
password, B2 keys, or pgBackRest passphrase. Each process uses its own
configuration, route, and view cache paths; the CLI configuration cache is
mode `0600`.

## Backups and recovery

pgBackRest uses stanza `clintra` and B2 S3 path style under `/clintra`.
Friday 01:00 UTC is a full backup; the other days at 01:00 UTC are
differential; deployment makes an incremental backup. Four weekly full
backup sets are retained. `pgbackrest-check.timer` checks the stanza
daily. `clintra-restore-rehearsal.timer` restores monthly into an isolated
scratch cluster on port 5499 and logs PASS/FAIL in
`/var/log/clintra/restore-rehearsal.log`. Run it manually with
`sudo /srv/clintra/current/deploy/restore-rehearsal.sh`.

The backup encrypts on the client using AES-256-CBC. The B2 key and
passphrase are separate secrets. Keep the passphrase, B2 application key,
database passwords, and both APP_KEY values in an offline password manager.
PostgreSQL roles are cluster objects: keep their provisioning scripts and
credentials with the recovery bundle. Losing the cipher passphrase makes
the backups unrecoverable.

Backblaze documents the endpoint as `s3.<region>.backblazeb2.com` and the
path form as `/bucket`. pgBackRest documents `repo-s3-uri-style=path`,
the region/endpoint options, and client-side cipher behavior:
[Backblaze S3 API](https://www.backblaze.com/apidocs/introduction-to-the-s3-compatible-api),
[pgBackRest configuration](https://pgbackrest.org/configuration.html).

## Operations

Inspect `systemctl status` for nginx, php8.3-fpm, postgresql, fail2ban,
the scheduler and backup timers. Check `journalctl -u` for the failing unit,
`nginx -t` before any reload, `sudo -u postgres pgbackrest --stanza=clintra
info`, TLS validity, free disk, and `selftest.sh`. No queue worker is
configured: the current API and panel have no queued jobs, notifications,
or queued mail dispatches. Recheck this when adding such features.
