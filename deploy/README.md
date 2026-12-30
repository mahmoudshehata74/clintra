# Single VPS operator reference

This kit targets one x86_64 or arm64 Ubuntu 24.04 server. nginx serves the
static PWA and sends API and panel requests directly to separate PHP-FPM
pools. PostgreSQL 16 binds to localhost. The server clock stays in UTC.

## Oracle Cloud

Choose the tenancy home region carefully: it cannot be changed, and Always
Free compute resources are available only in that region. `eu-frankfurt-1`
(Germany Central) is an EU choice. Create a `VM.Standard.A1.Flex` instance
with **2 OCPU and 12 GB RAM total** and a 100 GB boot volume. This stays
within the current Always Free A1 allowance and 200 GB combined block-volume
allowance; A1 usage above the free allowance is billed on a PAYG tenancy.
Select the Canonical Ubuntu 24.04 **aarch64** image. Add ingress rules for
TCP 80 and 443 to the VCN Security List, alongside SSH on TCP 22.

First connect with `ssh ubuntu@SERVER_IP`, then run `sudo -i` and follow the
normal bootstrap steps below. Bootstrap takes SSH keys from the sudo caller
(`ubuntu`), removes Oracle's forced-command key options, checks the resulting
`clintra` keys and effective sshd settings, and prints the command for a
second-session login test. It migrates Oracle's persistent iptables rules to
UFW while keeping SSH open. The migration saves Oracle's `OUTPUT` and
`InstanceServices` rules in UFW's boot-loaded `before.rules` (and
`before6.rules` where applicable), translating `OUTPUT` rules into
`ufw-before-output` so reloads cannot append duplicate built-in rules.
It then checks the live link-local jump.
Keep the first session open until the second `clintra` login succeeds.

