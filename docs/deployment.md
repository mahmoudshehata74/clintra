# Deployment runbook

The chosen production path is the [single Ubuntu 24.04 VPS kit](../deploy/README.md).
The notes below explain the application contracts behind that kit.

## 1. Prepare the server

Install PHP 8.3+ with PostgreSQL and required Composer extensions,
Composer, PostgreSQL 16+, and the web package manager version pinned in
`web/package.json`. Serve `api/public` behind HTTPS. Restrict direct
access to the upstream PHP server and keep the PostgreSQL service private.
Use a separate CLI job environment for migration and scheduler credentials.

## 2. Create the database and production roles

As the PostgreSQL cluster administrator, create the production database.
Connect psql to that database and load `api/scripts/provision-roles.sql`.
Set the psql variables `owner_password` and `app_password` from the
deployment secret store before loading the file. The script can be
repeated. It creates all eight production roles, enforces their attributes,
assigns function roles to the owner, and grants schema access.
`clintra_auth` must exist before migrations.

```sql
CREATE DATABASE clintra;
\connect clintra
-- Set owner_password and app_password from your secret store in this
-- psql session, then execute the checked-in script.
\i api/scripts/provision-roles.sql
-- Set admin_app_password from your secret store in this psql session.
\i api/scripts/provision-admin-roles.sql
-- Set worker_password from your secret store in this psql session.
\i api/scripts/provision-feature-roles.sql
```

Run the separate admin-role script immediately after the base-role script
on the same target database. It creates the nine platform roles in design
6.1, grants the panel login CONNECT and disables parameter logging for it.
The required `admin_app_password` psql variable is never a literal in the
script. Existing roles, passwords, schema ownership and grants are left
intact. A repeat run does not rotate a previously created login's password.

Then run the feature-role script on the same database. It creates the four
function owners of phases 2 and 4 (`clintra_jobs`, `clintra_forms`,
`clintra_links`, `clintra_admin_features`, `NOLOGIN BYPASSRLS`, members of `clintra_owner`)
and the background worker's login, `clintra_worker` (`LOGIN NOBYPASSRLS
NOINHERIT`, parameter logging off, `CONNECT` and nothing beyond what
`PUBLIC` holds), from the required `worker_password` psql variable
(`docs/design-phase-2-4.md`, "Database roles"). The script keeps its own
statements out of the server log, and stops when an existing role's
attributes differ from these. Migrations that create their functions need
these roles: a server bootstrapped before them gets them once from
`deploy/feature-roles.sh install` (`deploy/README.md`), and `deploy.sh`
refuses to deploy until they exist.

The production cluster excludes `clintra_fixtures`. Keep test data and the
`clintra_test` database on the development or test cluster.

## 3. Configure the API environment

Set `APP_ENV=production`, `APP_DEBUG=false`, an HTTPS `APP_URL`, and a
stable secret `APP_KEY`. Configure `DB_CONNECTION=pgsql`,
`DB_USERNAME=clintra_app`, `DB_PASSWORD`, `DB_HOST`, `DB_PORT`, and
`DB_DATABASE`. `DB_APP_PASSWORD` can supply `DB_PASSWORD` through the
example environment's interpolation.

In the CLI environment also configure `DB_OWNER_USERNAME=clintra_owner`
and `DB_OWNER_PASSWORD`. Set `CORS_ALLOWED_ORIGINS` to the exact HTTPS
web origins. Leave fixture credentials unset.

## 4. Install and migrate

Run `composer install --no-dev --optimize-autoloader` from `api`.
Apply migrations with `php artisan migrate --database=pgsql_owner --force`
from the CLI environment. Run `php artisan config:cache` after the
environment is complete. Preserve distinct cached configuration per process
environment so HTTP workers do not inherit the CLI credentials.

## 5. Configure and verify the scheduler

Enable `clintra-scheduler.timer`, which runs `schedule:run` every minute as
`clintra` with the API CLI environment.

Run it under the CLI environment. Laravel invokes
`clintra:enforce-ready-identity` and `clintra:prune-proof-nonces` every
minute using `pgsql_owner`, and `clintra:prune-expired-cache` hourly, which
deletes expired rows of the database cache and its locks.
Verify the host job runs, then set `SCHEDULER_CONFIGURED=true` in the
environment used by preflight and refresh its cached config. Preflight
checks this operator declaration and the Laravel schedule definition.
Inspect the host job history to verify actual executions.

## 6. Run preflight

Run `php artisan clintra:preflight` in the release environment. It uses
read-only queries and prints one PASS or FAIL line per check. Its exit
code is zero when every check passes. Resolve failures before releasing
traffic. It checks role attributes and memberships, the app's actual
database login, fixture-role exclusion, forced tenant RLS, migration state,
scheduler configuration, HTTPS, debug mode, CORS origins, proof headers,
explicit trusted-proxy configuration, `APP_ENV=production` (which also rules
out the local-only `X-Membership-Id` bridge), the isolation probe being off,
the absence of unused framework routes (`sanctum/`, `storage/`), and
PostgreSQL logging no bind parameters (`log_parameter_max_length` and
`log_parameter_max_length_on_error` are 0; bootstrap and every deploy set
them).

## 7. Back up and rehearse a restore

Take a pgBackRest incremental backup before each release and enable the host's
automated full and differential backups. Store the role passwords and `APP_KEY` separately.
Restore into an isolated scratch cluster with the production roles, run
`clintra:preflight` against it, and verify a real scoped read and clinic
provisioning. Record the restore date, backup ID, and results. The detailed
backup and retention procedure below applies.

## 8. Build and publish the web client

In `web`, install with `pnpm install --frozen-lockfile`. Set
`VITE_API_BASE_URL=https://api.example.com/api` to the production API
base URL and run `pnpm run build`. The VPS nginx app host serves `web/dist`
with SPA fallback. Configure the API's CORS origin to that exact HTTPS origin.