[Always Free resources](https://docs.oracle.com/en-us/iaas/Content/FreeTier/freetier_topic-Always_Free_Resources.htm),
[home region](https://docs.oracle.com/en-us/iaas/Content/Identity/regions/managingregions.htm),
[EU regions](https://docs.oracle.com/en-us/iaas/Content/General/Concepts/regions.htm),
[Ubuntu images](https://docs.oracle.com/en-us/iaas/images/ubuntu-2404/index.htm),
[VCN Security Lists](https://docs.oracle.com/en-us/iaas/Content/Security/Reference/configuration_tasks.htm).

## First setup

1. Point `app`, `api`, and `admin` DNS names at the VPS. Create a private
   Backblaze B2 bucket and a restricted application key for it. Use the
   bucket's S3 endpoint and region in the config.
2. Copy `deploy/config.example` to `/etc/clintra/clintra.conf` as root,
   set its values, and use mode `0644`. Keep all actual secrets out of git.
3. Run `bash deploy/bootstrap.sh` as root from a checkout of `main`. The script checks
   Ubuntu and root, creates accounts, installs packages, provisions the
   production roles, configures pgBackRest, makes the first full backup,
   obtains TLS certificates, and enables timers. It prompts without echo for
   the B2 credentials. Record the one-time printed backup passphrase and
   PANEL_TOTP_KEY offline.
4. Open a second SSH session as `clintra` and verify its sudo access before
   closing the root session. In that second session run
   `/opt/clintra/deploy/deploy.sh main` (or an immutable SHA from `main`).
5. Run `sudo /srv/clintra/current/deploy/selftest.sh`. Resolve every FAIL
   before onboarding a clinic. Create the first panel account using the
   API CLI environment and `php artisan clintra:admin:create` (it asks for
   PANEL_TOTP_KEY without echo). Add further admins from the panel
   (المسؤولين): each gets a one-time enrolment link.

A host bootstrapped before N-8 has no PANEL_TOTP_KEY and `deploy.sh`
refuses to run: once, as root, run `bash deploy/panel-totp-key.sh install`,
store the printed key offline, then deploy. `deploy.sh` checks the key
decrypts every stored seed before the switch and encrypts seeds still in
clear after it. Do not `--rollback` across that release: the older panel
sends no key and admins could not sign in. Rotate the key with
`bash deploy/panel-totp-key.sh rotate` (root); it prints the new key once.
Backups taken before a rotation hold the seeds under the old key, and
backups from before N-8 hold them in clear: if such a backup is exposed,
reset every admin's TOTP (`clintra:admin:reset-totp`).

A host bootstrapped before phases 2 and 4 has none of their database roles
(`clintra_jobs`, `clintra_forms`, `clintra_links`, `clintra_admin_features`
and the worker's login `clintra_worker`) and `deploy.sh` refuses to run: once, as root, from
a checkout of the release that brings them (`$BASE/source` after a
`git pull`, say), run `bash deploy/feature-roles.sh install`. It creates
the worker's password (`/etc/clintra/secrets/db-worker`) and the five roles
through `api/scripts/provision-feature-roles.sql`, changing no existing role
or password, and prints the new password once: store it offline with the
other database passwords, then deploy.

Completed bootstrap is safe to repeat; it keeps existing keys and passwords.
An incomplete run that already made a B2 backup stops for recovery review.
Review changes to `/etc/clintra/clintra.conf` and generated environment
files manually; rerunning bootstrap never rotates secrets. Any deployment
failure before the symlink switch leaves the current release active. A
post-switch preflight or smoke failure is visible as a nonzero exit and
requires immediate rollback or correction.
After the first deploy, use `/srv/clintra/current/deploy/` for `deploy.sh`,
`selftest.sh`, and `restore-rehearsal.sh`. The initial `/opt/clintra/deploy/`
copy is not updated by releases; `deploy.sh` prints the kit path it runs.

## Release operations

Run `deploy.sh <git-ref>` as `clintra` for a new release. It installs
locked dependencies, builds the web client against `https://API_HOST/api`,
takes an incremental backup before migrations and another after them, runs plain owner migrations, creates separate
HTTP and CLI configuration caches, and switches `current` atomically. The
five newest release directories are retained. Run `deploy.sh --rollback`
as `clintra` to switch back to `previous`; it does not reverse database
migrations. Migrations must therefore stay backward-compatible with the
previous release. One that changes a database function's signature (as
000086 did for three panel actions) is not: the release still live answers
those calls with errors from the migration until the switch, a few seconds
later, and after a `--rollback` until the next deploy. Prefer adding a new
signature and dropping the old one a release later; otherwise deploy such a
release when nobody is using the panel. Do not use `migrate:fresh`, `db:wipe`, DROP, or TRUNCATE
against the production `clintra` database.

On the API and panel hosts nginx passes only `/index.php` (the front
controller) to PHP-FPM; any other `.php` path answers 404.
`nginx/clintra-http.conf` (installed into `/etc/nginx/conf.d`) turns
`server_tokens` off, so no response names the nginx version. Like the site
templates, it reaches an existing host only when bootstrap is rerun.
`test-nginx.sh` serves the three templates in a real, unprivileged nginx and
checks these rules and the security headers (CI runs it).

The API nginx host and PHP-FPM pool accept request bodies up to 16 MiB.
Sync pushes are bounded to 200 operations and 2 MiB by the client; the API
validates a maximum of 500 operations per request.

The API CLI environment is `/etc/clintra/secrets/api-cli.env`, readable
only by root and `clintra`. The two HTTP environments hold only their
respective app credentials and keys. FPM workers cannot read the owner
password, B2 keys, or pgBackRest passphrase. Each process uses its own
configuration, route, and view cache paths; the CLI configuration cache is
mode `0600`.
Both apps use 14-day daily logs in their shared storage: FPM writes
`storage/logs/http-YYYY-MM-DD.log`, while CLI commands and the scheduler
write `storage/logs/cli-YYYY-MM-DD.log` under their respective app paths.

## Backups and recovery

pgBackRest uses stanza `clintra` and B2 S3 path style under `/clintra`.
Production PostgreSQL sets `archive_timeout = 60s`, including after real
recovery. With healthy WAL archiving, total server loss can lose about one
minute of the most recent writes in the worst case. Restore on Hetzner with
`bootstrap.sh --recover` when the Oracle server is lost.
Friday 01:00 UTC is a full backup; the other days at 01:00 UTC are
differential; deployment makes an incremental backup. Four weekly full
backup sets are retained. `pgbackrest-check.timer` checks the stanza
daily. `clintra-restore-rehearsal.timer` restores monthly into an isolated
scratch cluster on port 5499 and logs PASS/FAIL in
`/var/log/clintra/restore-rehearsal.log`. Run it manually with
`sudo /srv/clintra/current/deploy/restore-rehearsal.sh`.

The backup encrypts on the client using AES-256-CBC. The B2 key and
passphrase are separate secrets. Keep the passphrase, B2 application key,
database passwords, both APP_KEY values and PANEL_TOTP_KEY in an offline password manager.
Physical pgBackRest backups include PostgreSQL roles, but a new host still
needs the original role passwords in the API and panel environment files.
Keep the provisioning scripts with the recovery bundle. Losing the cipher
passphrase makes the backups unrecoverable.

### Recover onto a fresh Ubuntu 24.04 server

Power off the old server before starting real recovery. Set DNS and prepare
`/etc/clintra/clintra.conf` exactly as for first setup. Use a `main` checkout
of the same release family. On the new server, run
`bash deploy/bootstrap.sh --recover` as root. Before it stops PostgreSQL and
restores, type exactly `the old server is powered off` at its prompt. Any
other response stops recovery. The script also prompts without echo for
the four original database role passwords (`clintra_owner`, `clintra_app`,
`clintra_admin_app`, `clintra_worker`), both original `APP_KEY` values,
PANEL_TOTP_KEY (checked against the restored admin seeds),
the pgBackRest cipher passphrase, and the B2 application key ID and secret.
Have every value in the offline password manager before starting. For a
point-in-time restore, use
`bash deploy/bootstrap.sh --recover --target '2026-12-04T08:00:00Z'`
with the required UTC time. Without `--target`, recovery replays through
the latest archived WAL. The script checks the B2 backup before stopping
PostgreSQL, preserves the fresh empty cluster as a `main.pre-recovery-*`
directory, restores the main cluster, starts it, runs `pgbackrest check`,
and completes PHP-FPM, nginx, TLS and timers. Leave the preserved empty
cluster alone until the recovered service is verified. Then deploy from
`main` and run `sudo /srv/clintra/current/deploy/selftest.sh`.

### Drill recovery while production stays live

1. Create a separate, throwaway Ubuntu 24.04 VPS. Keep production DNS pointed
   at the production server. Create a **separate read-only B2 application key**
   restricted to the backup bucket and keep its ID and secret for this drill.
   The drill never uses the production write-capable B2 key.
2. Clone the same `main` release, create `/etc/clintra`, copy
   `deploy/config.example` to `/etc/clintra/clintra.conf`, and edit the
   hostnames, repository URL and B2 bucket settings to match production.
   Have the original database passwords, both `APP_KEY` values,
   PANEL_TOTP_KEY and the pgBackRest passphrase offline. Run `bash deploy/bootstrap.sh --recover --drill`
   as root. Enter the separate read-only B2 key when prompted.
3. Bootstrap restores the backup with archiving off, verifies `SHOW
   archive_mode` is `off`, creates self-signed TLS certificates, and marks
   `/etc/clintra/.drill`. It does not install the Clintra scheduler or backup
   timers, run `pgbackrest check`, or contact Let's Encrypt. The marker also
   makes `deploy.sh` skip both incremental backups and use local HTTPS smoke
   checks, even if someone supplied a write-capable B2 key by mistake.
4. In a second SSH session as `clintra`, deploy the same `main` release with
   `/opt/clintra/deploy/deploy.sh main`. Run
   `sudo /srv/clintra/current/deploy/selftest.sh`. It must print
   `DRILL server — backups disabled` and PASS for disabled timers and
   `archive_mode off`. Compare read-only row counts against the recorded
   production counts from the backup window:

   ```sh
   for table in organizations patients visits payments; do
       sudo -u postgres psql -XAt -d clintra -c "SELECT '$table', count(*) FROM $table"
   done
   ```

5. Record the restore result and delete the throwaway VPS after inspection.
   Never redirect production DNS to the drill server.

Normal bootstrap refuses an existing readable B2 backup when this server
has no bootstrap marker, including a backup from another PostgreSQL system
identifier. Use `--recover` with the original offline secrets. A failed
B2 inspection also stops bootstrap rather than creating a new stanza.

Backblaze documents the endpoint as `s3.<region>.backblazeb2.com` and the
path form as `/bucket`. pgBackRest documents `repo-s3-uri-style=path`,
the region/endpoint options, and client-side cipher behavior:
[Backblaze S3 API](https://www.backblaze.com/apidocs/introduction-to-the-s3-compatible-api),
[pgBackRest configuration](https://pgbackrest.org/configuration.html).

## Operations

Inspect `systemctl status` for nginx, php8.3-fpm, postgresql, fail2ban,
the scheduler and backup timers. Check `journalctl -u` for the failing unit,
`nginx -t` before any reload, `sudo -u postgres pgbackrest --stanza=clintra
info`, TLS validity, free disk, and `selftest.sh`. The background worker
runs as `clintra-worker@reviews.service` (`php artisan clintra:work reviews`,
one instance per queue), restarted by every deploy; `journalctl -u
clintra-worker@reviews` shows it, and `selftest.sh` checks it is active and
logs in as `clintra_worker` with the job functions. Laravel's own queue is
not used.

The visit review (AI.md) stays off everywhere until both are set: in
`/etc/clintra/secrets/api-http.env`, `api-cli.env` and `api-worker.env`,
`REVIEW_ENABLED=true` and `REVIEW_MODEL=<model>`; in
`/etc/clintra/secrets/api-worker.env` alone (root and `clintra` only)
`REVIEW_PROVIDER_KEY=<key>`. `REVIEW_ENABLED=false` in any of them is the kill
switch: the API asks nothing and the worker sends nothing it still holds.

Each release caches its config when it is deployed, so an edit to these env files does nothing on its own: restarting
the services keeps the old cache, and deploying the same commit again exits as "Already active". After any edit (a
switch turned on or off, a rotated key), run `sudo bash deploy/recache.sh` from the active release's checkout: it
rebuilds the API's CLI, worker and HTTP config caches, reloads PHP-FPM and restarts both workers.

Automatic messages (P9) stay off until set: a Meta app with WhatsApp Cloud API, a phone number, and two approved
templates (confirmation and reminder) whose body takes six parameters in this order — clinic, day, time, doctor,
clinic phone, confirmation link. In `api-cli.env`, `api-http.env` and `api-worker.env`: `MESSAGES_ENABLED=true`,
`WHATSAPP_GRAPH_VERSION`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_TEMPLATE_CONFIRMATION`, `WHATSAPP_TEMPLATE_REMINDER`
(`MESSAGES_LINK_BASE` is the app's address already). In `api-worker.env` alone `WHATSAPP_TOKEN`; in `api-http.env`
alone `WHATSAPP_APP_SECRET` and `WHATSAPP_VERIFY_TOKEN` (the webhook, `https://$API_HOST/api/webhooks/whatsapp`).
The worker runs as `clintra-worker@messages`. Then `recache.sh` (above), and each clinic is turned on from the panel.

The live turn's automatic messages (TURN.md part 4) are a third switch in the panel, off by default, with three more
approved templates, each optional: a kind without its template is never sent, the others are.
`WHATSAPP_TEMPLATE_TURN_LINK` (clinic, doctor, time or "نمرتك 7", clinic phone, link),
`WHATSAPP_TEMPLATE_TURN_NEAR` (clinic, doctor, how many ahead, "حوالي 7:20 م" or "قريب", link, clinic phone) and
`WHATSAPP_TEMPLATE_DOCTOR_LATE` (clinic, doctor, the delay in minutes, "حوالي 8:00 م" or "قريب", link), in the same
three env files. Existing hosts add these lines by hand. The late template's body, in the app's own wording, which fits a
doctor of either sex: "{{1}}: فيه تأخير النهارده حوالي {{3}} دقيقة عند {{2}}. دورك بقى {{4}}، متستعجلش. تابع دورك من هنا:
{{5}}".
`MESSAGES_ENABLED=false` and `recache.sh` is the kill switch.  Hosts
bootstrapped before this kit have no `api-worker.env` and no `REVIEW_*`
lines: create the file as bootstrap.sh does (mode 640, `root:clintra`) and
add the lines by hand, then deploy.