The app host sends a strict Content-Security-Policy
(`web/src/contentSecurityPolicy.ts`, repeated in
`deploy/nginx/app.conf.template`): only the app's own scripts and styles, no
inline script (the pre-paint appearance script is `web/public/appearance.js`),
and network access to this origin and `https://API_HOST` only. A web build
whose API is on another host needs that origin in the template's
`connect-src`; `web/tests/contentSecurityPolicy.test.ts` keeps the template and
the source equal. The browser tests run under the same policy and fail on any
violation. `deploy.sh` does not touch nginx: an existing host picks up a
changed template only when bootstrap is rerun, which is safe on a completed
host (deploy/README.md).
The API host answers with `default-src 'none'`.

The Vercel project (`web/vercel.json`) is a demo only, not a deployment
path: it serves the app with no real API, and it will be deleted once the
VPS is live. It sends the same security headers and policy as the app host,
with `connect-src 'self'` because the demo talks to no API origin (the same
test keeps it equal to the source). Vercel's preview toolbar, which loads
scripts from another origin, is blocked by that policy.

## 9. Provision the first organization and device

From the CLI environment run `php artisan clintra:provision`. Record
the organization and location IDs and deliver the displayed device code
through the established clinic onboarding process. The clinic starts with
identity enforced, so be there with the owner for the first device: open
the web app, enter the owner's phone and device code, and the owner
chooses a username, a password and a four-digit PIN on "إنشاء حسابك". The
screen shows the username once more; the owner keeps username and
password. Every later device is registered with its own code
(`php artisan clintra:mint-activation-code ORG_ID LOCATION_ID`) and the
owner signs in on it with that username and password. Until the first
device has created the account, any other device says the owner is still
setting it up from the first device.

If the first device is lost or cleared before the account exists, register
a replacement device with a new device code (above), then mint
an owner-recovery code
(`php artisan clintra:mint-activation-code ORG_ID LOCATION_ID --purpose=owner-recovery`,
valid 24 hours) and the owner uses "استرداد حساب مالك العيادة" on another
registered device. The same code covers a forgotten owner password.
`clintra:provision --legacy` provisions a clinic the older way (nothing
enforced, the owner's PIN asked by the CLI) for an installation whose
devices still run an older app.

## 10. Roll back a release

Run `deploy.sh --rollback` as `clintra` to switch to the previous release.
This changes the API, panel, and web artifacts together without changing
the database. Every migration must stay backward-compatible with that
previous release. The rollback command runs preflight; also verify a
scoped sync round trip before reopening traffic.

## Platform requirements and operational details

The single Ubuntu 24.04 VPS kit is the deployment path. Its nginx instance
terminates TLS and connects directly to the PHP-FPM pools. PostgreSQL listens
on localhost only.

## What the host must provide

- **PHP 8.3+** with `pdo_pgsql`/`pgsql` extensions (`api/README.md`).
- **PostgreSQL 16+.** A single database is enough — there is no
  multi-database requirement, only multiple *roles* connecting to the same
  one (below).
- **The Postgres roles**, created once by a superuser before anything else
  runs: `clintra_owner`, `clintra_app`, `clintra_rls`,
  `clintra_provision`, `clintra_mint`, `clintra_register`, `clintra_staff`,
  `clintra_auth` — every one of these is required in production; only `clintra_fixtures` is excluded
  (test/local-only, must never exist in a production database at all).
  Exact `CREATE ROLE`/`GRANT` statements are in `api/README.md`'s
  "Database setup" — this document doesn't repeat them, since they're
  literal SQL to run once, not something to translate into deployment
  config.
- **A way to run one-off commands against the database** — for the
  migration step and for `php artisan clintra:provision`/
  `clintra:mint-activation-code`/`clintra:revoke-device` afterward. These
  are CLI-only by design (`api/docs/rls.md`'s "One role per provisioning
  function") — nothing about them needs to be reachable over HTTP.

## Identity scheduler

Create all production roles, including `clintra_auth`, before running
migrations. The identity migrations create functions owned by that role.

Run `php artisan schedule:run` from the API directory every minute using
the production environment. Laravel schedules
`clintra:enforce-ready-identity` every minute. The command connects through
`pgsql_owner`, using `DB_OWNER_USERNAME=clintra_owner`,
`DB_OWNER_PASSWORD`, and the production `DB_DATABASE`. The web process
uses the separate `pgsql` connection as `clintra_app`.
The command activates organizations 30 days after the first owner password
when their readiness checks pass, and 7 days later whenever the owner account
itself is ready.

## Backups

The [single-VPS kit](../deploy/README.md) uses pgBackRest with a local PostgreSQL
16 cluster and an off-host Backblaze B2 S3 repository. The repository is
client-side encrypted with AES-256-CBC. It keeps four weekly full backup sets,
with daily differential and pre-deploy incremental backups. The archive command
ships WAL continuously. The monthly restore rehearsal proves backup readability,
API preflight, row-count bounds, and tenant isolation on a scratch cluster.

Keep the B2 application key ID and secret, pgBackRest cipher passphrase,
the original `clintra_owner`, `clintra_app`, and `clintra_admin_app` passwords,
and both Laravel `APP_KEY` values outside the server in an offline password
manager. The physical backup includes PostgreSQL roles and their password
hashes, but it does not recreate the application environment files on a new
host. Those files must use the original role passwords and keys after restore.
Keep the checked-in provisioning scripts and the server configuration values
with the recovery instructions. Losing the cipher passphrase makes the backups
unrecoverable. Follow [the fresh-server recovery procedure](../deploy/README.md#recover-onto-a-fresh-ubuntu-2404-server).
Run `sudo /srv/clintra/current/deploy/restore-rehearsal.sh`
after any major schema change and inspect its PASS/FAIL log.
## Migrations: a separate step, with credentials the running app never sees

`php artisan migrate --database=pgsql_owner` needs `clintra_owner`
credentials — the role that owns every table and can create/alter them.
The **running web process never needs this role for anything**: every
request-time query goes through the default `pgsql` connection,
authenticated as `clintra_app`, which owns nothing and is fully
RLS-bound (`api/docs/rls.md`'s "The two-role model"). Confirmed directly,
not assumed: `grep`ing `app/Http` and `app/Support/Sync` for any
`DB::connection('pgsql_owner')` call outside the three CLI commands turns
up nothing — no controller, middleware, or request-time code path ever
touches that connection.

**The practical implication for a deployment pipeline:** run migrations
as a distinct step — a release-phase hook, a one-off job, or a manual
command — that has `DB_OWNER_USERNAME`/`DB_OWNER_PASSWORD` in its
environment, then never again. The long-running app process (the one
actually serving `/api/*` traffic) should be configured with only
`DB_USERNAME=clintra_app`/`DB_APP_PASSWORD` — it has no legitimate reason
to ever hold owner credentials, and not giving them to it means a bug or
compromise in the request-handling process can't reach them either. Most
platforms with a "release phase"/"pre-deploy command" concept (distinct
from the long-running dyno/service/task) are built for exactly this
split; the specific mechanism depends on whichever host is chosen, but
the shape — migrate once, with owner creds, from a process the public
internet never talks to — doesn't.

**Clinical corrections (000040, 000041).** 000041 (completed-form guard)
may ship together with 000040 for the first production deploy; on a live
system, deploy it only after every device runs a web build with
corrections.

## Environment variables

**Application:**
- `APP_KEY` — generate with `php artisan key:generate`, once per
  environment; never share a key across environments.
- `APP_ENV=production`
- `APP_DEBUG=false` — **required.** With this set, the global exception
  handler (`bootstrap/app.php`) never includes an exception's message,
  only a fixed generic Arabic string; confirmed by
  `tests/Feature/ErrorHandling/GenericErrorResponseTest.php`, which
  forces a real uncaught exception and asserts the response contains
  neither the exception's own message, a class name, a file path, nor
  "SQLSTATE". `.env.example`'s `APP_DEBUG=true` is a *local dev* default
  only — it must not reach a real deployment.
- `APP_URL` — the API's own public URL.

**Database (the running app's own connection only — see above for why
owner credentials don't belong here at all):**
- `DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`
- `DB_USERNAME=clintra_app`, `DB_APP_PASSWORD`

**CORS:**
The proof headers must stay in allowed_headers; without them every signed request from the web origin fails its preflight once a clinic is enforced.

- `CORS_ALLOWED_ORIGINS` — comma-separated, the deployed web app's real
  origin(s). `http://localhost:5173`/`http://127.0.0.1:5173` are always
  allowed in addition, for local frontend development against a real
  deployed API — see `config/cors.php`.

**Not a backend variable, but easy to reach for out of habit:**
`VITE_API_BASE_URL` is read at *web app build time* (`web/.env.example`),
never by this API. Setting it here does nothing.

## HTTPS and reverse proxies

The VPS nginx instance terminates TLS and talks directly to PHP-FPM. Set
`TRUSTED_PROXIES` to a comma-separated list of explicit proxy IPs/CIDRs only
when a separate trusted proxy is introduced. Empty trusts none. `*` is
rejected. nginx must overwrite or discard client-supplied forwarded headers
before passing trusted headers to PHP. This protects request IP identity,
rate limits, scheme detection, and generated URLs.

The preflight check rejects wildcard and malformed proxy entries. A future
external load balancer requires an explicit range and an operator review of
its forwarding behavior.
## Rate limiting

- **`POST /api/devices/register`** and **`POST /api/support/exchange`**
  (no auth — the code they verify *is* the credential): limits inside the
  controllers, not a `throttle:` middleware (see `routes/api.php`'s comment
  for why a stacked middleware would shadow the endpoint's own `429`):
  - Per address, 5 failures per 15 minutes, cleared on success. An IPv4
    address is its own key; an IPv6 address is keyed by its /64, so one
    subscriber line cannot rotate through addresses; an IPv4-mapped IPv6
    address counts as its IPv4 address.
  - Per submitted code, 5 failures per 15 minutes. The cache key is an HMAC
    of the code under `APP_KEY` — never the code or its plain SHA-256 (the
    stored `code_hash`), since the `cache` table is readable by
    `clintra_app` and lands in backups. Owner recovery keys its code the
    same way.
  - A global cap across every caller, 60 requests per minute per endpoint
    by default (`REGISTRATION_GLOBAL_PER_MINUTE`,
    `SUPPORT_EXCHANGE_GLOBAL_PER_MINUTE`). Only requests the per-address
    and per-code limits let through count, so one address cannot spend it.
    Codes carry about 79 bits; this cap bounds database load, not guessing.
  - **No per-organization lockout.** One keyed by the organization let
    anyone who knew an owner's phone block that clinic's registration for
    24 hours. Failures are still counted per organization (resolved
    server-side by `resolve_registration_org(jsonb)` from the phone or
    code, never from anything the caller claims), and the first failure
    past 30 in 24 hours logs one `registration_org_failures` warning with
    the org id — never the phone or the code.
  Every trip returns the same generic `429` body.
- **`POST /api/sync/push`, `GET /api/sync/pull`, `GET /api/sync/bootstrap`**
  (all authenticated): `throttle:sync`, 120 requests/minute, keyed by the
  bearer token — not IP, deliberately: a clinic's several tablets
  typically share one public IP, and IP-keying would let one device
  exhaust a budget shared with every other device in the same office. 120
  is well above steady-state traffic (`web/src/sync/engine.ts`'s
  10-second cycle is roughly 12 requests/minute per device even under
  constant activity) while still bounding a malfunctioning or malicious
  client.
- **Every route behind a device token**: a request whose token resolves to
  nothing (missing, made up, revoked) counts against its client address
  (IPv4, or the IPv6 /64); past 120 in a minute such requests get `429`.
  The token throttles above key on the bearer string, so a caller sending
  a new made-up token each time would otherwise never be slowed. A valid
  token is never counted or refused here, so nobody sharing a clinic's
  public IP can lock its devices out. Behind a proxy this needs
  `TRUSTED_PROXIES` set, or every client shares the proxy's address.
  Registration's own IP-keyed half is exactly what a directly-reachable
  deployment loses first — see "HTTPS and reverse proxies" above.

## Production role and database hygiene

**`clintra_fixtures` (a role) is already documented as production-excluded
— say it once more here because it's the one most likely to get copied
by habit:** so is **`clintra_test` (a database)**. Nothing about local
development's two-database setup (`clintra` for dev, `clintra_test` for
the test suite — `api/README.md`'s "Test database") belongs in a real
deployment. A production host needs exactly one database — whatever
`DB_DATABASE` names — migrated once, with no sibling `_test` database
sitting alongside it, and no `clintra_fixtures` role at all, ever. If a
setup script or infrastructure-as-code file was adapted from local
instructions, check it explicitly rather than assuming it was written
correctly the first time.

**Post-deploy verification checklist.** Run this once, right after the
very first deploy, and again after any change to roles, grants, or
environment variables:

1. **`clintra_fixtures` does not exist:**
   ```sql
   SELECT rolname FROM pg_roles WHERE rolname = 'clintra_fixtures';
   -- expect: 0 rows
   ```
2. **No `_test` database exists alongside the real one:**
   ```sql
   SELECT datname FROM pg_database WHERE datname LIKE '%test%';
   -- expect: 0 rows (or only databases you recognize as genuinely unrelated)
   ```
3. **The running app connects as `clintra_app`, never `clintra_owner`:**
   ```sql
   SELECT DISTINCT usename FROM pg_stat_activity WHERE datname = current_database();
   -- expect: clintra_app (plus your own psql session running this query);
   -- clintra_owner should appear only during an active migration run, never at rest
   ```
4. **`APP_DEBUG` is false:** trigger a real error state and confirm the
   response is the generic message, never a stack trace or SQLSTATE —
   e.g. `curl -i https://api.example.com/api/sync/pull` with no
   `Authorization` header and a deliberately malformed `cursor` query
   param, or simplest, confirm directly via whatever your host's
   environment-inspection tool shows for the running process (not just
   what's written in a `.env` file that may not be what actually got
   deployed).
5. **A request with no token is rejected, cleanly:**
   ```sh
   curl -i https://api.example.com/api/sync/pull
   # expect: HTTP/1.1 401, body {"error":"unauthenticated","message":"..."}
   ```
   `GET /api/isolation-probe` answers 404 unless `ISOLATION_PROBE_ENABLED=true`
   is set in the API's HTTP env file (the bootstrap template writes `false`).
   Turn it on only for a deployment check, with a device token, then off
   again; it is throttled per token like sync.

## Testing notes

The owner connection keeps `public` first and includes `platform`.
PostgreSQL `migrate:fresh` and `db:wipe` commands reset `platform` and
`platform_crypto` through the command lifecycle hook before the wipe,
including their functions and pgcrypto. The hook uses the selected
PostgreSQL connection, independent of its database name, and respects
command confirmation/cancellation. Migration 000053 uses strict CREATE
statements and refuses existing schemas. The crypto schema stays outside
the search path; cryptographic calls are qualified explicitly.

Before every full local gate, rebuild `clintra_test` from the branch under
test so its schema and migration records match that branch. From `api/`,
set `DB_DATABASE=clintra_test` in the command's environment, then run:

```sh
php artisan migrate:fresh --database=pgsql_owner --force
```

Local destructive database commands run only on `clintra_test`;
development uses plain `migrate`. CI also verifies two consecutive fresh
runs on its disposable development database, as part of the owner-approved
pipeline; this does not authorize rebuilding a persistent local database.
Run gate suites sequentially: tsc, lint (0 errors and 0 warnings), Vitest,
build, e2e with `--grep-invert '@screenshot'`, Pest, then `test:live`.
Require zero flaky, retried, or timed-out tests and record the gate on the
exact merge tree in the pull request.

The `dependency-audit` workflow runs on every pull request into `main` and
weekly: `composer audit` for `api` and `admin`, `pnpm audit --prod` for
`web`, all from the lock files. One advisory is accepted:
`PKSA-fzw3-cjhk-3239` in openspout, ignored with its reason in
`admin/composer.json`, because the panel never imports files and Filament's
import/export endpoints answer 404. Every Filament release still requires
openspout ^4, and only openspout 5.16.1 and later is fixed.
`scripts/check-openspout-blocker.sh` asks Composer whether some stable
Filament release now accepts the fixed openspout, and fails the workflow
once one does: upgrade then and remove the ignore entry.

The preflight tests establish migration metadata inside their own rolled
back transactions, including both mismatch directions. The command itself
remains read-only and rejects either mismatch.

## Platform administrator foundation

After provisioning the nine admin roles and applying migrations as the
owner, run `php artisan clintra:admin:create EMAIL NAME` on the API host.
It prints a random password, the SHA-1/30-second TOTP enrollment URI and
ten recovery codes once. Passwords use pgcrypto bcrypt at cost 12; recovery
codes are stored only as SHA-256 hashes. Keep the enrollment material in
the team's secret store. The API runtime does not need the panel login's
database password.

The B1 panel database contract exposes `admin_login`, `admin_logout`,
`admin_change_password` and `admin_log_refusal` only. Sessions expire after
8 hours absolute or 30 minutes idle. New accounts must change their initial
password before using session actions; password change and logout remain
available. A password change requires the current password, a different
new password and fresh TOTP, accepts 12 to 72 bytes and ends the admin's
other sessions. Recovery codes
work for sign-in once and do not satisfy step-up. Session actor resolution
and the log writer are internal functions restricted to the action roles.

Session failures return and log `session_invalid` without an admin actor.
Wrong or reused step-up codes log the resolved admin with `step_up_failed`;
the fifth such failure in 15 minutes ends all their unended sessions in
that transaction. Initial-password restrictions return and log
`password_change_required`. Wrong current passwords are `current_password_failed`
and share the per-admin step-up budget; neither enters the sign-in counter.

Provision, mint, revoke and admin-create CLI invocations each append one
admin-log row, including refusals. Rows have a null admin user, the host
user in `detail.host_user`, and the immutable target ID. Clinic identifiers
are retained in the detail rather than the log's organization foreign key,
so history survives removal of a test target. No password, TOTP secret,
recovery code or plaintext activation code is included in that detail.

## Region: round-trip latency matters here specifically

Clinics run this app in Egypt. The sync engine cycles every 10 seconds
per device (`web/src/sync/engine.ts`) and the app is explicitly
offline-first *because* real clinic connections are unreliable — every
extra hundred milliseconds of round-trip latency is added to every one of
those cycles, on connections that are already the weak link.

Most major cloud providers don't offer an Egypt or wider-MENA region
directly. The practical recommendation: host the API (and its Postgres
instance — keep them in the *same* region, since the app makes many
small queries per request rather than one, and cross-region DB latency
multiplies that) in whichever available region is geographically closest
to Egypt — typically Europe (e.g. a provider's `eu-west`/Frankfurt/Paris/
London region) rather than that provider's default US region, or a
MENA-adjacent region (e.g. Bahrain/UAE) if the chosen provider offers
one. This is a real, measurable latency difference for every sync cycle,
not a rounding error — worth weighing over a marginally cheaper
US-region price on the same provider.


## Platform administration panel (B3)

Deploy `admin/` as a separate Laravel 13 + Filament 4 application on its own
host/domain, for example `admin.<clintra domain>`. Point its document root at
`admin/public`, enforce HTTPS at the edge, and redirect HTTP to HTTPS. It must
have its own environment and APP_KEY, independent of the API. Its ONLY database
credential is `clintra_admin_app` / `DB_ADMIN_APP_PASSWORD`; the API runtime
never receives that password. Do not copy `api/.env` into the panel, grant the
panel role table privileges, or deploy test-only fixture credentials/helper access.
API test environments use disposable role credentials solely for contract tests.

Run the API's normal owner migrations before deploying a compatible panel;
B3 requires 000059. Run `composer install --no-dev --prefer-dist`,
`php artisan filament:assets`, `php artisan config:cache`, `php artisan view:cache`
in the panel release. Set APP_ENV=production, APP_DEBUG=false, APP_URL to its
HTTPS domain, DB host/port/database, DB_SSLMODE=prefer for local PostgreSQL,
and DB_ADMIN_APP_PASSWORD. Set `CLINIC_APP_URL` to the clinic
web app's HTTPS origin; the one-time support link opens its `/#support=` entry.
Never run panel migrations or use an owner/clinic-app/superuser credential here. Required PHP extensions include
pdo_pgsql, intl and zip. Direct packages are pinned in the panel manifest;
generated assets/caches remain uncommitted; dependency lockfiles are tracked.

Use encrypted file sessions/cache on writable, private persistent storage outside
the document root. A multi-instance deployment needs sticky routing and shared
session/cache storage before it can safely scale; the B3 default is one instance.
Limit access to that storage and APP_KEY. Its host-only cookies are Secure,
HttpOnly, SameSite=Strict. Sign-in regenerates the session. Authenticated responses
are no-store; do not override this in a reverse-proxy/CDN cache. CSRF stays enabled.
Keep the supplied CSP, frame denial, no-referrer and noindex response headers.
Filament/Livewire's Alpine runtime currently needs inline/evaluated script support;
all external origins remain disallowed by the panel's CSP.

`ADMIN_IP_ALLOWLIST` is optional comma-separated IPs/CIDRs; empty is off, as
decision 9 requires. A denied request is a plain 403. Set `ADMIN_TRUSTED_PROXIES`
only to the edge's explicit IPs/CIDRs; empty trusts none, and `*` is rejected.
Restrict origin access to those proxies in production. Spoofed forwarded headers
from any other peer cannot bypass the allowlist or split the sign-in IP budget.
The HTTP sign-in limit is 10 requests/IP/15 minutes, in addition to Postgres's
credential failure limits. Accounts remain CLI-created on the API host.

The panel calls `admin_whoami` on requests and `admin_log_page` for the log,
with no models or table access. Initial-password accounts see only change
password and sign-out. Fresh step-up and current-password failures are enforced
and logged in the database. On the fifth counted refusal, the panel displays the
authoritative all-sessions-ended message and clears its browser session.

For local development run this app on port 8001; see [admin/README.md](../admin/README.md).
Panel Pest and desktop/mobile Playwright use clintra_test and its panel role only;
the separate API fixture process is test-only. Screenshots and generated assets
are never committed. CI provisions the existing roles via the shared test setup
script and runs build → e2e → API → admin sequentially.

## Provisioning a clinic from the panel

Use **عيادة جديدة** in the admin panel, enter clinic, specialty, branch, first
doctor and owner details, and confirm with a fresh TOTP. Deliver the displayed
activation code to the owner at once; it is shown only on that response. The
clinic starts with identity enforced: the owner activates the first device
online and creates their account there ("إنشاء حسابك": username, password,
four-digit PIN). A second device waits until that account exists, then the
owner signs in on it. `clintra:provision` is the break-glass CLI route and
provisions the same way (`--legacy` for the older mode);
`--specialty` defaults to `general`. To stop a doctor, clear or move upcoming
visits first and keep another active doctor, then use the clinic page's
step-up **إيقاف الطبيب** action.
