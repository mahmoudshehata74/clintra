# Row-Level Security

Isolation lives in the database, not in application code. Any query that
forgets to scope itself returns zero rows, because Postgres enforces the
scope — not because the PHP code remembered to add a `WHERE`.

## The two-role model

- `clintra_owner` owns every table and is the only role migrations run as
  (`php artisan migrate --database=pgsql_owner`).
- `clintra_app` is what Laravel connects as at request time (`DB_CONNECTION`
  default). It owns nothing.
- Table owners bypass RLS silently by default — the one thing that makes
  `clintra_app` safe even if it somehow acquired ownership of a table is
  that it never does. Owning nothing means RLS always applies to it, no
  exceptions, no need to remember `FORCE`.
- A third role, `clintra_rls`, is NOLOGIN and has `BYPASSRLS`. It exists
  only so three helper functions (below) can resolve a membership's scope
  without deadlocking against the very policies that scope feeds. Neither
  `clintra_owner` nor `clintra_app` has `BYPASSRLS` — both remain fully
  RLS-bound for every direct query they run.

## Three traps this schema actively defends against

1. **Owner bypass.** RLS does not apply to a table's owner by default —
   `ENABLE ROW LEVEL SECURITY` alone is a decoration for the owner. Every
   migration also runs `ALTER TABLE ... FORCE ROW LEVEL SECURITY`, which is
   what makes policies apply to `clintra_owner` too. Verified locally: with
   no membership set, `clintra_owner` sees zero rows from a direct
   `SELECT`, same as `clintra_app`.

2. **Empty link table means "all."** `membership_locations` and
   `membership_practitioners` are enumeration tables, not scope switches. A
   membership's `location_scope`/`practitioner_scope` column says whether
   it sees "all", a "listed" subset, or (for practitioners) "self" — an
   empty link table under a `listed` scope means zero locations, not every
   location. `allowed_locations()`/`allowed_practitioners()` branch on the
   scope column explicitly; they never infer "all" from an empty join.

3. **Connection pool session leak.** Isolation is carried by
   `SET LOCAL`/`set_config(..., true)` inside a transaction (Decision B),
   never `SET SESSION AUTHORIZATION` or a bare `SET`. A `SET LOCAL` value
   is automatically discarded at the end of the transaction, so a pooled
   connection reused for the next request starts with no membership
   declared — it can never inherit the previous request's scope by
   accident. `ApplyMembership` wraps the whole request in `DB::transaction()`
   for exactly this reason: `SET LOCAL` outside a transaction is a no-op
   that silently reverts immediately.

### A fourth trap, specific to this design: resolving scope without a deadlock

`current_org()`, `allowed_locations()` and `allowed_practitioners()` have to
read `memberships`, `locations`, `practitioners`, `membership_locations`
and `membership_practitioners` to compute a membership's scope — but those
tables are themselves RLS-protected by policies that depend on
`current_org()`. The very first read needed to resolve `current_org()` would
otherwise be blocked by a policy that needs `current_org()` to already be
known.

The fix is the standard Postgres pattern for this: the three functions are
`SECURITY DEFINER`, owned by `clintra_rls` (NOLOGIN, `BYPASSRLS`). They run
with `clintra_rls`'s bypass internally, and only to resolve the calling
session's own declared membership — the outer query (on `visits`, `patients`,
whatever) still runs entirely under the caller's own RLS-bound identity.
Granting `clintra_owner` or `clintra_app` `BYPASSRLS` directly would have
been simpler but wrong: it would defeat `FORCE ROW LEVEL SECURITY` outright,
since `BYPASSRLS` overrides `FORCE` unconditionally for that role.
`clintra_owner` is a plain member of `clintra_rls`, which the RLS migration
uses via `SET ROLE clintra_rls` while creating these four functions (so
`clintra_rls` owns them directly, and the migration stays idempotent across
`migrate:fresh`, which drops tables but not standalone functions) — role
membership alone does not inherit the `BYPASSRLS` attribute, so this grants
no bypass to `clintra_owner`'s own sessions outside that one block.

## Fail-safe, not fail-open

Every helper function returns an empty result — `NULL` for
`current_membership()`/`current_org()`, an empty set for
`allowed_locations()`/`allowed_practitioners()` — when `app.membership_id`
is unset, malformed, or doesn't resolve to an active membership. Never an
error. An empty result makes every policy's `USING`/`WITH CHECK` clause
evaluate to zero rows, which is what "fails safe" means here: the absence
of a valid membership locks everything out rather than raising an
exception a caller might catch and route around.

## A worked failure: specialty_templates' OR clause

`specialty_templates`/`form_definitions` originally used one policy
expression for both `USING` and `WITH CHECK`:
`org_id = current_org() OR org_id IS NULL` (system-wide templates, per
`docs/schema.md`, are meant to be readable by every org). The automated RLS
suite (`tests/Feature/Rls`) caught two real holes this created, both because
`org_id IS NULL` doesn't depend on `current_org()`/`current_membership()` at
all:

1. **Read**: a session with *no membership declared at all* — not just the
   wrong org — could still `SELECT` every system-wide row, breaking the
   fail-safe invariant above.
2. **Write**: because the same expression backed `WITH CHECK`, any org's
   membership could `INSERT` a new `org_id IS NULL` row, or `UPDATE`/`DELETE`
   an existing system-wide one — corrupting shared reference data for every
   other org, not just reading it.

Fixed in `2026_09_11_170030_split_specialty_template_write_policies.php` by
splitting each table's single policy into one per command: `SELECT` keeps
"or it's system-wide," but gates that on `current_org() IS NOT NULL` (a
membership must actually resolve); `INSERT`/`UPDATE`/`DELETE` drop the `OR`
entirely — a membership can only ever write its own org's rows. There is
deliberately no path left for `clintra_app` to write an `org_id IS NULL` row
— seeding system-wide reference data needs a separate, owner-run bootstrap
step, not this connection. That step is `clintra_owner`'s own narrow
policies, below.

The lesson for any future table: **a single combined `USING`/`WITH CHECK`
expression is only safe if every `OR` branch in it still bottoms out at
`current_org()`/`current_membership()`.** An `OR` branch that doesn't is a
read hole if it's reachable with no membership at all, and a write hole
too, silently, the moment that same expression is reused for `WITH CHECK`.

## Owner-only policies for system-wide reference data

`clintra_owner` has no membership, ever — `current_org()` always resolves to
`NULL` for it, same as any other RLS-bound session with nothing declared —
so the base policies above never let it write anything, including a
system-wide reference row. `2026_09_11_170031_add_owner_reference_data_policies.php`
opens one narrow, additional path: three policies on `specialty_templates`
and `form_definitions`, `FOR ... TO clintra_owner` only, each restricted to
`org_id IS NULL` (or, for `form_definitions`, a template whose `org_id IS
NULL`). This doesn't weaken isolation — `clintra_app`'s policies are
completely untouched, so this grants nothing to any tenant-facing
connection. It only lets `clintra_owner` write the one category of row that
was always meant to be server-owned in the first place: the rows every org
shares, seeded once by `2026_09_11_170032_seed_reference_data.php` from
`contract/reference-data.json` (see `contract/README.md`).

Postgres RLS policies for different roles on the same command are
`OR`-combined (both are `PERMISSIVE`, the default), so a role that matches
more than one applicable policy needs only one of them to pass — adding
`clintra_owner`'s own INSERT/UPDATE policies here doesn't interact with or
loosen `clintra_app`'s at all; they're evaluated independently per role.

The migration also needed a `SELECT` policy, not just `INSERT`/`UPDATE`:
`INSERT ... ON CONFLICT DO UPDATE` (used for the idempotent upsert) requires
the target row to be visible under a `SELECT` policy to detect the conflict
at all — verified empirically before adding it (a plain `INSERT` succeeded
without it; the same statement with `ON CONFLICT DO UPDATE` failed with
"new row violates row-level security policy" until the `SELECT` policy
existed). It's scoped identically to `org_id IS NULL`, so it grants no
broader read access than the write policies already do. There is
deliberately no `DELETE` policy — reference rows are upserted, never
removed by a migration.

## Provisioning: the one door into an empty database

`organizations`' policy is `id = current_org()`, and `current_org()` can
never resolve without an active membership — but a membership needs an org
to belong to already. Neither `clintra_app` nor `clintra_owner` (both fully
RLS-bound) can create the very first organization; this is by design, not
an oversight — RLS isn't supposed to have a hole an ordinary connection can
walk through, even for bootstrapping.

`2026_09_11_170033_add_organization_provisioning.php` opens exactly one
door: a fifth role, `clintra_provision` (`NOLOGIN`, `BYPASSRLS` — same
local/CI-only provisioning as `clintra_rls`/`clintra_fixtures`, see
`api/README.md`), owns one `SECURITY DEFINER` function,
`provision_organization(jsonb)`. It creates an organization, its first
location, the owner's `users` row (or reuses one by phone — a user can hold
memberships in several orgs), a practitioner, the `practitioner_locations`
link, the owner membership, and an `audit_log` row for every row created —
all inside one transaction, so a partial provision can never exist.

**Why a function, not `SET ROLE` from PHP.** The obvious shortcut —
grant `clintra_app` (or a request-scoped connection) permission to
`SET ROLE clintra_provision` directly, then run ordinary inserts — was
rejected: it would mean *any* authenticated request could, in principle,
assume a `BYPASSRLS` identity and touch anything, constrained only by
remembering to `RESET ROLE` correctly on every code path, including
exceptions. A `SECURITY DEFINER` function has a hard boundary instead: the
bypass exists only inside this one function body, for exactly the columns
and tables its own code touches, and the caller never holds the elevated
role itself — it only ever gets to ask the function to run, if it has
`EXECUTE`.

**The `REVOKE EXECUTE FROM PUBLIC` trap.** PostgreSQL grants `EXECUTE` on
every newly created function to `PUBLIC` by default — unlike tables, which
start with no grants at all. Skipping the `REVOKE` here would mean
`clintra_app` (and anyone else who can connect) could call
`provision_organization(...)` directly and bypass RLS on all seven tables
it touches, the exact hole `docs/rls.md` exists to prevent everywhere else.
The migration revokes from `PUBLIC` and grants `EXECUTE` only to
`clintra_owner` — never `clintra_app`. `App\Console\Commands\ProvisionOrganization`
(`clintra:provision`) is the only caller, and it runs on the
`pgsql_owner` connection.

**`INSERT ... RETURNING` needs `SELECT` too.** An earlier version of this
function used `RETURNING * INTO ...` to capture each inserted row for its
audit snapshot, and failed "permission denied for table organizations" at
runtime despite `clintra_provision` having `INSERT` — confirmed empirically
that `RETURNING` requires `SELECT` privilege on the target table as well.
Rather than widen the grants past what provisioning actually writes, the
function builds every audit "after" snapshot from the values it already
has in hand (from its `jsonb` argument or fixed constants), so the grants
stay exactly `INSERT` on the seven tables it writes, plus `SELECT` only
where genuinely needed: `users`, for the phone-reuse check.
(`audit_log.seq` used to need a `SELECT MAX(seq)` here too — since
"Sequence-backed audit ordering" below, it's a real identity column, and
none of the three provisioning roles hold `SELECT` on `audit_log` at all
any more.)

**Every id is caller-supplied.** The function never calls
`gen_random_uuid()` — `clintra:provision` generates every id itself, "the
install tool acting as a client" (the same rule client apps follow for
every other id in this schema). The one exception by design: a
system-wide reference id like `specialty_id` (the "general" template) is
read from `contract/reference-data.json`, never invented.

**The function validates its own input; it does not trust PHP.**
`2026_09_12_000001_validate_provision_organization_payload.php` added
exhaustive validation before any write: every required key present and
non-null, no unknown keys (rejected, not ignored), `pin_hash`/`pin_salt`
shaped exactly like `contract/pin-hash.json`'s Argon2id output, phones
that are non-empty E.164, `specialty_id` resolving to a real system-wide
template, and every sub-entity's own `org_id` matching the organization
being created (no cross-org smuggling). Every check raises SQLSTATE
`22023` (`invalid_parameter_value`), distinct from `42501` (RLS) or a real
constraint violation, so a test — or a future caller — can tell "this
input was wrong" apart from "this wasn't allowed" or "this collided."

The reasoning: `provision_organization` is the one `BYPASSRLS` function in
this schema. Every other table's safety net is RLS itself — a bad `WHERE`
clause just returns the wrong rows or zero, it can't corrupt another org's
data. This function has no such net; whatever it's told to do, it does,
across seven tables. `role`/`location_scope`/`practitioner_scope` and each
sub-entity's `org_id` were fixed literals inside the function before this
migration — genuinely unreachable as input at the time. They're validated
here anyway, promoted into the payload as fields the function checks
rather than assumes, because "unreachable today" and "unreachable forever"
are different claims, and this function doesn't get to be wrong about
which one it's making.

## Registration: the second door, and why Sanctum can't authenticate through RLS

A device registering has no membership yet, same bootstrapping problem as
provisioning, but for a *read* that has to happen on every single
authenticated request afterward, not just once. `register_device(jsonb)`
(`2026_09_12_000006_add_register_device_function.php`) is `SECURITY
DEFINER`, owned by `clintra_register` (its own `BYPASSRLS` role since
`2026_09_12_000009_split_provisioning_roles.php` — never shared with
`clintra_provision`/`clintra_mint`, see "One role per provisioning
function") — but `EXECUTE` is granted to `clintra_app`, not
`clintra_owner`, because this one is called from a live, unauthenticated
HTTP request (`POST /api/devices/register`), never from a CLI command on
the `pgsql_owner` connection. It verifies the activation code (exists,
unused, unexpired) and the submitted phone (matches an active owner
membership in that code's org), atomically marks the code used, creates
the `device` row, and returns the full bootstrap payload the web client
needs to actually render from: the four resolved ids
(`device_id`/`org_id`/`location_id`/`membership_id` — the client already
knows `device_id`, it minted it, but not which org/location/membership
the code just resolved it to), the device's own number `series` (see
"Per-device number series" below), the organization, every location and
practitioner in the org, every membership (including `pin_hash`/`pin_salt`
— see `docs/auth-plan.md`'s registration credential resolution for why
that crossing the wire once, here, is intentional — and `rev`, so a later
edit to that membership has a real `base_rev` to send, not a guess), and
every user a returned membership's `user_id` points at (`web/src/auth/LockScreen.tsx`
joins memberships to users by id to label its PIN picker; the first
version of this payload omitted `users` and `rev` both, caught while
wiring up the real registration screen —
`2026_09_12_000019_add_rev_to_register_device_response.php`). Each membership also carries `display_name`
(`2026_09_12_000033_add_display_name_to_register_device.php`, the 000028
body otherwise byte-for-byte; `clintra_register`'s `SELECT` on
`memberships` is table-level, so no grant changed), so a freshly
registered device names every staff member as the organization does from
its first screen.

Every credential failure — wrong code, expired, already used, wrong phone,
right phone but the wrong org's code — raises the exact same generic
exception. This is deliberate, not laziness: distinguishing them would
hand an attacker a working oracle for guessing valid phones or codes one
bit at a time. Payload *shape* problems (not a real phone, not real hex,
not a real uuid) are caught by a Laravel `FormRequest` before this
function is ever called, and rendered as 422 — a shape problem is the
caller's bug, not a credential-guessing signal, so being specific about
those costs nothing.

**Why `ApplyMembership` doesn't use `auth:sanctum`.** Sanctum's guard
resolves an authenticated request's token, then loads the token's
*tokenable* — ordinarily a `User` — via a plain Eloquent query. Every
domain table in this schema, `device` included, carries `FORCE ROW LEVEL
SECURITY`; loading a tokenable row this way, before any membership is
known, is exactly the read this schema's RLS is built to block, and would
make authentication itself silently fail (the query returns zero rows,
Sanctum reports "unauthenticated" even for a perfectly valid token).
Granting `device` a bypass for this one read would either mean weakening
its policy (a real hole: anyone who could still be listening on the
connection could then read every device row) or inventing a second,
narrower session GUC (in the spirit of `app.membership_id`) purely to
smuggle the row past its own policy — solvable, but a second bootstrapping
mechanism this schema doesn't need yet.

Instead, `ApplyMembership` verifies the bearer token by hand, directly
against `personal_access_tokens` — the one auth-adjacent table that
carries **no RLS at all** (`grantAppAccessWithoutRls`, same as
`sessions`/`cache`/`jobs`): replicates Sanctum's own `id|token` lookup,
hashes the presented token, compares with `hash_equals`, and reads the
membership id out of the token's `abilities` (stored as
`membership:<uuid>` at issuance — `App\Models\Device` exists solely to
mint tokens in this shape at registration; nothing ever fetches a `Device`
model afterward). This sidesteps the RLS/Sanctum-guard conflict entirely,
at the cost of not using Sanctum's `Auth::user()`/`$request->user()`
sugar on membership-gated routes — `/api/isolation-probe` is the only one
that exists so far.

**The local-only header bridge is enforced in code, not config.**
`ApplyMembership` still accepts `X-Membership-Id` — but only when
`app()->environment('local')` is literally true, checked in the middleware
itself. Not a `.env` flag, not a config value: an environment-specific
config file accidentally shipped to staging or production would silently
re-open this bridge if the gate lived in config instead of in code that
reads the real, framework-detected environment.

**Devices get replaced.** `mint_activation_code(jsonb)`
(`2026_09_12_000005_add_mint_activation_code_function.php`) mints a fresh
code for an org that already exists, via `php artisan clintra:mint-activation-code`
— `EXECUTE` granted only to `clintra_owner`, same CLI-only path as
`provision_organization`, never `clintra_app`. It has no acting membership
of its own to attribute an audit row to (it's a bare CLI invocation, not a
request from a logged-in owner), so it looks up the org's own active owner
membership and attributes the code-creation audit row to that.

## Hardening pass: register_device as the outer boundary

`register_device(jsonb)` is reachable from an unauthenticated public
endpoint (`POST /api/devices/register`) — nothing gates it, because it *is*
how a device gets its first credential. It runs `SECURITY DEFINER` as
`clintra_provision`, a `BYPASSRLS` role, so it deserves the same scrutiny as
`provision_organization`.

**Grants audit (as of the initial pass, before the role split below).**
Queried directly (`information_schema.role_table_grants`, not `\dp`, since
no `psql` client was available in this environment — identical
information): `clintra_provision` held `INSERT`/`SELECT` on
`activation_codes`, `audit_log`, `locations`, `memberships`,
`organizations`, `practitioners`, `users`; `INSERT`-only on `device` and
`practitioner_locations`; and `SELECT`-only on `specialty_templates`. It
held **zero privileges on `patients`, `visits`, `invoices`, or
`payments`** — the specific hole this audit was checking for did not
exist. But the footprint was wider than `register_device` itself needed
(it only ever touched `activation_codes`, `device`, `memberships`,
`users`, `audit_log`) because `clintra_provision` was the shared owner of
three functions, and Postgres grants are per-role, not per-function. A
flaw in `register_device` — reachable from the internet — would have
inherited `provision_organization`'s privileges too: `INSERT` on
`organizations`, `locations`, `practitioners`, `practitioner_locations`,
`memberships`. That's an org-and-membership forgery primitive, not just a
device one. Resolved below, in "One role per provisioning function".
`personal_access_tokens` was expected in this list but wasn't there: the
Sanctum token row is written in PHP, on the `clintra_app` connection,
*after* `register_device` returns (see `DeviceRegistrationController`) —
`register_device` itself never touches that table.

**Its own input validation** (`2026_09_12_000007_validate_register_device_payload.php`)
mirrors `provision_organization`'s: required keys present, no unknown keys,
`device_id` a well-formed UUID, `phone` matching E.164, `code_hash` exactly
64 lowercase hex characters — each with its own `RAISE EXCEPTION ...
USING ERRCODE = '22023'`, checked before any table read. One Pest test per
rule, in `tests/Feature/Rls/RegisterDeviceValidationTest.php`.

**Credential failures stay indistinguishable inside the function, not just
over HTTP.** A bad code, an expired code, an already-used code, and a
phone that doesn't match the code's org all fall through to the same
generic `RAISE EXCEPTION 'register_device: registration failed'` with the
default SQLSTATE (`P0001`) — verified by a test that asserts a bad-code
attempt and a bad-phone attempt raise byte-identical SQLSTATE and message.

**Single-use is atomic under real concurrency**, not just sequentially.
The code's `used_at` claim and the `device` insert happen in one
transaction; a Pest test spawns two genuinely separate OS processes
(`proc_open()` against a standalone PHP/PDO script with no Laravel
bootstrap — `pcntl_fork()` isn't available on Windows) that race the same
activation code, and asserts exactly one commits and one fails.

**`device_exists()`** (`2026_09_12_000008_add_device_exists_helper.php`)
closes a gap `ApplyMembership` had: a token survives in
`personal_access_tokens` (no RLS) even after its `device` row is deleted,
since nothing there depends on the device still existing. It's the same
`SECURITY DEFINER`-owned-by-`clintra_rls` pattern as `current_org()` —
`ApplyMembership` calls it on every token-authenticated request and treats
a `false` result as unauthenticated.

**The anticipated `is_active`/`revoked` column now exists**
(`device.revoked_at`, `2026_09_12_000020_add_revoked_at_to_device_table.php`)
— `App\Console\Commands\RevokeDevice` is what sets it, and
`2026_09_12_000021_device_exists_checks_revoked_at.php` updated this
function to `SELECT EXISTS (... WHERE id = p_device_id AND revoked_at IS
NULL)`, exactly as this note said it would need to. Two things confirmed
about this change before it shipped, on a hot path every authenticated
request runs through:

- **Same short-circuit, same failure shape.** `EXISTS(...)` still returns
  one boolean; `ApplyMembership` still treats `false` as unauthenticated,
  unconditionally. A revoked device and a deleted device produce the
  identical `false` — the caller (and the generic 401 body it triggers)
  cannot tell them apart, same as before this column existed.
- **No new index needed, confirmed by `EXPLAIN`, not assumed.** The added
  `revoked_at IS NULL` is evaluated against the one row `id = p_device_id`
  already locates via `device_pkey` (a primary-key equality can only ever
  match zero or one row) — there is no multi-row scan for a `revoked_at`
  index to speed up. Forcing an index-scan plan (`SET enable_seqscan =
  off`) against `clintra_test` shows exactly this: `Index Scan using
  device_pkey ... Index Cond: (id = ...) Filter: (revoked_at IS NULL)` —
  the primary key does the real narrowing; the new condition is a
  same-row filter with no separate access path to optimize. (The
  planner's default choice on a near-empty test table is a sequential
  scan instead, which is correct, cost-based behavior for a handful of
  rows, not evidence of anything missing — `device` stays a small table
  by nature, one row per physical device a clinic owns, never approaching
  a size where this decision matters in practice.)

## Provisioning function roles

The grants audit above found a real design flaw, not just an untidy
footprint: sharing `clintra_provision` across three functions of two very
different exposure levels — two CLI-only (`provision_organization`,
`mint_activation_code`) and one internet-facing (`register_device`) — meant
a flaw in the internet-facing one inherited the CLI-only ones' privileges
too, because Postgres grants are per-role, never per-function. Fixed by
`2026_09_12_000009_split_provisioning_roles.php`: three roles initially
owned one function each, with grants for their actual bodies. B7 adds the
platform doctor helper to `clintra_provision` and the online membership link
to `clintra_staff`; the added column grants are listed below. Widening a role
requires an explicit migration.

| Role | Owns | Callable by | Table privileges |
|---|---|---|---|
| `clintra_provision` | `provision_organization`, `add_practitioner` | `clintra_owner` (CLI only), `clintra_admin_provision` (doctor helper only) | `INSERT` on `organizations`, `locations`, `practitioners`, `practitioner_locations`, `memberships`, `activation_codes`, `audit_log`; column-exact `INSERT` on `sync_ledger`; `INSERT`+`SELECT` on `users`; `SELECT` on `specialty_templates`; B7 column-exact target reads on `organizations`, `locations`, `practitioners`, `memberships` |
| `clintra_mint` | `mint_activation_code` | `clintra_owner` (CLI only) | `SELECT` on `locations`, `memberships`; `INSERT` on `activation_codes`, `audit_log` |
| `clintra_register` | `register_device` | `clintra_app` (the unauthenticated HTTP endpoint) | `SELECT` on `organizations`, `locations`, `practitioners`, `memberships`, `users`, `activation_codes`; `UPDATE` on `activation_codes` restricted to exactly two columns (`used_at`, `used_by_device_id`); `SELECT` on `device` restricted to exactly two columns (`location_id`, `series`); `INSERT` on `device`, `audit_log` |
| `clintra_staff` | `add_staff_member`, `set_member_practitioner` | `clintra_app` (authenticated staff routes) | previous grants plus `SELECT (practitioner_id, rev)` and `UPDATE (practitioner_id)` on `memberships`; column-exact `INSERT` on `sync_ledger` for the online owner link |

*(Table above reflects the state after "Sequence-backed audit ordering"
below — none of the three hold `SELECT` on `audit_log` any more — and
after "Per-device number series" below, which added the two-column
`SELECT` on `device`.)*

`clintra_register` — the one reachable from the internet — is the
narrowest by construction: read-only everywhere except the two tables
`register_device` actually creates or updates rows in, and even that
`UPDATE` is column-restricted (`GRANT UPDATE (used_at, used_by_device_id)
ON activation_codes ...`), so it cannot touch `code_hash`, `expires_at`, or
any other column on that table even by accident. It holds zero privileges
of any kind on `patients`, `visits`, `invoices`, `payments`,
`practitioner_locations`, `specialty_templates`, or `form_definitions` —
confirmed by `tests/Feature/Rls/ProvisioningRoleGrantsTest.php`, which
reads `information_schema.role_table_grants`/`role_column_grants` directly
(the same source of truth this whole audit is built from) and fails the
moment a future migration grants either new role anything outside this
table, regardless of what that migration's own comment claims.

**All three roles originally needed `SELECT` on `audit_log`, not just
`INSERT`** — an easy assumption to get wrong, since audit rows are
otherwise append-only (nothing ever `UPDATE`s or `DELETE`s one). Every
provisioning function computed its own next `audit_log.seq` via `SELECT
COALESCE(MAX(seq), 0) FROM audit_log` — a genuine read, and the first
draft of this split's allowlists (written before checking the function
bodies directly) missed it for the two new roles. Caught before granting
anything, not after: see the two corrections below, both found by reading
`2026_09_12_000005_add_mint_activation_code_function.php`'s and
`2026_09_12_000006_add_register_device_function.php`'s actual SQL rather
than assuming from the function's name what it "should" need. (This
`SELECT` grant was itself removed shortly after, once `seq` became a real
identity column — see "Sequence-backed audit ordering" below. Left as
written here since it's what this pass actually found and granted at the
time; the grants table above reflects the current, corrected state.)

- `mint_activation_code` also reads `memberships` (to find the org's
  active owner and attribute the new code's audit row to them) — missing
  from an earlier draft of `clintra_mint`'s allowlist, which had assumed
  `organizations` instead. It was corrected to `memberships`;
  `organizations` was dropped entirely — the function only ever checks
  `locations.org_id`, never reads the `organizations` table itself.
- `register_device` writes two `audit_log` rows per successful
  registration (device creation, activation-code-used) — the same
  audit-trail convention every other entity-creating function in this
  schema follows. An earlier draft's allowlist had no `audit_log` entry at
  all for `clintra_register`; granting only `INSERT`, matching every other
  role's `audit_log` grant, keeps `register_device`'s audit trail intact
  without granting `UPDATE`/`DELETE` on a table nothing should ever
  modify or remove rows from.

**Downgraded, not just added:** `clintra_register` used to hold (via the
shared `clintra_provision`) `SELECT` on `device`, `specialty_templates`,
`form_definitions`, and `practitioner_locations` — none of which
`register_device`'s current body ever reads (no `RETURNING`, no query
against any of those three others). All four were dropped. If a later
change needs the registration response to include specialty/form/location
data, that's a new migration granting exactly the new column or table
access it needs — not a standing grant kept around in case.

## Adding staff: add_staff_member, the fourth provisioning role

`add_staff_member(jsonb)` (`2026_09_12_000032_add_staff_member_function.php`)
adds a staff member in one step for `POST /api/staff`
(`App\Http\Controllers\StaffController`, behind the same `membership`
middleware as sync): it finds the user by E.164 phone or creates it, then
creates the membership (role, scopes, `display_name`, the PIN salt and hash
computed on the device), its `membership_locations` /
`membership_practitioners` rows and one audit row. Before it, the device
wrote and pushed a `users` row, which is not syncable — and the push
endpoint used to refuse the whole batch for it (see "The sync push
endpoint": unknown entities are now refused per op).

**Why it needs to see past RLS.** A new member's existing `users` row (a
phone already on another organization's staff) has no membership in the
caller's organization yet, so `users`' own policy hides it from
`clintra_app`; a new `users` row has no owning organization to check at
all. Finding the phone and inserting the user are the reads and writes
this function does past RLS — it returns nothing about an existing user
beyond its id (the returned membership's `user_id`), and never a `users`
row.

**Built exactly like `register_device`**, on purpose — the same structure,
compared clause by clause:

| | `register_device` | `add_staff_member` |
|---|---|---|
| Owner | `clintra_register`, its own `NOLOGIN BYPASSRLS` role | `clintra_staff`, its own `NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE BYPASSRLS` role, created outside migrations like the others (`api/README.md`, `ci.yml`) |
| `SECURITY DEFINER`, `search_path` | `SET search_path = public, pg_temp` | the same |
| `EXECUTE` | revoked from `PUBLIC`, granted to `clintra_app` | the same |
| Migration idiom | `DROP FUNCTION IF EXISTS` as `clintra_owner`, then `SET ROLE` / `CREATE` / `RESET ROLE` | the same |
| Payload keys | allowlist; unknown keys rejected; every key present and non-null | the same allowlist pattern; only `practitioner_id` may be null; the link arrays' elements are themselves exactly `{id, location_id}` / `{id, practitioner_id}` |
| Shape checks | uuid, E.164, 64-hex code hash, each `RAISE ... USING ERRCODE = '22023'` before any table read | uuids, E.164, trimmed `display_name` of at most 120 characters, role and scope values, 64-hex `pin_hash` / 32-hex `pin_salt` (`contract/pin-hash.json`), links only for a listed scope, `practitioner_id` exactly for `self`, no target linked twice — each `22023` before any table read |
| Generic failure | `'register_device: registration failed'` (P0001) for every credential failure | `'add_staff_member: not allowed'` (P0001) for every refusal about who asks or what they name |
| Audit | two rows, attributed to the owner membership | one row, attributed to the caller; the membership as created plus its location and practitioner ids, never the PIN |

**Who may add staff — enforced here, on the server.** The caller is the
request's own membership (`app.membership_id`, set by `ApplyMembership`
from the device token). It must be an `owner` with `is_active`; every
location and practitioner the payload names (links and `practitioner_id`)
must belong to the caller's organization. Anything else raises the generic
failure, which the endpoint renders exactly like a route that does not
exist — 404 with the same body, never 403. An inactive owner's token stops
authenticating in `ApplyMembership` first (401, unchanged); the function
refuses that caller on its own as well. A phone already on this
organization's staff raises `23505` (`already_member`, 409); a shape the
function refuses is 422. The same organization is never asked twice for
one user: at most one membership per user per organization.

**What the owner check proves — the device's owner, not the person at
it.** The membership checked is the one the device token was issued to,
and `register_device` always issues it to the owner it resolves by phone.
So the check proves "a device registered by an active owner of this
organization", not "the person signed in by PIN is an owner": PIN sessions
are device-local and the server never sees them. A non-owner holding an
owner-registered device who calls the endpoint directly is not stopped by
the server — the same limit as every other settings write. Closing it
needs server-side per-person identity (`docs/session-handoff.md`'s
backlog).

**The created rows reach other devices like any pushed write.** The
controller writes one `sync_ledger` row per created row on the ordinary
RLS-bound connection (the ledger's own `org_id = current_org()` policy),
inside the request's transaction, attributed to the token's membership and
device — `clintra_staff` holds nothing on `sync_ledger`. The response
carries the same rows, so the calling device stores them at once and the
new member can sign in there immediately.

**Grants**, exactly what the body reads or writes, column-exact wherever
Postgres allows it (the roles table above; pinned by
`ProvisioningRoleGrantsTest.php`): no `UPDATE` or `DELETE` anywhere, and no
privilege at all on `organizations`, `device`, `activation_codes`,
`sync_ledger`, clinical tables, `practitioner_locations`,
`specialty_templates` or `form_definitions`.

**Renaming is not here.** A rename edits `memberships.display_name` through
the ordinary memberships sync; who renames is enforced on the device only —
the same known gap as every other settings write.

## Per-device number series

Every device mints `invoices.number` and `payments.receipt_number` inside
its own number series (`device.series`, `docs/schema.md`'s v16 additions),
so two devices at one location can never mint the same number. The series
is assigned by `register_device` itself
(`2026_09_12_000025_assign_device_series_at_registration.php`): max + 1
over every device ever registered at the code's location, revoked ones
included, so a series is never reused. That is a read of other devices'
rows, which `clintra_register` never needed before, so
`2026_09_12_000024_add_device_number_series.php` grants it `SELECT` on
exactly the two columns that read touches — `location_id` and `series` —
and nothing else on `device`. `clintra_register` is `BYPASSRLS`, so the
read sees every row despite `device`'s FORCE; no policy was added or
changed. `ProvisioningRoleGrantsTest.php` pins the grant column-exact.

**Serialised per location with a transaction-scoped advisory lock**
(`pg_advisory_xact_lock` on a hash of the location id), taken before the
max is read and held until the registration commits or rolls back, so two
concurrent registrations at one location can never read the same max.
Not a row lock: `SELECT ... FOR UPDATE` on the `locations` row would need
`UPDATE` on `locations`, a privilege this internet-facing role
deliberately does not hold, while an advisory lock needs no grant at all.
The unique constraint on `(location_id, series)` is the backstop.
`DeviceSeriesTest.php` races two registrations at one location from two
separate OS processes and gets series 1 and 2.

**The one-time backfill turns FORCE off inside its own transaction.**
Numbering the devices that already exist needs an `UPDATE` across rows no
membership owns, and `clintra_owner` — the role migrations run as — is
bound by `device`'s FORCE with no membership, so a plain `UPDATE` would
number nothing. The migration runs `NO FORCE`, the numbering `UPDATE`,
`SET NOT NULL`, the unique constraint and `FORCE` again inside the one
transaction Laravel wraps every pgsql migration in; `ALTER TABLE` holds an
`ACCESS EXCLUSIVE` lock on `device` until commit, so no other session ever
sees the table unforced. `DeviceSeriesTest.php` asserts both RLS flags and
the `device_scope` policy are unchanged afterwards.

The push endpoint reads the pushing device's own series through `device`'s
ordinary policy (`App\Support\Sync\DeviceSeries`) — no new `SECURITY
DEFINER` function was needed, since a device row is visible to its own
org's memberships already.

## Prescriptions

`prescriptions` and `prescription_items`
(`2026_09_12_000026_create_prescriptions_tables.php`, `docs/schema.md`'s
v17 additions) are new tables, and each one gets every per-table object its
counterpart already had — nothing about them is new in kind:

| Object | prescriptions | invoices | prescription_items | invoice_items |
|---|---|---|---|---|
| RLS | ENABLE + FORCE | ENABLE + FORCE | ENABLE + FORCE | ENABLE + FORCE |
| Policy | `prescriptions_scope`, USING + WITH CHECK | `invoices_scope` | `prescription_items_scope`, USING + WITH CHECK | `invoice_items_scope` |
| `clintra_app` grant | SELECT, INSERT, UPDATE, DELETE | same | SELECT, INSERT, UPDATE, DELETE | same |
| `rev` | integer NOT NULL DEFAULT 1 | same | integer NOT NULL DEFAULT 1 | same |
| Trigger | `prescriptions_enforce_rev` → `enforce_row_rev()` | `invoices_enforce_rev` | `prescription_items_enforce_rev` | `invoice_items_enforce_rev` |
| Number key | UNIQUE (location_id, issued_year, series, number) | same | — | — |
| Other unique | UNIQUE (visit_id) | — | — | — |
| Plain indexes | org_id, location_id | org_id, location_id, visit_id | prescription_id | invoice_id |
| Foreign keys | org, location, visit, patient, practitioner, created_by → memberships; all RESTRICT | org, location, visit, patient, practitioner; all RESTRICT | prescription_id → prescriptions, RESTRICT | invoice_id → invoices, service_id → services; RESTRICT |
| Sync | `SyncableTables::NAMES`, `DIRECT_ORG_ID_TABLES`, `ACTOR_COLUMNS` (created_by), `NUMBER_COLUMNS`/`NUMBER_CONSTRAINTS` | `NAMES`, `DIRECT_ORG_ID_TABLES`, `NUMBER_COLUMNS`/`NUMBER_CONSTRAINTS` | `NAMES` | `NAMES` |

There is no per-table ledger hook: `sync_ledger` is written by
`SyncOpApplier` for any table in `SyncableTables::NAMES`, and both tables
are in it. `clintra_fixtures` (test-only) holds the same privileges on both
as on their counterparts; no provisioning role holds any.

**Policies.** `prescriptions` uses the `visits` policy expression verbatim
— org + location + practitioner scope — not the `invoices` one:

```sql
-- visits_scope and prescriptions_scope (USING and WITH CHECK)
org_id = current_org()
AND location_id IN (SELECT * FROM allowed_locations())
AND practitioner_id IN (SELECT * FROM allowed_practitioners())

-- invoices_scope (USING and WITH CHECK), for comparison
org_id = current_org() AND location_id IN (SELECT * FROM allowed_locations())
```

The invoices expression leaves the practitioner out so an assistant with
`self` practitioner scope can still bill every practitioner at their
location; that reason does not apply to a prescription, which is clinical
data about one visit. With the visits expression, exactly the memberships
that can see a visit can see its prescription. `prescription_items` embeds
the same expression through its parent, as `invoice_items` embeds the
invoices one and `visit_form_data` the visits one:

```sql
prescription_id IN (SELECT id FROM prescriptions WHERE org_id = current_org()
  AND location_id IN (SELECT * FROM allowed_locations())
  AND practitioner_id IN (SELECT * FROM allowed_practitioners()))
```

`PrescriptionsTest.php` pins the prescriptions policy to the visits
policy's deparsed text, both RLS flags, the grant, the unique keys and the
non-cascading foreign keys, and proves org B can neither read nor write org
A's rows, through the sync endpoints or directly.

**The printed lock is enforced by the push endpoint** (`SyncOpApplier`'s
`applyPrintedLock`), not a trigger. Once a prescription's `printed_at` is
set, a delete of it, or an update that would change any column it names —
clearing or changing `printed_at` or `diagnosis` included — is rejected as
`prescription_printed`, and so is a `prescription_items` create, update or
delete whose parent (the one the payload names, and the one the row
currently has) is printed. The push that first sets `printed_at` finds the
row unprinted and is applied normally. An update that changes nothing on an
already-printed prescription — the same print pushed again from another
device — is `accepted` as a no-op: nothing is written (no `rev` bump, no
ledger or audit row) and the result carries the current `rev`. The parent
is read `FOR UPDATE`, which serialises an item write against a concurrent
first print of the same prescription. A role that bypasses the endpoint
(`clintra_owner` in a migration, `clintra_fixtures` in a test) is not held
to the lock; the API has no other write path to these tables.

**Actor rule:** In an identity-enforced organization, the push endpoint
verifies the person's signed op, rejects a mismatched actor and checks that
the proven practitioner's visits contain the prescription
(`SyncPushController::applyProven`, `SyncOpApplier::claimsProvenActor`,
`SyncOpApplier::isClinicalPractitioner`). The policy itself remains scoped
more broadly. In an unenforced organization, the actor column is only an
in-organization claim and the web's `not_prescriber` rule remains the
practitioner check (`web/src/db/prescriptions.ts`,
`SyncOpApplier::claimsActorInOrg`).

## Practitioners

`practitioners` became a syncable table
(`2026_09_12_000027_add_profile_and_rev_to_practitioners.php`,
`docs/schema.md`'s v18 additions) so the owner can edit each
practitioner's name, title and syndicate number from settings. It gained
`syndicate_number varchar(50) NULL` and the same `rev` column and
`practitioners_enforce_rev` trigger (`enforce_row_rev()`) every other
syncable table carries. **Nothing about access changed:** its policy is
still `practitioners_scope`, `org_id = current_org()` for `USING` and
`WITH CHECK`, and `clintra_app` still holds the table-level `SELECT,
INSERT, UPDATE, DELETE` it always had — a table-level grant already covers
a new column, and the policy filters rows, not columns. (000071 later
narrowed the grant to `SELECT, UPDATE`, and 000072 added the specialty term
to the policy; see "Tenant scope".)
`PractitionerProfileSyncTest.php` pins the policy text, both RLS flags and
the grant, and proves org B can neither read nor update org A's rows,
through the sync endpoints or directly.

**The push endpoint allows a profile edit and nothing else**
(`SyncOpApplier`'s profile rule, `SyncableTables::PROFILE_ONLY_COLUMNS`).
Practitioners are created only by provisioning, so a pushed `create` or
`delete` is rejected as `practitioner_not_editable`; an `update` may change
only `full_name`, `title` and `syndicate_number`, and any other column its
payload names with a value different from the stored one is rejected the
same way. The profile is validated as the device validates it — a name
that is empty once trimmed, a title that is not a string, or a syndicate
number over 50 characters is `practitioner_profile_invalid`. `title` is
`NOT NULL` and `""` means "no title"; since Laravel's global
`ConvertEmptyStringsToNull` middleware delivers a pushed `""` as `null`,
the applier stores a `null` title as `""` (practitioners only).

`register_device` returns each practitioner's `syndicate_number` and `rev`
(`2026_09_12_000028_add_practitioner_profile_to_register_device.php`, the
000025 body otherwise byte-for-byte; `clintra_register`'s `SELECT` on
`practitioners` is table-level, so no grant changed), and bootstrap returns
every practitioner of the org in a sixth stage, appended after
`prescription_items` so an older cursor keeps its meaning.

**Owner-only profile editing remains a server gap.** The web writer applies
`not_owner` (`web/src/db/practitioners.ts`), but the policy admits any
membership in the organization. In an enforced organization, the push
endpoint proves the actor and checks its permission catalogue; that catalogue
does not require an owner role or a permission for `practitioners`
(`SyncOpApplier::requiredPermissions`). In an unenforced organization,
`SyncOpApplier::claimsActorInOrg` accepts an in-organization actor claim and
performs no permission check. The device token remains bound to the
registering membership in either case.

## Care plans

`care_plans` and `care_plan_items` were declared in v1
(`2026_09_11_170024`/`170025`) with policies from
`2026_09_11_170029_enable_rls_policies.php` and no writer.
`2026_09_12_000030_make_care_plans_syncable.php` (`docs/schema.md`'s v20
additions) makes them syncable and narrows both policies.

**Old → new policies** (both `USING` and `WITH CHECK`, before and after):

```sql
-- care_plans_scope, old
org_id = current_org()

-- care_plans_scope, new: the visits (and prescriptions) expression, verbatim
org_id = current_org()
AND location_id IN (SELECT * FROM allowed_locations())
AND practitioner_id IN (SELECT * FROM allowed_practitioners())

-- care_plan_items_scope, old
care_plan_id IN (SELECT id FROM care_plans WHERE org_id = current_org())

-- care_plan_items_scope, new
care_plan_id IN (SELECT id FROM care_plans WHERE org_id = current_org()
  AND location_id IN (SELECT * FROM allowed_locations())
  AND practitioner_id IN (SELECT * FROM allowed_practitioners()))
```

A care plan carries a practitioner and is clinical data about one patient's
treatment, so it is scoped like that practitioner's visits: a membership
limited to other locations or to another practitioner sees neither the plan
nor its sessions. `CarePlansTest.php` pins `care_plans_scope` to the visits
policy's deparsed text and `care_plan_items_scope` to `prescription_items`'
with the parent swapped, and proves both the cross-org and the
cross-location/practitioner isolation, through the sync endpoints and
directly.

**The policies are changed only on empty tables.** Narrowing a policy over
existing rows could hide them from the memberships that wrote them, so the
migration first asserts that both tables are empty and aborts otherwise.
A `SELECT` cannot make that check: the migration runs as `clintra_owner`,
which `FORCE` binds and which has no membership, so it sees zero rows of any
table. Validating a `CHECK` constraint is not subject to RLS — Postgres
scans the table itself — so the guard adds `CHECK (false)` to each table and
drops it again: on an empty table nothing is left behind; on a table with a
row it raises "`<table>` is not empty", before any change. No RLS flag,
policy, role or grant is touched by the check (`CarePlansTest.php` inserts a
row only `clintra_fixtures` can see, and asserts the abort, the unchanged
policies and that no guard constraint is left).

Every per-table object, next to its prescriptions counterpart:

| Object | care_plans | prescriptions | care_plan_items | prescription_items |
|---|---|---|---|---|
| RLS | ENABLE + FORCE (since v1) | ENABLE + FORCE | ENABLE + FORCE (since v1) | ENABLE + FORCE |
| Policy | `care_plans_scope`, visits expression, USING + WITH CHECK (was org only) | `prescriptions_scope`, same expression | `care_plan_items_scope`, through `care_plans` (was org only) | `prescription_items_scope`, through `prescriptions` |
| `clintra_app` grant | SELECT, INSERT, UPDATE, DELETE (since v1, unchanged; DELETE revoked in 000071) | same (DELETE kept) | same as care_plans | same (DELETE kept) |
| `rev` | integer NOT NULL DEFAULT 1 (added) | same | same (added) | same |
| Trigger | `care_plans_enforce_rev` → `enforce_row_rev()` (added) | `prescriptions_enforce_rev` | `care_plan_items_enforce_rev` (added) | `prescription_items_enforce_rev` |
| Unique keys | — | (location_id, issued_year, series, number), (visit_id) | — | — |
| Plain indexes | org_id | org_id, location_id | care_plan_id, visit_id (added) | prescription_id |
| Nullable change | — | — | `visit_id` NOT NULL → NULL | — |
| Foreign keys | org, location, template, patient, practitioner; all RESTRICT | org, location, visit, patient, practitioner, created_by; RESTRICT | care_plan_id, service_id, visit_id, depends_on_item_id; all RESTRICT | prescription_id; RESTRICT |
| Sync | `NAMES`, `DIRECT_ORG_ID_TABLES`, `CARE_PLAN_STATUSES` | `NAMES`, `DIRECT_ORG_ID_TABLES`, `ACTOR_COLUMNS`, number columns | `NAMES`, `CARE_PLAN_STATUSES`, `CARE_PLAN_ITEM_FIXED_COLUMNS` | `NAMES`, `PRINTED_LOCK_CHILDREN` |
| Bootstrap | stage 8 | stage 3 | stage 9 | stage 4 |

Neither table has an actor column, so neither is in `ACTOR_COLUMNS` (none
was added). `clintra_fixtures` (test-only) holds the same privileges on both
as on every other table; no provisioning role holds any.

**The push endpoint's care plan rule** (`SyncOpApplier::applyCarePlanRule`):
a delete of either table is `care_plan_immutable`; so is a session update
that changes `care_plan_id`, `service_id` or `sequence`. A plan status
outside `active`/`stopped`, a session status outside `planned`/`skipped`,
and a `care_plans.paid` other than 0 are `care_plan_invalid`, and so is a
session `visit_id` that does not name a visit — visible to the caller — of
the plan's own patient and practitioner.

**Plan practitioner rule remains a server gap.** The web writer applies
`not_plan_practitioner` (`web/src/db/carePlans.ts`), while the policy admits
any membership in the plan's practitioner scope. In an enforced organization,
the push endpoint proves the actor and checks its permission catalogue, but
`SyncOpApplier::requiredPermissions` has no care-plan practitioner rule. In
an unenforced organization it accepts an in-organization actor claim without
a permission check (`SyncOpApplier::claimsActorInOrg`).

## Sequence-backed audit ordering

Every provisioning function computed `audit_log.seq` the same way: `SELECT
COALESCE(MAX(seq), 0) + 1`, inside the same transaction as the audit row
itself — the same pattern the web app's local IndexedDB store used for its
own `seq` counter before commit `236e2e2` fixed it there. The two
concurrency models are different, though, and the fix that worked for one
didn't carry over: a single IndexedDB instance has one writer at a time,
so "reserved inside the same transaction" is airtight there. A Postgres
database has many concurrent connections, and two different transactions
can both read the same `MAX(seq)` before either commits — "same
transaction" guarantees nothing about a *different* transaction doing the
same read concurrently.

Checked first, since the failure mode depends on it:
`audit_log.seq` carries a `UNIQUE` constraint
(`2026_09_11_170021_create_audit_log_table.php`). So the actual bug wasn't
silent ambiguity (two rows quietly sharing an order) — it was a
unique-violation on the second transaction to commit, rolling back
*everything else* in that transaction along with it. A rare, real
concurrent registration or provisioning call could fail outright over an
unrelated table's constraint, indistinguishable from any other generic
failure to whoever was retrying it.

Fixed by `2026_09_12_000010_sequence_backed_audit_seq.php`: `seq` is now a
real Postgres identity column (`GENERATED BY DEFAULT AS IDENTITY`),
started one past whatever the current max was at migration time (computed
live in a `DO` block, not hardcoded — so an already-provisioned database's
existing rows never collide with a freshly-generated one, and a
migration run against an empty CI database starts at 1). `nextval()` is
atomic under concurrency by construction; a read-then-write pair never is.
Every `INSERT INTO audit_log` across all three provisioning functions now
omits `seq` entirely, letting Postgres assign it.

**This also meant revoking `SELECT` on `audit_log` from all three
provisioning roles** — `SELECT MAX(seq)` was the only reason any of them
had it (see "One role per provisioning function" above). Checked
empirically before revoking anything, the same way the grants themselves
were checked: does an identity column's underlying sequence need its own
`USAGE` grant for a role that already has `INSERT` on the table? No —
confirmed directly (a throwaway table, an identity column, a role granted
`INSERT` only, no `USAGE` anywhere) that the `INSERT` succeeds without it.
Postgres treats an identity column's sequence as an implicit part of the
table for this purpose; `USAGE` only matters for a role calling
`nextval()`/`currval()`/`setval()` directly, which nothing here does
anymore. `clintra_app` was not touched here.
`tests/Feature/Rls/ProvisioningRoleGrantsTest.php` now asserts all three
roles hold `INSERT`-only on `audit_log`, failing if anything ever
re-grants `SELECT` there without a fresh reason.

**Correction**: an earlier version of this section (and of
`2026_09_12_000010_sequence_backed_audit_seq.php`'s own comment) claimed
`clintra_app` "holds no grant on `audit_log` at all" — that was wrong.
`clintra_app` has held full `SELECT`/`INSERT`/`UPDATE`/`DELETE` on
`audit_log` since the table was created, via the standard
`EnablesRowLevelSecurity` grant every table gets
(`2026_09_11_170021_create_audit_log_table.php`). What actually made the
claim's *conclusion* true (nothing today can effectively update or delete
an audit row through `clintra_app`) was the absence of any `UPDATE`/
`DELETE` **policy** — with `FORCE ROW LEVEL SECURITY` and no matching
policy, the grant exists but can never take effect. That is one policy
away from a forgeable audit trail, not a structurally safe state: adding
an `UPDATE`/`DELETE` policy later, for any reason, would silently
reactivate a grant nobody meant to leave live. See "Redundant grants
revoked, not just inert" below for the fix.

**Concurrency proof**: `tests/Feature/Rls/AuditLogSequenceTest.php` runs
two completely independent, valid `register_device` calls — different
orgs, different codes, no shared row — via two genuinely separate OS
processes (`tests/scripts/register_device_race.php`, the same
`proc_open()` harness `RegisterDeviceValidationTest.php`'s single-use race
test uses; `pcntl_fork()` isn't available on Windows). Before this fix,
this exact scenario could make one of the two calls fail outright on the
other's `MAX(seq)` collision, despite both codes and phones being
perfectly valid. Now both always succeed, and all four resulting audit
rows (two per registration) get pairwise-distinct, strictly increasing
`seq` values. A second test reproduces the migration's own `DO` block
against a throwaway table pre-seeded with "existing" high `seq` values,
confirming those rows keep their exact values untouched and a fresh row
lands strictly above the old max — the property that makes running this
migration against an already-provisioned database safe.

**Not addressed here, and explicitly out of scope for this step**: the
web app's local `audit_log.seq` (per-device, Dexie-only) and the API's
identity column (database-global) are two unrelated counters with no
reconciliation between them — there is no sync mechanism yet that pushes a
device's local audit rows to the API at all, so nothing today assumes a
client-assigned `seq` value means anything on the server. Neither
`register_device`'s bootstrap response nor any provisioning function
accepts a caller-supplied `seq` — every `audit_log` row the server writes
is server-created, for its own server-side actions, not a client's synced
history. Designing that reconciliation is future work; see
`docs/schema.md`'s new "v11 additions" section.

## One organization's sync writes commit in seq order

`sync_ledger.seq` is the pull cursor ("The sync pull endpoint" below), and
an identity value is assigned when the row is inserted, not when its
transaction commits. Two push transactions of one organization running at
once could therefore commit out of seq order: push 1 inserts seq 41 and is
still applying its next op, push 2 inserts seq 42 and commits. A device that
pulls at that moment receives 42, stores cursor 42, and never asks for 41
again — once push 1 commits, its row sits below every cursor that matters.
Nothing reports the loss; the device simply never has that row.

**Fix**: every transaction that inserts into `sync_ledger` first takes
`pg_advisory_xact_lock(hashtextextended('sync_seq:' || org_id::text, 0))`
for its own organization (`App\Support\Sync\SyncSeqLock`, with
`current_org()` as the organization), before its first insert, and holds it
until it commits — a transaction-scoped advisory lock, released by the
commit or rollback itself. The two writers:

- `SyncPushController::push` takes it once per request, after the token's
  membership is resolved and before the first op is applied, so every op of
  the batch runs under it.
- `StaffController::store` takes it before calling `add_staff_member`, so it
  is held before the function's first write and through the ledger rows
  written after it.

Both run inside `ApplyMembership`'s request transaction, so the lock is held
to that transaction's commit. Within one organization the next seq is
therefore assigned only after the previous writer has committed, and seq
order equals commit order; a pull can see a seq only once every lower seq
of its organization is committed. The key is per organization, so other
organizations never wait on each other, and seq stays one global identity
(other organizations' values interleave, invisible through RLS, as before).
Taking the lock before any write — rather than just before the ledger
insert — keeps it the first lock every writer of an organization takes,
so a push can never hold a row lock another push waits for while waiting
for the advisory lock itself. Pulls take no lock. An advisory lock needs no
grant, so no role changed. `device_audit_log` (`docs/audit-sync.md`) shares
the same key and rule.

`tests/Feature/Rls/SyncSeqOrderTest.php`: while one connection holds a push
(or a staff add) open, a second connection's `pg_try_advisory_xact_lock` on
that organization's key returns false and on another organization's key
true; and a push from a second device, started in its own process while
the first push is open, waits for it, so a pull run between the two (in a
third process) followed by a pull from its cursor receives both rows. With
the lock removed, all three fail — the third by losing the first push's row.

## Audit attribution is enforced in the database, not application code

`audit_log_insert`'s `WITH CHECK` originally scoped only the row's org
(`org_id = current_org()`, `2026_09_11_170029_enable_rls_policies.php:178`)
— it said nothing about whether the row's `actor_membership_id` was
actually the membership doing the writing. Any membership inside an org
could `INSERT` an audit row naming any *other* membership in that same org
as the actor. The audit trail is the only record of who did what in this
system; an actor column forgeable from inside the org it audits isn't
evidence, it's a claim.

`2026_09_12_000011_enforce_audit_attribution.php` ANDs a second condition
onto the same policy: `actor_membership_id = current_membership()`.
`current_membership()` (defined alongside `current_org()` in the RLS
helpers migration) is a plain function — not `SECURITY DEFINER`, no
`BYPASSRLS` involved — that reads the session's own declared
`app.membership_id`; already `EXECUTE`-granted to `clintra_app`, so no new
grant was needed. Org scoping, the `SELECT` policy, and the deliberate
absence of any `UPDATE`/`DELETE` policy (audit history stays immutable by
construction) are all untouched.

**The three provisioning functions are unaffected — confirmed, not
assumed.** `provision_organization`, `mint_activation_code`, and
`register_device` all write `audit_log` rows as their own owning roles
(`clintra_provision`/`clintra_mint`/`clintra_register`), each
`SECURITY DEFINER` and `BYPASSRLS`. `BYPASSRLS` means every RLS policy —
including this new check — never applies to their execution at all,
regardless of what the policy says; the actor they write is always a
membership id the function itself resolved server-side
(`v_membership_id`/`v_owner_membership_id`), never one taken from a
caller's payload. Confirmed by grepping `app/` and every migration for
`audit_log` writes: the only three call sites are these three functions,
and the full test suite — including `ProvisioningTest.php`,
`MintActivationCodeTest.php`, and `DeviceRegistrationTest.php`, none of
which changed for this migration — still passes unmodified with the new
policy in place. Nothing today writes an audit row through the ordinary,
RLS-bound `clintra_app` connection at all (no entity endpoints exist
yet), so there was no existing legitimate use this narrows.

Behavioral coverage in `tests/Feature/Rls/AuditLogAttributionTest.php`: a
membership can insert an audit row attributed to itself; the same
membership attributing one to a *different* membership in the same org is
rejected (`42501`); a cross-org insert is still rejected, confirming the
original check wasn't weakened by ANDing the new one onto it.

## Device audit rows

`device_audit_log` (`2026_09_12_000034_create_device_audit_log_table.php`,
`docs/schema.md`'s v22 additions, `docs/audit-sync.md`) holds every device's
local audit rows, so the owner sees who did what on any device. It is a
table of its own, not rows in `audit_log`, because the two kinds of row say
different things. An `audit_log` row is the server's evidence: its actor is
the token's membership, which `audit_log_insert` checks. A device audit
row's actor is the person signed in by PIN on that device — which the
server cannot see, since every device token is bound to the owner who
registered the device (`docs/auth-plan.md`). Requiring the token's
membership as the actor would name the owner on every row, so the actor is
accepted as the device's claim, limited to the organization's members, and
what the server does know is stored beside it: `pushed_by_membership_id`
(checked against `current_membership()`) and `device_id` (the token's
device, set by the push endpoint). `audit_log`, its policies and its grants
are unchanged, and `docs/sync-plan.md`'s Q1/Q13 still hold for it.

| Object | device_audit_log | audit_log (for comparison) |
|---|---|---|
| RLS | ENABLE + FORCE | ENABLE + FORCE |
| SELECT policy | `device_audit_log_select`: org + location tag + practitioner tag | `audit_log_select`: org |
| INSERT policy | `device_audit_log_insert`: the SELECT expression + pusher = `current_membership()` + actor and device of `current_org()` | `audit_log_insert`: org + actor = `current_membership()` |
| UPDATE / DELETE policy | none | none |
| `clintra_app` grant | SELECT, INSERT (granted alone, not the trait's four) | SELECT, INSERT (UPDATE, DELETE revoked) |
| Provisioning roles | nothing | INSERT (their own server rows) |
| `seq` | identity, GENERATED ALWAYS, UNIQUE | identity, BY DEFAULT, UNIQUE |
| Foreign keys | org, location, practitioner, actor, pusher, device; all RESTRICT | org, actor; RESTRICT |

```sql
-- device_audit_log_select (USING)
org_id = current_org()
AND (location_id IS NULL OR location_id IN (SELECT * FROM allowed_locations()))
AND (practitioner_id IS NULL OR practitioner_id IN (SELECT * FROM allowed_practitioners()))

-- device_audit_log_insert (WITH CHECK): the same, and
AND pushed_by_membership_id = current_membership()
AND actor_membership_id IN (SELECT id FROM memberships WHERE org_id = current_org())
AND device_id IN (SELECT id FROM device WHERE org_id = current_org())
```

A null tag means organization-wide (an entity with no location or
practitioner: a patient, a service, a membership). Each `OR` branch sits
inside an `AND` with `org_id = current_org()`, so none is reachable without
a membership ("A worked failure: specialty_templates' OR clause").

**Append-only, two layers.** No UPDATE or DELETE policy exists, and
`clintra_app` holds no UPDATE or DELETE grant — a refused statement fails
with `42501` on the grant, as on `audit_log`. `clintra_owner` is bound by
FORCE and has no policy for either command, so its UPDATE and DELETE affect
zero rows. No trigger refuses them for every role: `clintra_fixtures`
(test-only, `BYPASSRLS`) is what the Pest cleanup and the live run's org
removal delete through. `seq` is `GENERATED ALWAYS`, so no writer supplies
one (`428C9`).

**Actor proof:** In an identity-enforced organization, every device audit row
must have a live credential on that device and a valid signature; its actor
must equal the credential's active person (`DeviceAuditPusher::proof`). In an
unenforced organization, the actor is an in-organization claim
(`DeviceAuditPusher::refusal`). The device token's membership remains the
recorded pusher in both cases (`DeviceAuditPusher::store`).

**The endpoints** (`App\Http\Controllers\DeviceAuditController`), behind
the `membership` middleware and `throttle:sync`, on the RLS-bound
`clintra_app` connection, like the sync endpoints and separate from them —
an audit row is not a sync op, writes no `sync_ledger` row and no
`audit_log` row, and never enters a device's sync review:

- `POST /api/audit/push` — 1 to 200 rows (the request refuses any other
  size with 422). It takes the organization's sync lock before the first
  insert ("One organization's sync writes commit in seq order"). Each row
  gets its own result and savepoint (`App\Support\Sync\DeviceAuditPusher`):
  `accepted`; `duplicate` (the id is stored with the same content —
  nothing written, so a resend is a no-op); `rejected` with `audit_invalid`
  (a field that does not parse, a before/after that does not match the
  action, more than 64 KB of JSON), `org_mismatch`, `unknown_entity`
  (outside `SyncableTables::NAMES` and `users`), `audit_secret_field` (a
  `memberships` record with `pin_hash` or `pin_salt`), `actor_not_in_org`,
  `scope_mismatch` (a tag that disagrees with the record's own
  `location_id`/`practitioner_id`, a `practitioners` row not tagged with
  itself, or a tag outside the pusher's scope) or `audit_id_taken` (the id
  is stored with other content, or is another organization's); `failed`
  (`internal_error`, reported) for anything else. `pushed_by_membership_id`
  and `device_id` are the token's, whatever the body says. Laravel's global
  `TrimStrings` and `ConvertEmptyStringsToNull` skip this route
  (`bootstrap/app.php`), so a record is stored as the device wrote it and a
  resend matches it.
- `GET /api/audit/pull?cursor=` — the organization's rows other devices
  wrote, `seq` order, 200 a page (`App\Support\Sync\DeviceAuditPuller`).
  The calling device's own rows are left out. No cursor: the first page
  starts at the first visible row whose `at` falls in the last 14 Cairo days
  (`SyncWindow::AUDIT_FIRST_PULL_DAYS`), or at the caller's end when there
  is none. A cursor above the caller's visible maximum is 422
  `invalid_cursor`. `pushed_by_membership_id` and `received_at` are not
  sent.

`DeviceAuditSyncTest.php` covers each status and reason, the token's
membership and device overriding the body, a resend, a refused row amid
accepted ones, the batch limits, cross-organization pushes and pulls,
paging, the first pull's window and the own-device exclusion;
`SyncSeqOrderTest.php` proves the audit push holds the shared lock.

`DeviceAuditLogTest.php` pins both RLS flags, both policies' deparsed text,
the grants (clintra_app's exactly SELECT and INSERT; none for any other
role), the identity, the indexes, the foreign keys and the action check,
and proves the cross-organization and listed-location isolation, the
refused UPDATE/DELETE, the pusher check and the accepted claimed actor.

## Actor attribution

Six columns say who acted on a synced row
(`App\Support\Sync\SyncableTables::ACTOR_COLUMNS`): `visits.created_by`,
`payments.created_by`, `prescriptions.created_by`, `messages.created_by`,
`message_templates.updated_by` and `cash_close.closed_by`. They are the
only columns of a synced table that reference `memberships` as an actor
(`membership_locations` and `membership_practitioners` reference the
membership they describe, not who wrote them). The push used to overwrite
every one with the token's membership — the owner who registered the
device, for every device — so after a pull each device's "سجّله …" byline,
cash close, invoice and receipt named the owner instead of the person who
acted.

They follow the device audit rows' rule (`docs/audit-sync.md`'s decision
2), applied by `SyncOpApplier::claimsActorInOrg` and `buildAttributes`:

- **A claim naming a membership of the token's organization** — active or
  not, so a row written offline before a deactivation still goes up — is
  stored as sent.
- **Any other claim** (another organization's membership, a uuid that is
  no membership, anything but a uuid) refuses the op as `rejected` /
  `actor_not_in_org`, before any write; the device lists it for review
  (`web/src/sync/reviewSummary.ts`).
- **An absent or null claim** falls back to the token's membership.
- **Where the column is not written** — a delete, and a message marked sent
  (an append-only update keeps its creator) — the claim is not checked.

`sync_ledger.actor_membership_id` and the server's own `audit_log` rows
keep the token's membership, the proven sender; `audit_log_insert`'s
`actor_membership_id = current_membership()` is unchanged.

**Attribution only.** No permission check reads the claim: every policy
compares `current_membership()`, `current_org()`, `allowed_locations()`
and `allowed_practitioners()`, all derived from the token's membership.
No policy constrains an actor column (only `audit_log` and
`device_audit_log` pin a column to `current_membership()`, and neither is
one of the six), so no migration came with this; the foreign keys to
`memberships` do not see RLS, which is why the organization check is made
in the applier. The gap is the device audit rows' one: a device with a
stolen token could name any staff member of its own organization. It
closes with the backlog's server-side per-person identity (a proof of the
acting membership per request), which turns the claim into a check.

Tested by `tests/Feature/Rls/ActorAttributionTest.php` (each column: a
same-org claim kept, a cross-org claim refused, an absent claim falling
back) and the live run's scenario 10 (`web/e2e-live/README.md`).

## Redundant grants revoked, not just inert

`audit_log` and `sync_ledger` are both meant to be append-only, and both
relied on the same structural pattern to get there: the standard
`EnablesRowLevelSecurity` grant gives `clintra_app` full
`SELECT`/`INSERT`/`UPDATE`/`DELETE` on every table, and neither of these
two ever had an `UPDATE`/`DELETE` *policy* — so with `FORCE ROW LEVEL
SECURITY`, those two privileges affected zero rows regardless of holding
the grant. Correct in practice, but a single-layer guarantee: adding an
`UPDATE`/`DELETE` policy to either table later, for any unrelated reason,
would silently reactivate a grant nobody meant to leave live. The audit
trail is the only record of who did what, and the sync ledger is the only
receipt of what actually synced — one policy away from a forgeable
history isn't the same guarantee as two independent layers both saying
no.

`2026_09_12_000015_revoke_inert_write_grants.php` revokes `UPDATE` and
`DELETE` on both tables from `clintra_app` directly. `SELECT`/`INSERT`
are untouched. `tests/Feature/Rls/AppendOnlyGrantsTest.php` asserts the
grant itself is gone, not just its effect.

**This also corrects a factual error from two earlier sessions**: both
`2026_09_12_000010_sequence_backed_audit_seq.php`'s own comment and this
document's "Sequence-backed audit ordering" section above claimed
`clintra_app` "holds no grant on `audit_log` at all." That was never
true — `clintra_app` held the standard full-CRUD grant on `audit_log`
from the moment the table was created. Both are corrected above and here.

## Fixed columns of synced tables

The same standard grant gave `clintra_app` `UPDATE` on every column of
every synced table, so within its own clinic a device could push an update
that rewrote who recorded a prescription or payment and when, or moved a
prescription, invoice or payment to another patient, visit or invoice. RLS
keeps all of that inside the organization; it says nothing about which
columns may change.

`2026_09_12_000083` (memberships, practitioners) and
`2026_09_12_000088_narrow_synced_table_updates.php` (every other synced
table) replace the table-level `UPDATE` with the columns devices actually
change, found from every update path in `web/src/db` and the columns the
web unit tests see change. The sync applier compares a pushed whole-row
update with the stored row: a fixed column carrying its stored value is
left out of the `UPDATE`; one that would change refuses the op
(`column_not_writable`, which the device shows in its sync review). A table
with no writable column (payments, membership links) refuses every update.
Visits keep `patient_id`, `created_by` and `created_at` writable on purpose:
a new booking reuses a freed slot's row. `tests/Feature/Rls/SyncedFixedColumnsTest.php`
asserts each table's grant and the push outcomes.

## Hardening pass: hand-rolled token verification in ApplyMembership

`ApplyMembership` carries the entire isolation guarantee for every
membership-gated route, so its manual token check (see above: it can't use
Sanctum's own guard, which would try to load the RLS-protected `device`
table before any membership is known) was audited line by line against a
checklist, each backed by a test in
`tests/Feature/Rls/ApplyMembershipHardeningTest.php`:

- Token comparison uses `hash_equals`, not `===` — checked structurally
  (asserts the source contains `hash_equals(` and never a loose comparison
  against a `hash()` call) as well as behaviorally.
- An expired token (`expires_at` in the past) is rejected.
- A deleted token row is rejected (nothing to find `hash_equals` against).
- A token whose `device` row was deleted is rejected, via `device_exists()`
  above.
- A token whose membership has `is_active = false` is rejected — caught by
  `current_org()`'s own `is_active = true` scoping, not by
  `ApplyMembership` reading `memberships` directly.
- A token whose membership moved to a different org reads the *new* org's
  data on the very next request, never the old one — by construction,
  since `current_org()` re-resolves live from `memberships` on every call
  and nothing about org scope is ever cached at token-issuance time.
- A malformed `Authorization` header — no `Bearer` prefix, empty, no `|`
  separator, or a non-numeric/oversized id segment — returns 401, never
  500. This was a real bug, not a hypothetical: before validating the id
  segment with `ctype_digit()`, a header like `Bearer abc|xyz` reached
  `DB::table('personal_access_tokens')->where('id', 'abc')`, and Postgres
  raising `SQLSTATE[22P02]: invalid input syntax for type bigint` bubbled
  up as an uncaught `QueryException` — a 500, with the raw query text
  visible in the response under `APP_DEBUG=true`. Fixed by rejecting any
  id segment that isn't all-digits and at most 18 characters *before* it
  reaches a query.

Every rejection path returns the exact same generic 401 body
(`{"error": "unauthenticated", "message": "..."}"`) — none of the above are
distinguished from each other in the response.

## Hardening pass: the timezone bug class

A naive `DateTimeInterface` passed straight into `insert()`/`update()`/a
raw binding gets formatted by Laravel's query grammar as `Y-m-d H:i:s` with
no UTC offset; Postgres then interprets it under its own session timezone,
which silently corrupts the value whenever that differs from
`config('app.timezone')` (`Africa/Cairo`) — see
`tests/Support/RlsFixtures.php`'s `normalizeTimestamps()` doc comment for
the exact failure this caused (an "expired one minute ago" fixture landed
hours in the future against a UTC-default CI Postgres, silently passing
locally where Postgres happened to default to Cairo too).

A full grep of the API for every `now()`/`Carbon`/`DateTime` instance
reaching `insert()`, `update()`, or a raw query binding turned up, and
fixed the same way (`->toIso8601String()`, which encodes an explicit
offset Postgres can't misinterpret): `ApplyMembership`'s `last_used_at`
update, `CrossOrgInsertRejectedTest`'s raw `created_at` insert, and
`RlsFixtures`'s `makeOrganization`/`makePatient`/`makeVisit`/
`makeAuditLog`/`makeActivationCode`/`makeDevice` fixture helpers (the
latter now all route through the shared `normalizeTimestamps()` helper
instead of each guarding this individually). No other call site in
`app/` passes a raw `DateTimeInterface` to a write.

Because this bug class only surfaces when the app's timezone and
Postgres's session timezone genuinely disagree, and `Africa/Cairo` (the
app) happened to match this developer's local Postgres default, CI's
Postgres service now sets `TZ: America/Los_Angeles` — deliberately neither
UTC (Postgres's own default, which is what actually caught this bug the
first time) nor Cairo, so this whole class of bug fails loudly in CI by
default instead of depending on which timezone a fresh container happens
to pick.

## Hardening pass: log hygiene

Verified that a clean, fully-passing test run writes **zero lines** to
`storage/logs/laravel.log` — Laravel only logs uncaught exceptions or
explicit `Log::` calls, and every credential-failure path here (bad code,
expired code, malformed header, validation failure) is caught and
converted to a JSON response before it would ever reach the exception
handler's `report()` path. `tests/Feature/Rls/DeviceRegistrationTest.php`
now asserts this directly for both directions: a **failed** registration
attempt (wrong code) never writes the attempted code or its hash to the
log, and a **successful** registration — the one request that legitimately
carries a plaintext token, a token hash, and a membership's
`pin_hash`/`pin_salt` all at once, in its response body — never writes any
of those, or the three DB connection passwords, to the log either.

## The sync push endpoint

`POST /api/sync/push` (`App\Http\Controllers\SyncPushController`,
`App\Support\Sync\SyncOpApplier`) is the first entity write path that
runs through the ordinary, RLS-bound `clintra_app` connection rather than
a `SECURITY DEFINER`/`BYPASSRLS` function — everything before it
(provisioning, registration) existed specifically to bootstrap around RLS;
this is the first thing RLS is actually meant to constrain in the way
every other future entity endpoint will inherit. It matches
`SyncTransport.pushOps` exactly (`web/src/sync/transport.ts`): an array of
ops in, one result per op out, same order, behind the `membership`
middleware.

**The syncable-table list, and one deliberate exclusion.** The 14
tables `2026_09_12_000012_add_row_versioning.php` gave a `rev` column, plus
`prescriptions` and `prescription_items`, which carry `rev` from their own
creation (see "Prescriptions" above), and `practitioners`, which gained it
with its profile (see "Practitioners" above) —
derived from what `web/src/db/mutate.ts` callers actually pass as
`entity:`, not the full v1 table list. `users` stays excluded here too,
for the same reason: no single owning org.

**A group applies whole or not at all.** An op may carry `group_id` (a
uuid). Consecutive ops sharing one are a single change: a queue
reorder's, "send to end of queue"'s and its undo's position moves
(`web/src/db/visitQueue.ts`), and a doctor's switch between slots and
queue — every visit it renumbers and every schedule row it changes
(`web/src/db/scheduleModeSwitch.ts`). The device parks a visit below zero
where needed so no two visits ever share a position, statement by
statement, under `visits`' unique `[practitioner_id, visit_date,
position]`; written in any other order, a move hits that key and comes
back `failed`, which the device only retries
(`tests/Feature/Rls/QueuePositionGroupsPushTest.php`). `SyncPushController::applyGroup` applies them inside one
savepoint of the request's transaction, each still through
`SyncOpApplier::apply`. If any op is not `accepted` or `duplicate`, the
savepoint is rolled back (`SyncGroupRefused`): none of the group's rows,
ledger rows or audit rows stay, that op returns its own result (e.g.
`conflict_stale_rev` when another device moved one of the visits first),
every other op of the group returns `rejected` / `group_rejected`, and
every entity the group named is `blocked` for the rest of the batch. A
group that would otherwise have been half applied — its first visit
parked, the rest refused — cannot happen. No schema, RLS or grant change:
the savepoint runs on the same RLS-bound connection as any other op.

**An unknown entity is refused per op, not per batch.** `PushSyncOpsRequest`
checks only that `entity` is a string; `SyncOpApplier::apply` refuses an
entity outside `SyncableTables::NAMES` as `rejected` / `unknown_entity`,
before any query, so the name never reaches `DB::table()`. The rest of the
batch applies normally, and later ops on the same `entity_id` are
`blocked` as after any rejection. Before this, the request's `in:` rule
failed the whole batch with 422 — and a device that had queued a `users` op
(a staff member added locally, before "Adding staff" below) could never
upload anything again.

**Four result statuses, one meaning each** (`App\Support\Sync\SyncOpApplier`):

- `accepted` — applied; the response carries the new `rev`.
- `duplicate` — `op_id` already in `sync_ledger` with the same content
  (entity, entity_id, action, base_rev and payload), checked before any
  write, never reapplied (the brief's own idempotency rule). The content
  is read back from the ledger row (entity, entity_id, the rev it
  produced) and the audit row written with it (action, payload as
  stored); nothing extra is stored. An `op_id` already applied with any
  other content is `rejected` as `op_id_reused`: the op in front of the
  server was never written, so it is never reported as done.
- `rejected` — a genuine business conflict: a stale `base_rev` (edit
  conflict), an insert whose `entity_id` already has a row, a slot
  already occupied (`conflict_slot_taken` — see "Slot conflicts" below),
  or a write against a closed `day_state` row (`conflict_day_closed` —
  see "Closed days are immutable" below). For invoices and payments
  (see "Per-device number series" above): a create in a series other
  than the pushing device's own (`series_mismatch`), an update that would
  change a printed number — `series`, `number`, `issued_year`,
  `receipt_number` (`number_immutable`), or a create whose number is
  already taken within its series (`conflict_number_taken` — unreachable
  for a device that mints only in its own series, and never reported as
  `conflict_already_exists`, since the row it collided with is a
  different entity). The same three apply to prescriptions, plus a second
  prescription for a visit that already has one
  (`conflict_visit_has_prescription`, again never
  `conflict_already_exists`) and any write the printed lock refuses
  (`prescription_printed` — see "Prescriptions" above). On every table
  with an actor column, a claimed actor outside the token's organization
  (`actor_not_in_org` — see "Actor attribution" above). An
  `invoice_items` write, or an `invoices` update that changes `total`,
  when the invoice has any payment (`invoice_has_payment` — what an
  invoice bills changes only while it is unpaid; a payment's own update of
  `paid` and `status` changes no total and goes through). The payments are
  read through their own policy, so another organization's invoice never
  reads as paid: such an op is left to the write itself, which RLS refuses.
- `failed` — anything else: an org mismatch, a future-dated or
  out-of-window `created_at`, or a caught `QueryException` this class
  doesn't otherwise model (a foreign key pointing at nothing, for
  instance). Never leaks the underlying SQLSTATE or query text — every
  `QueryException` this class doesn't explicitly recognize is `report()`ed
  server-side and mapped to the single generic reason `internal_error`.

**Trust, per docs/sync-plan.md's Q12/Q13 — applied, not just decided.**
`sync_ledger.actor_membership_id` and `audit_log.actor_membership_id` are
always the token-resolved membership, whatever the payload claims. A
table's own actor column (`SyncableTables::ACTOR_COLUMNS`) is the device's
claim, held to the token's organization — see "Actor attribution" above.
`org_id` is different:
where a table's payload carries one directly (`SyncableTables::DIRECT_ORG_ID_TABLES`),
a mismatch against `current_org()` is checked explicitly and returns
`failed` with a clean `org_mismatch` reason, before any write is
attempted — for tables whose payload has no direct `org_id` at all, RLS's
own `WITH CHECK` catches a transitive mismatch (a `location_id` or
`practitioner_id` belonging to another org) as a `42501`, which this
class's generic `QueryException` handling still turns into a clean
`failed`/`internal_error` rather than surfacing the SQLSTATE.

**Same-entity_id blocking, not a general op DAG** (the controller, not the
applier — it sequences the batch and knows nothing else about ordering).
Once an op targeting a given `entity_id` returns `rejected` or `failed`,
every later op in the same batch targeting that same `entity_id` returns
`blocked` without being attempted. Ops on other entities are unaffected.
This is `docs/sync-plan.md`'s Q2 decision; the brief only mandates the
ops arrive in chronological order per device, which this endpoint trusts
and preserves rather than re-sorting.

**A real bug, caught before it shipped**: catching a `QueryException`
mid-transaction (to detect a unique-constraint violation on a slot table)
leaves Postgres refusing every further statement in that transaction
until a `ROLLBACK` — including the lookups slot-conflict resolution needs
to run immediately afterward, in the *same* transaction. Wrapping just the
risky `INSERT` in its own nested `DB::transaction()` makes Laravel issue a
real `SAVEPOINT` (automatic once transaction depth is greater than one)
and roll back to it on failure, leaving the outer transaction usable
afterward instead of permanently aborted. Found by running the slot-conflict
test, not by inspection — it failed with a raw "current transaction is
aborted" error before this fix.

## The sync pull endpoint

`GET /api/sync/pull` (`App\Http\Controllers\SyncPullController`,
`App\Support\Sync\SyncPuller`) matches `SyncTransport.pullSince` exactly
(`web/src/sync/transport.ts`): one opaque cursor in, a batch and a new
cursor out. Every page also carries a top-level `device_series` — the
requesting device's own number series, read through `device`'s own
policy — so a device registered before number series existed learns its
series on its next pull; `GET /api/sync/bootstrap` carries the same
field. Same connection as push — the ordinary, RLS-bound
`clintra_app` connection, behind the same `membership` middleware. No web
changes shipped alongside it; `HttpTransport` implementing the
`SyncTransport` interface against these two endpoints is a separate step.

**Org isolation is never a hand-written filter.** Every query in
`SyncPuller` reads either `sync_ledger` or one of the syncable entity
tables exactly as any other RLS-bound `clintra_app` query would — there is
no `->where('org_id', ...)` anywhere in the class to forget. `sync_ledger`'s
own `sync_ledger_select` policy (`org_id = current_org()`) scopes which
rows a cursor can ever see; each entity table's own SELECT policy scopes
the current-state lookup for that row's `payload`. A device holding
another org's cursor, or another org's `entity_id`, gets nothing back
through this path for the same reason `/api/isolation-probe` does — RLS
itself, not application logic, is what a missing filter would have had to
route around, and there's no code path here that could.

**The cursor is `sync_ledger.seq`** — the same global identity column
`audit_log.seq` already uses ("Sequence-backed audit ordering" above), one
counter shared across every org, not reset per org. `null`/absent means
"from the beginning" (`since = 0`); a cursor greater than the caller's own
RLS-scoped `MAX(seq)` is rejected outright with a 422 (`invalid_cursor`)
rather than silently answered as "nothing new" — a real client following
this contract could never legitimately hold a cursor ahead of what it can
see, so one arriving anyway is corrupted, forged, or borrowed from another
org's sequence space, and is treated as an error rather than hidden as an
empty page. A negative or non-integer cursor never reaches this check at
all — `PullSyncOpsRequest`'s `nullable|integer|min:0` rule rejects it with
a 422 first.

**Page size is 200, capped by fetching 201 and checking the count.** Kept
deliberately small: this response has to complete over a connection bad
enough that the offline-first architecture exists for in the first place
(`docs/reference/clintra-cli-brief.md`, section 1 — the app "opens and
works with the network down"). Each row's `payload` is a full entity (a
`visits` row has roughly twenty columns), so 200 keeps one page's JSON
small enough that a single round trip stays resumable within an ordinary
request timeout, instead of one giant page risking a timeout with no
partial progress to show for it. `has_more` tells the client whether to
keep calling with the newly returned cursor.

**The ledger doesn't store row content, so `payload` is read fresh at
pull time.** `sync_ledger` records that an `entity_id` changed and what
`rev` it reached — never the field values themselves. `SyncPuller`
resolves each row's current state with a plain `SELECT ... WHERE id = ?`
against that entity's own table at the moment of the pull, through that
table's own RLS policy, not a historical snapshot. `null` means the row
has since been deleted by this op or a later one — the pulling device's
own job to interpret once `HttpTransport` exists to hand it this response
at all.

**Two things this endpoint deliberately does not do, flagged rather than
guessed at** — both spelled out in `docs/sync-plan.md`'s Q9:

- **No 60-day windowing.** The brief bounds local storage to the last 60
  days and the next 60 days, but that only has an unambiguous meaning for
  entities with their own date (`visits.visit_date`, `day_state.date`).
  Most syncable tables — `patients`, `services`, `memberships` — have no
  principled date to filter by; a patient created 90 days ago can still
  have a visit tomorrow. Inventing a per-entity rule (e.g. windowing by
  `created_at`) risks silently starving a device of rows it still
  legitimately needs. This endpoint currently returns full history, no
  age cutoff, until a real rule exists.
- **A device's own ops are not excluded from its own pull.** Excluding
  them looked appealing — a device already knows what it just pushed —
  but breaks recovery from a push that succeeded server-side while its
  own response was lost in transit: with no other device around to later
  touch the same row, the pushing device would have no other way to ever
  learn the `rev` it needs for `base_rev` on its next edit. Pull is the
  one channel guaranteed to eventually tell a device its own outcome, so
  every row it's entitled to see through RLS is included regardless of
  which device wrote it.

## Messages and message templates

`messages` and `message_templates`
(`2026_09_12_000029_create_messages_tables.php`, `docs/schema.md`'s v19
additions) are new tables, and each one gets every per-table object the
prescriptions migration gave its tables:

| Object | messages | message_templates | prescriptions (for comparison) |
|---|---|---|---|
| RLS | ENABLE + FORCE | ENABLE + FORCE | ENABLE + FORCE |
| Policy | `messages_scope`, USING + WITH CHECK | `message_templates_scope`, USING + WITH CHECK | `prescriptions_scope`, USING + WITH CHECK |
| `clintra_app` grant | SELECT, INSERT, UPDATE, DELETE (DELETE revoked in 000071) | SELECT, INSERT, UPDATE, DELETE | same |
| `rev` | integer NOT NULL DEFAULT 1 | same | same |
| Trigger | `messages_enforce_rev` → `enforce_row_rev()` | `message_templates_enforce_rev` | `prescriptions_enforce_rev` |
| Checks | `messages_template_key_check` (six keys), `messages_channel_check` (whatsapp, sms) | `message_templates_key_check` (five editable keys) | — |
| Unique | — | (org_id, key) | (location_id, issued_year, series, number), (visit_id) |
| Plain indexes | org_id, location_id, patient_id, attempted_at | — (the unique key leads with org_id) | org_id, location_id |
| Foreign keys | org, location, patient, visit (nullable), created_by → memberships; all RESTRICT | org, updated_by → memberships; RESTRICT | org, location, visit, patient, practitioner, created_by; RESTRICT |
| Sync | `NAMES`, `DIRECT_ORG_ID_TABLES`, `ACTOR_COLUMNS` (created_by), `APPEND_ONLY_COLUMNS` | `NAMES`, `DIRECT_ORG_ID_TABLES`, `ACTOR_COLUMNS` (updated_by) | `NAMES`, `DIRECT_ORG_ID_TABLES`, `ACTOR_COLUMNS`, number columns |

`clintra_fixtures` (test-only) holds the same privileges on both as on every
other table; no provisioning role holds any.

**Policies.** `messages` uses the `invoices` expression verbatim and
`message_templates` the `practitioners` one:

```sql
-- invoices_scope and messages_scope (USING and WITH CHECK)
org_id = current_org() AND location_id IN (SELECT * FROM allowed_locations())

-- practitioners_scope and message_templates_scope (USING and WITH CHECK)
org_id = current_org()
```

A message carries no practitioner, and assistants send most of them for
every practitioner at their location, so it is scoped like an invoice: a
membership limited to listed locations sees only those locations'
messages. Template overrides are organization settings, scoped like
practitioners. `MessagesTest.php` pins both policies to their counterparts'
deparsed text, both RLS flags, the grants, the checks, the indexes and the
non-cascading foreign keys, and proves that org B can neither read nor
write org A's rows — through the sync endpoints or directly — and that a
location outside a membership's list hides its messages.

**The push endpoint keeps a message as it was written** (`SyncOpApplier`'s
message rule, `SyncableTables::APPEND_ONLY_COLUMNS`). A delete is
`message_immutable`; so is an update whose payload names any column other
than `marked_sent_at` with a value different from the stored one
(timestamps compare as instants; the actor column is left out, as for the
printed lock). An accepted update writes `marked_sent_at` only and leaves
`created_by` as the creator's. A create must carry a known template key, a
whatsapp or sms channel, an E.164 phone, a timestamp `attempted_at` and a
body not empty once trimmed (`message_invalid`). Template overrides may be
created, updated and deleted; a key outside the five editable ones or a
body that is empty or over 4000 characters is `template_invalid`. Laravel's
global `ConvertEmptyStringsToNull` middleware delivers a pushed `""` as
`null`, so an empty body arrives as `null`: both rules refuse it with their
own reason before the write, so it is neither stored nor left to the NOT
NULL column to surface as an `internal_error`.

Bootstrap returns the messages attempted inside the 60-day window (by
`attempted_at`, Cairo calendar days) and every template override of the
org, in stages 6 and 7, appended after `practitioners` so an older cursor
keeps its meaning.

**Owner-only template editing remains a server gap.** The web writer applies
`not_owner` (`web/src/db/messages.ts`), but the policy admits any membership
of the organization. In an enforced organization, the push endpoint proves
the actor and requires `messages.send`, which is not an owner-only rule
(`SyncOpApplier::requiredPermissions`). In an unenforced organization, it
accepts an in-organization actor claim without a permission check
(`SyncOpApplier::claimsActorInOrg`).

## The sync bootstrap endpoint

`GET /api/sync/bootstrap` (`App\Http\Controllers\SyncBootstrapController`,
`App\Support\Sync\SyncBootstrapPuller`) exists because `GET /api/sync/pull`'s
own ordering — strictly ascending `sync_ledger.seq`, oldest first — is
exactly backwards for the one scenario a *replacement* device actually
needs fast: a live clinic, mid-day, with today's schedule already
booked, and a fresh device that has to become useful before its owner's
patience runs out. `docs/dry-run.md`'s scenario 17 found this by running
it: a device with months of ledger history ahead of it would see the
org's *oldest* rows first and today's booked slots dead last.

**The fix is additive, not a change to `pull`'s own contract.** This
endpoint reads the *current state* of `day_state` and `visits` —
the two tables with a principled date — directly from those tables,
filtered to the brief's own 60-day-back/60-day-forward window
(`App\Support\Sync\SyncWindow::DAYS`, the same constant
`SyncOpApplier`'s clock-skew check uses), plus the `patients` those
windowed visits reference, so a name renders instead of a bare id, the
`prescriptions` of those visits with their `prescription_items`, every
one of the org's `practitioners` (not windowed: a fresh device prints the
current name, title and syndicate number), the `messages` attempted inside
the window, every one of the org's `message_templates`, and the
`care_plans` of the windowed patients plus every active plan (a plan has no
principled date of its own; an active plan of a stalled patient must reach
a fresh device too), with their `care_plan_items`. It
never touches `sync_ledger`, never computes or returns a `seq`, and
never writes `device.pull_cursor` — `GET /api/sync/pull`'s own SQL,
cursor format, and monotonic-`seq` guarantee are completely untouched by
this endpoint's existence. A device that has already synced before never
calls it at all (see the client-side gate below), so nothing about
*this* endpoint can regress the ordinary "merely behind by a few
minutes" case.

**Completeness comes from a different mechanism than pagination within
this endpoint: redundancy, not exclusivity.** Once a device drains this
endpoint, it still runs `GET /api/sync/pull` from cursor 0 exactly as
before — the *entire* ledger, unchanged, oldest first. That backfill
re-delivers whatever bootstrap already sent (harmless: an entity-table
upsert by id) and eventually reaches everything bootstrap's window
excluded: older visits, invoices, payments, and every table with no
principled date to window by at all. No row this schema tracks is
reachable *only* through bootstrap — `tests/Feature/Rls/SyncBootstrapTest.php`'s
own completeness test proves this directly: a visit outside the window,
pushed through the ordinary path, is absent from bootstrap's output and
present in the very next ordinary pull.

**The client-side gate is `device.pull_cursor === null`**
(`web/src/sync/engine.ts`'s `runPullCycle`) — the exact signal that
already meant "this device has never completed a pull cycle," since that
field starts `null` at registration and becomes a real string (`"0"` or
higher) the moment the ordinary loop persists it even once, including
after a page with zero rows. No new device field was needed to
distinguish "genuinely fresh" from "merely behind."

**Cost, named rather than hidden:**
- One or more extra round trips before a fresh device's very first
  ordinary pull cycle — never for any other device.
- Real, deliberate redundancy: every row bootstrap delivers is
  transferred again by the backfill that always follows it.
- Narrower scope than "everything a clinic might want fast": `invoices`,
  `payments`, and any patient with no visit inside the window are not
  part of this endpoint at all — they still arrive only once the
  ordinary backfill reaches them. Extending coverage to those tables
  would mean more joins and more stages, a larger, separate change from
  this one.
- Same-shape query complexity trade: ten keyset-paginated stages
  (`day_state`, `visits`, `patients`, `prescriptions`,
  `prescription_items`, `practitioners`, `messages`, `message_templates`,
  `care_plans`, `care_plan_items` — the last five each appended so an
  older cursor keeps its meaning)
  stitched by one small opaque
  cursor (`"{stage}:{last id}"`), rather than pull's single `seq`-ordered
  query — more moving parts, in exchange for windowing by each entity's
  own business date instead of an arrival-time proxy that wouldn't
  reliably mean "today's schedule" at all.

## The sync endpoint is accept-or-reject only

**Standing rule**: the sync push endpoint accepts or rejects the op in
front of it. It never modifies a third row — any row other than the one
`entity_id` the op itself names — on its own initiative. If a design
needs to attribute a change to an acting membership and there isn't a
real one, the design is wrong, not the audit trail.

**The one narrow exception, made explicit so the rule isn't read more
loosely later**: the endpoint may write the *calling device's own*
metadata — specifically `device.clock_skew_ms`/`clock_skew_observed_at`
(`SyncOpApplier::checkClientClock`). This is the device recording a fact
about itself as a side effect of the request it is already making, not
the server rewriting another actor's data on its own initiative — the
device's own row is not a third row in the sense this rule forbids. It is
still bound by the rule's spirit: it never writes anything that isn't
either (a) the entity the op names, or (b) the calling device's own
identity row, and it never writes anything attributed to an actor other
than the one the token resolves.

This rule exists because an earlier version of `resolveSlotConflict`
broke it: when a chronologically older `create` lost a race to an
already-accepted newer row, that version *evicted* the occupant —
mutating `visits` (`is_overbooked = true`, `unique_scheduled_at` cleared,
`position` bumped) or deleting `day_state` outright — to let the older op
claim the slot retroactively. Asked to explain that design before pull
was built on top of it, three problems fell out of the same mistake:

- **No real audit actor.** The eviction had no acting membership of its
  own to attribute a change to — it was the *server's* decision, on
  behalf of nobody, about a row a different device owned.
- **No discoverability.** The evicted device had already received
  `accepted` for its own push, truthfully, before the eviction happened
  in a later, unrelated request. Nothing could tell it afterward —
  `GET /api/sync/pull` didn't exist yet at the time, so there was no
  mechanism at all, not even a designed-but-unbuilt one. It exists now
  (see "The sync pull endpoint" below) precisely so a losing device learns
  the truth by asking, instead of the server rewriting anything for it.
- **No respect for a closed day.** `day_state`'s eviction branch deleted
  the existing row unconditionally, including a row with `is_closed =
  true` and a real, computed `avg_consult_minutes` — an operation that
  should never have been able to run against a closed day, because it
  shouldn't have been able to run against *any* row it wasn't given.

All three are branches of the same root cause, not three separate bugs:
once the endpoint stopped being accept-or-reject-only, there was no
principled place to stop.

## Slot conflicts: accept-or-reject, not chronologically-older-wins

`resolveSlotConflict` now does exactly one thing: if a `create`'s natural
key collides with an existing row, `rejected`/`conflict_slot_taken` —
always, regardless of `created_at`. No lookup of the occupant's original
timestamp, no comparison, no second insert. This is the op-in-front-of-it
being rejected, full stop.

**Deliberate departure from the brief's literal text, accepted knowingly
(`docs/sync-plan.md`'s Q4/Q5).** Section 8 says "the chronologically
older wins." As implemented, the slot instead goes to whichever op
*arrives* first — the brief's rule holds only when arrival order and
chronological order happen to agree. The exact scenario this costs:
**two devices book the same slot while both offline; the device with the
chronologically earlier booking reconnects last.** Under the brief's
literal rule it should still win; under this implementation it loses,
because winning would require the server to rewrite the other device's
already-accepted row on its own initiative — precisely what the standing
rule above forbids. The alternative (evicting the current occupant) is
the design just removed, for the three reasons above. Fixing this
properly needs a pull endpoint the losing device can use to notice its
booking failed and rebook — not a server-side rewrite of someone else's
row.

`created_at` validation is unchanged and still worth having even though
nothing compares it for a *winner* anymore: reject a slot op as `failed`
if it's in the future relative to server time (`future_dated_created_at`),
or more than 60 days in the past (`created_at_outside_window`, the
brief's own local-storage window). Every slot op's observed skew (server
time minus claimed `created_at`) is still recorded into
`device.clock_skew_ms` regardless of outcome, so a device's clock
drifting slowly stays visible. `sync_ledger.client_created_at`
(`docs/schema.md`'s "v13 additions") is retained too — every accepted
op's claimed timestamp is still worth recording as ledger history, even
though nothing reads it back for a decision any more.

## Closed days are immutable in the database

The brief is silent on whether a closed day can be reopened or modified
— checked directly (`grep -n -i "clos"` across the whole document; it
only ever mentions "day close" as a screen/feature). This is therefore a
standing decision, not a brief requirement: once `day_state.is_closed` is
`true`, that row can never be modified or deleted, by any role, through
any connection (`2026_09_12_000018_lock_closed_day_state.php`).

**Enforced with a trigger, not an RLS policy — the trigger is the
strictly tighter guarantee.** An RLS policy only ever binds `clintra_app`
(RLS via `ENABLE`) and `clintra_owner` (RLS via `FORCE`); `clintra_fixtures`
and any future `BYPASSRLS` role would pass straight through it — the same
gap `enforce_row_rev()` was built to close for `rev` itself
(`2026_09_12_000012_add_row_versioning.php`). A `BEFORE UPDATE OR DELETE`
trigger fires for every role unconditionally, RLS-bound or not. It checks
only `OLD.is_closed` — the transition that actually closes a day
(`false` -> `true`) is untouched; only a row *already* closed is locked.

The push endpoint catches this specific failure (`SQLSTATE 55000`,
`object_not_in_prerequisite_state` — a real Postgres class, not a custom
one) and maps it to a clean `rejected`/`conflict_day_closed`, the same
"never leak a SQLSTATE" discipline as everything else in
`SyncOpApplier`. Confirmed before this landed, not assumed: no screen in
`web/src/` currently sets `day_state.is_closed` to `true` at all — the
day-close screen (13, "إقفال اليوم") writes a separate `cash_close` row
entirely — so this constraint introduces no product conflict with
anything shipped today.

**Confirmed, not assumed: this endpoint holds no privilege beyond the
ordinary `clintra_app` connection.** It runs no `SECURITY DEFINER`
function, owns no `BYPASSRLS` role, and is subject to every RLS policy
like any other write through this connection — the grants audit that
mattered for `register_device` (a `BYPASSRLS` path) simply doesn't apply
here by construction.

Full test coverage in `tests/Feature/Rls/SyncPushTest.php` and
`tests/Feature/Rls/ClosedDayStateTest.php`.

## Clinical corrections

`visit_form_revisions` (`2026_09_12_000040_create_visit_form_revisions_table.php`,
docs/design-clinical-corrections.md): append-only like `device_audit_log` —
clintra_app holds SELECT and INSERT only, PUBLIC nothing, and there is no
UPDATE or DELETE policy, so either is refused on the grant (`42501`). The
SELECT policy and the INSERT policy's visit test are the visits scope
(`org_id = current_org()` and the visit within `allowed_locations()` and
`allowed_practitioners()`); the INSERT policy also holds `device_id` to the
organization. Migration `2026_09_12_000063` holds `corrected_by` to
`current_membership()` when identity is enforced; until then it accepts the
same-organization actor claim, matching `SyncOpApplier::claimsActorInOrg()`.
Each `IN` sits inside an `AND` with `org_id = current_org()`.

`visit_form_revision_check()` (BEFORE INSERT, as the invoker, so its reads go
through the caller's RLS) refuses, with `55000`, a revision that does not
describe the stored row of a completed visit at its current rev with the next
number (`correction_invalid`), or whose `corrected_by` is not an active owner
or the visit's own practitioner's membership (`correction_not_allowed`). It
runs before the policy's WITH CHECK: a writer who cannot see the form gets
`correction_invalid`.

`visit_form_data_completed_guard()` (`2026_09_12_000041`, a separate deploy)
refuses, with `55000` / `correction_required`, an insert with text on a
completed visit and an update of its data without a matching revision. No
trigger blocks deletes (clintra_fixtures deletes through for cleanup); the
applier refuses them.

`SyncOpApplier`'s correction rule gives the same reasons before writing, sees
the whole group (`SyncPushController` passes it), and maps the triggers'
messages (`stateViolationReason`; `conflict_day_closed` matches only its own
message now). `corrected_by` is an actor column: in an unenforced organization
it is a same-organization claim (`actor_not_in_org`); in an enforced
organization it must name the proven person (`actor_mismatch`), and the insert
policy independently requires `current_membership()` (the design's 6.2).
A revision's `device_id` is the token's.

## clintra_fixtures — test-only, never production

A fourth role exists purely for the RLS test suite (`tests/Feature/Rls`) to
insert fixture data without a membership already in place to grant it RLS
scope — something neither `clintra_app` nor `clintra_owner` can do (both stay
RLS-bound). `clintra_fixtures` is `BYPASSRLS`, which defeats every guarantee
on this page outright for whoever holds it. It must **only ever exist in
local dev and CI databases**, is used exclusively by the test suite's own
`pgsql_fixtures` connection, and must never be created in a production
database or referenced by application code. See `api/README.md` for the
exact setup SQL, and `config/database.php` — its credentials have no default,
so an environment that never sets `DB_FIXTURES_USERNAME`/
`DB_FIXTURES_PASSWORD` never has a working connection for it at all.

## migrate:fresh is idempotent, not just re-runnable

`migrate:fresh` drops every table and replays the full migration history
from scratch — but it never drops standalone functions, only tables. On a
server that has never run the full history before, that's invisible: every
`DROP FUNCTION IF EXISTS` is a no-op the first time, and `CREATE FUNCTION`
always succeeds. On a server that has **already completed the full
history once** — any local dev machine, days into working on this
schema — it broke outright: `2026_09_12_000005_add_mint_activation_code_function.php`
ran `SET ROLE clintra_provision; DROP FUNCTION IF EXISTS mint_activation_code(jsonb)`,
but by the second full replay, that function was already owned by
`clintra_mint` (`2026_09_12_000009_split_provisioning_roles.php` moves it
there, earlier in the *same* completed history) — `clintra_provision`
doesn't own it, so the `DROP` fails with a permission error, not a silent
no-op. `register_device` has the identical problem (`clintra_provision` →
`clintra_register`). Separately, `2026_09_12_000012_add_row_versioning.php`
and `2026_09_12_000018_lock_closed_day_state.php` were simply missing a
`DROP FUNCTION IF EXISTS` in `up()` at all (only `down()` had one), so
their plain `CREATE FUNCTION` failed with "already exists" on a second
replay regardless of ownership.

**Found by hand, not by CI** — CI's own Postgres container starts
genuinely empty every run, so it never has a leftover function from an
earlier complete history to collide with. This bites the first developer
who runs `migrate:fresh` twice on the same machine, which is exactly what
happened while building `clintra:revoke-device`.

**The fix, and why this option over the alternatives weighed:**

- *Rejected: a first migration that clears all custom functions.* Would
  need to know the full function list up front and be kept in sync with
  every later migration that ever adds one — a maintenance burden that
  reintroduces this exact bug class the moment someone adds a function
  and forgets to update it.
- *Rejected: each function-owning migration looks up its function's
  actual current owner and drops as that.* Correct, but needs a
  `DO $$ ... EXECUTE format('SET ROLE %I', (SELECT rolname FROM pg_roles
  JOIN pg_proc ...)) $$` block per function — real complexity for a
  problem with a much simpler answer available.
- **Chosen: every function-creating migration's `DROP FUNCTION IF EXISTS`
  now runs as `clintra_owner`, unconditionally, before any `SET ROLE`.**
  Confirmed empirically (not assumed): `clintra_owner` is a plain member
  of `clintra_rls`/`clintra_provision`/`clintra_mint`/`clintra_register`,
  and Postgres's ownership check for `DROP`/`ALTER` (`has_privs_of_role`)
  passes for a role that is merely a *member* of the object's owner,
  with no `SET ROLE` required at all — tested directly: `clintra_owner`
  dropped a function actually owned by `clintra_mint` with a bare `DROP
  FUNCTION`, no role switch. This makes the drop step correct regardless
  of which of `clintra_owner`'s member roles currently owns the function,
  permanently — not just for the two functions broken today, but for any
  future one, as long as a new owning role is (as every one so far has
  been) granted to `clintra_owner` when it's created. `SET ROLE` is still
  used, unchanged, for the `CREATE FUNCTION` step itself — that's what
  controls who owns the function afterward, and always did.
- `2026_09_12_000005`/`2026_09_12_000006` moved their existing `DROP`
  ahead of their `SET ROLE`; `2026_09_12_000012`/`2026_09_12_000018`
  gained the `DROP` they were missing. Nothing about the resulting
  schema changed — same functions, same final owners, same grants —
  only the drop mechanism did. Environments that already ran these
  migrations are unaffected (Laravel never re-runs a recorded migration);
  this only changes what executes on a fresh or `--fresh` replay.

**Proof, not just a fix:** `migrate:fresh --database=pgsql_owner` run
twice in a row against `clintra_test`, back to back — both runs completed
every migration with no failures. Once wasn't proof; twice is what
actually reproduces "a server that already has these functions."

**Caught going forward by CI, not just this write-up:** the `api` job now
runs `migrate:fresh` twice in a row against the already-migrated dev
database *after* the ordinary `migrate` step, specifically because CI's
own fresh-container start would otherwise never exercise this path —
every previous CI run only ever migrated an empty database once. See
`.github/workflows/ci.yml`'s "Verify migrate:fresh is idempotent against
an already-migrated server" step.

## How to add a new table

1. Migration creates the table (uuid primary key, client-generated —
   never server-generated).
2. `ALTER TABLE ... ENABLE ROW LEVEL SECURITY` and
   `ALTER TABLE ... FORCE ROW LEVEL SECURITY` (the
   `App\Support\Migrations\EnablesRowLevelSecurity` trait does both, plus
   the grant below, in one call).
3. `GRANT SELECT, INSERT, UPDATE, DELETE ON <table> TO clintra_app`, then
   revoke every command the API never runs on it (see "Tenant scope" below:
   `clintra_app` holds only the writes it makes).
4. Every foreign key to a table that also carries `org_id` is composite:
   `FOREIGN KEY (parent_id, org_id) REFERENCES parent (id, org_id)`, with a
   `UNIQUE (id, org_id)` on the parent. A table without `org_id` of its own
   checks each reference in its policy instead ("Tenant scope" below).
5. Add a policy referencing the appropriate helper(s) — `current_org()` if
   the table carries `org_id`, `allowed_locations()`/
   `allowed_practitioners()` if it carries `location_id`/`practitioner_id`,
   or a join through the table's actual parent if it carries neither (see
   `membership_locations`' policy for the join-table pattern). Give it both
   `USING` and `WITH CHECK` — omitting `WITH CHECK` lets an `INSERT`/`UPDATE`
   silently create a row the same policy would then hide from every future
   `SELECT`.
6. Update `docs/schema.md` with the new field list.
## B7 platform doctors and membership links

`platform.admin_add_practitioner` is owned by `clintra_admin_provision` and
calls `add_practitioner` as `clintra_provision`. It reads the session's IP and
user agent through `SELECT (id, ip, user_agent)` on `platform.admin_sessions`.
The helper reads only the clinic, branch, doctor ID and active owner columns
needed for target and duplicate checks. Its existing provisioning INSERT
grants cover the doctor, branch links and audit row; B7 adds a column-exact
`sync_ledger` INSERT for one receipt per new row. The stats role gains only
the doctor profile and branch-link SELECT columns needed for
`admin_org_detail`. It has no SELECT on `audit_log`.
The helper resolves the system-wide `general` specialty template by key at
write time and returns a logged `template_missing` refusal if it is absent.

`set_member_practitioner` is owned by `clintra_staff`, callable through the
authenticated online staff route. The actor must be an active owner in the
current clinic; the membership and doctor must belong to that clinic. The
function changes only `memberships.practitioner_id`, and an active doctor
already attached to a different active member is refused as `doctor_taken`.
`memberships_one_active_doctor` enforces that rule for every writer.
`add_staff_member` checks the same active link before inserting, using the
same per-doctor advisory lock and a `doctor_taken` clinic refusal. Sync create
and reactivation check it under that lock and reject with `doctor_taken`.
One audit and one null-device ledger row follow a changed link. Sync push
rejects queued membership edits to that field, including whole-row payloads
with a different value, so the owner check stays on the server path.

## Initial owner PIN and platform doctor grants

Migration 000066 permits a null PIN pair only for an owner. It grants
`clintra_auth` UPDATE of `memberships(pin_hash,pin_salt)` for the one-time
`set_initial_owner_pin` function, and exact membership SELECT and sync-ledger
INSERT columns for its locked read and pull event. The function verifies an
active owner in `current_org()`, refuses a second setting, accepts only the
live clinic device that used the clinic's earliest used device code (the
server passes the token's device id; migration 000076), validates the
Argon2id hash and salt shape, and records an audit marker without either
secret. `clintra_app` alone may execute it. Registration and pull represent
both null fields without error; support filtering excludes both columns.
Membership sync updates may replace a complete non-null PIN pair, but refuse
nulling it, setting the first pair, or changing one column alone.

Migration 000068 grants `clintra_provision` practitioner SELECT
`(is_active,rev)` and UPDATE `(is_active)` for the doctor-state helper, and
visits SELECT `(practitioner_id,visit_date,status)` solely to count upcoming
visits. It grants `clintra_admin_provision` EXECUTE on the existing
`provision_organization` and new `set_practitioner_active` functions for the
two panel actions. `clintra_admin_stats` receives organizations SELECT
`(specialty)` for the clinic list and detail. The provisioning helper resolves
the global general template under its existing clinical role; the panel role
does not read templates or PIN columns.

## Tenant scope: references, grants and users

Migrations `2026_09_12_000071` to `000073` make every reference stay inside
one organization, whoever writes it, and narrow `clintra_app` to the writes
the API makes. Each refuses to run, changing nothing, while rows that break
its rule already exist; it counts them as `clintra_rls` (`BYPASSRLS`), with
the column grants it needs for that step only, and names the counts in the
error.

**Scope functions (000071).** `allowed_locations()` and
`allowed_practitioners()` resolve every branch (`all`, `listed`, `self`)
from the caller's own membership with `m.org_id = current_org()` — so only
an active membership in a live organization yields anything — and join each
branch or doctor with `org_id = m.org_id`. The membership is resolved once
per call (a materialized `me`) and shared by every branch. A link row naming another
organization's branch or doctor never contributes.

**Link tables (000071).** `membership_locations`,
`membership_practitioners` and `practitioner_locations` require both sides
in `current_org()`, for `USING` and `WITH CHECK`. `payments`, `cash_close`
and `day_state` carry no `org_id`: their policies require the branch (and,
for `day_state`, the doctor) in `current_org()` as well as in scope.

**Foreign keys bound to the organization (000072).** Where a row and the
row it names both carry `org_id`, the key itself carries it:
`FOREIGN KEY (parent_id, org_id) REFERENCES parent (id, org_id)` against a
`UNIQUE (id, org_id)` on `memberships`, `locations`, `practitioners`,
`patients`, `services`, `visits`, `device`, `activation_codes` and
`member_credentials` (`users` in 000073). Constraint names and
`ON DELETE RESTRICT` are unchanged; the existing single-column indexes
serve the checks. A key holds for every role, definer functions included,
and a mismatched write fails with `23503`. No policy term is needed for
these columns.

Policy terms remain only where a key cannot carry `org_id`:

| Column | Why not a key | Term |
|---|---|---|
| `payments.invoice_id`, `.created_by` | `payments` has no `org_id` | invoice in `current_org()` through the invoices policy (a payment's branch is its invoice's: the device copies it); creator in `current_org()` |
| `cash_close.closed_by` | no `org_id` | closer in `current_org()` |
| `care_plan_items.service_id`, `.visit_id`, `.depends_on_item_id` | no `org_id` | service in `current_org()`; `visit_in_current_org()`; `care_plan_item_in_current_org()` |
| `invoice_items.service_id` | no `org_id` | service in `current_org()` |
| `schedules.location_id` | no `org_id` | branch in `current_org()` |
| `service_price_overrides.practitioner_id`, `.location_id` | no `org_id` | doctor / branch in `current_org()` (when set) |
| `visit_form_data.form_definition_id` | no `org_id`; definitions belong to templates | definition visible through its own policy |
| `care_plans.template_id`, `practitioners.specialty_id` | system templates have a null `org_id` | template of `current_org()` or system-wide |
| `visits.care_plan_item_id` | `care_plan_items` has no `org_id` (the key itself, with a partial index on non-null values, is new in 000072) | `care_plan_item_in_current_org()` |

`visit_form_revisions.visit_form_data_id` needs neither: its insert
trigger (`visit_form_revision_check()`) already requires the form's visit to
be the row's visit, in the row's organization, and `visit_id` is bound by
key. The two helpers are `STABLE SECURITY DEFINER`, owned by
`clintra_rls` with a pinned `search_path`, `EXECUTE` for `clintra_app` and
`clintra_owner` only; they exist because the parent's own policy is
narrower than the organization (branch and doctor scope), so a plain
subquery would hide a child from a member scoped to other branches. A
helper runs once per row it checks (about 0.2 ms each), so it is kept to
columns that are null on most rows or belong to small tables; payments go
through a subquery the planner can hash for a scan or probe by key for one
row.

**Grants (000071).** `clintra_app` keeps `SELECT` everywhere and only the
writes the API makes: no writes on `organizations`, `users`,
`activation_codes`, `locations`, `specialty_templates`, `form_definitions`,
`practitioner_locations`, `sync_ops`, `sync_review`; on `device` only
`UPDATE (clock_skew_ms, clock_skew_observed_at)`; on `memberships` only
`UPDATE` of the columns sync and the permissions route write (never `id`,
`rev`, `username`; no `INSERT` or `DELETE` — memberships are created by
the definer functions); `practitioners` `SELECT, UPDATE`; no `DELETE` on
`care_plans`, `care_plan_items`, `messages`; `personal_access_tokens`
column-exact `INSERT` and `UPDATE (last_used_at, updated_at)`. A refused
statement fails with `42501` on the grant.

**Schema `public` (000071).** No function role keeps `CREATE` on schema
`public` once every function exists. A later migration that creates a
function as one of these roles grants `CREATE` for that step and revokes it
again (000062 for `clintra_support`, 000072 for its helpers);
`CREATE OR REPLACE` as `clintra_owner` needs nothing. `migrate:fresh` keeps
the schema and its grants, so `2026_09_11_170029` hands `CREATE` back to the
six roles first, as role setup does, and 000071 takes it away again.

**Users belong to one organization (000073).** `users.org_id` (NOT NULL,
references `organizations`), `UNIQUE (org_id, phone)`, and
`memberships (user_id, org_id)` / `practitioners (user_id, org_id)`
reference `users (id, org_id)`; `users_scope` is `org_id = current_org()`.
`add_staff_member` finds the phone only among the caller's organization's
users and otherwise creates a user with the caller's `user_id`, so a phone
another organization knows is handled exactly like a new one.
`provision_organization` always creates the new organization's owner
(`owner_existing_confirmed` is still accepted and has no effect).
Registration, owner recovery and the support exchange read the user of a
membership of their own organization, as before. Existing rows: a user
shared by several organizations is split into one row per organization
(the organization whose audit log created it keeps the id); down() merges
the rows of one phone back.


## Phase 2 and 4 roles

`api/scripts/provision-feature-roles.sql` adds four roles
(`docs/design-phase-2-4.md`, "Database roles"):

| Role | Attributes | Purpose |
|---|---|---|
| `clintra_jobs` | `NOLOGIN BYPASSRLS`, member of `clintra_owner` | owns the job functions (claiming and finishing review and message jobs) |
| `clintra_links` | `NOLOGIN BYPASSRLS`, member of `clintra_owner` | owns the patient link page's functions (`link_page`, `link_respond`), the only ones reachable from the internet without a token of the clinic |
| `clintra_forms` | `NOLOGIN BYPASSRLS`, member of `clintra_owner` | owns the form publishing function |
| `clintra_admin_features` | `NOLOGIN BYPASSRLS`, member of `clintra_owner` | owns the panel functions that set a clinic's assistant and automatic-message switches |
| `clintra_worker` | `LOGIN NOBYPASSRLS NOINHERIT`, member of nothing, parameter logging off | the background worker's login; holds `EXECUTE` on the job functions and nothing else |

The function roles follow every earlier function role: a migration creates
a function as its owner (`DROP FUNCTION IF EXISTS` as `clintra_owner` first,
for `migrate:fresh`), grants the role `CREATE` on the schema for that step
only and revokes it after, and grants the role exactly the columns its
bodies read and write. `tests/Feature/Rls/FeatureRolesTest.php` pins each
role's attributes, the functions it owns, every table and column privilege
it holds, and every function the worker can execute; a migration that
changes any of them changes that test with it. `clintra:preflight` checks
the four roles' attributes, the owner's three memberships, and that the
worker belongs to nothing and inherits nothing.

## Follow-ups

`follow_ups` (`2026_09_12_000091_create_follow_ups_table.php`,
`docs/schema.md`'s v32 additions) is built as every synced table now is: a
client-made uuid; every reference bound to the row's organization by a
composite key (`location_id`, `patient_id`, `practitioner_id`, `visit_id`,
`closed_by`, `created_by`); `rev` with `enforce_row_rev()`; ENABLE and FORCE
RLS with one policy, the visits scope (`org_id = current_org()`, the branch in
`allowed_locations()`, the practitioner in `allowed_practitioners()`), for
USING and WITH CHECK. `clintra_app` holds `SELECT`, `INSERT` and `UPDATE` of
`due_date`, `status`, `closed_reason`, `closed_by` and `closed_at` only; no
`DELETE`.

`SyncOpApplier`'s follow-up rule reads the visit through visits' own policy
and refuses, before any write: a delete (`follow_up_immutable`); a row that is
not well formed, names another patient, practitioner or branch than its
visit's, or is set (created, moved, reopened) while the visit is not in the
room or completed (`follow_up_invalid`). `created_by` on a create and
`closed_by` on a close are actor claims held like `ACTOR_COLUMNS`: a
membership of the organization when unenforced (`actor_not_in_org`), the
proven person when enforced (`actor_mismatch`). In an enforced organization
setting it needs the visit's own practitioner (`permission_denied`, the same
visit test as a visit form's); closing it does not. A second row for one
visit is `conflict_visit_has_follow_up` (`PARENT_UNIQUE_CONSTRAINTS`).
`tests/Feature/Rls/FollowUpsTest.php` covers each rule, another clinic,
another branch, an enforced front desk and an unenforced clinic.

## Saved prescription lists

`prescription_templates` (`2026_09_12_000092_add_prescription_durations_and_templates.php`,
`docs/schema.md`'s v33 additions) is built as every synced table now is: a
client-made uuid; `practitioner_id` and `created_by` bound to the row's
organization by composite keys; `rev` with `enforce_row_rev()`; ENABLE and
FORCE RLS with one policy, `org_id = current_org()` and the practitioner in
`allowed_practitioners()` (a list has no branch), for USING and WITH CHECK.
`clintra_app` holds `SELECT`, `INSERT` and `UPDATE` of `name`, `items` and
`archived_at` only; no `DELETE`. A partial unique index keeps one active name
per practitioner (`lower(btrim(name))`).

`SyncOpApplier`'s saved-list rule refuses, before any write: a delete
(`prescription_template_immutable`); a row whose name, items or archive time
is not well formed (`prescription_template_invalid`); a second active name
(`conflict_template_name_taken`, also mapped from the index through
`PARENT_UNIQUE_CONSTRAINTS` when two pushes race). In an enforced
organization only the practitioner the list belongs to writes it
(`permission_denied`); unenforced, that is the web writer's rule, as for
prescriptions. `created_by` is an `ACTOR_COLUMNS` claim. The table is in
`SupportAccess::CLINICAL_ENTITIES`: a support session without clinical
access never receives it (the web's `CLINICAL_ENTITIES` mirrors the list,
and shows the front desk none of its content). `prescription_items` gains
`duration_days` and `is_ongoing`, added to its column UPDATE grant, with
their bounds checked by the applier (`prescription_item_invalid`) and the
database. `tests/Feature/Rls/PrescriptionTemplatesTest.php` covers each rule,
another clinic, a member scoped to other doctors, the enforced and
unenforced cases, and the bootstrap stage.

## Clinical profiles

`patient_clinical_profiles` (`2026_09_12_000093_add_clinical_profiles_and_visit_fields.php`, `docs/schema.md`'s v34
additions): a client-made uuid; `patient_id` and `updated_by` bound to the organization by composite keys; `rev` with
`enforce_row_rev()`; ENABLE and FORCE RLS with `org_id = current_org()` for USING and WITH CHECK (a patient has no
branch, as `patients` itself). `clintra_app` holds `SELECT`, `INSERT` and `UPDATE` of the lists, `no_known_allergies`,
`updated_by` and `updated_at`; no `DELETE`. One per patient (`conflict_patient_has_profile`). `SyncOpApplier`'s
clinical profile rule refuses a delete (`clinical_profile_immutable`), lists out of shape or bounds or "no known
allergies" with one listed (`clinical_profile_invalid`), and in an enforced organization a member with no practitioner
(`permission_denied`). `updated_by` is an `ACTOR_COLUMNS` claim. The table is in `SupportAccess::CLINICAL_ENTITIES`.
The general form's vitals-only rule for the front desk now lists `exam`, `investigations` and `pregnancy` among the
text keys it may only carry empty. `tests/Feature/Rls/ClinicalProfilesTest.php`.
## Publishing a form

A clinic's own specialty form (`docs/design-phase-2-4.md`, P6) is written
only by two SECURITY DEFINER functions owned by `clintra_forms`
(`2026_09_12_000095_add_form_publishing.php`), behind `POST /api/forms` and
`POST /api/forms/{template}/archive` (`FormsController`, online only, like
adding staff). `clintra_forms` is BYPASSRLS, so each function filters on
`current_org()` itself and starts by checking `current_membership()` is an
active owner of it (`not_owner`, answered as 404 by the endpoint).

- `publish_form(jsonb)` takes `template_id`, `definition_id`, `name` and
  `schema`. An existing template must be the clinic's own and not archived
  (another clinic's or a system one is `not_found`); a new one is inserted
  with `org_id = current_org()`. It flips the old current version off,
  inserts the new one as current, writes an audit row (template, version and
  name, never a form's answers) and one null-device `sync_ledger` row per
  row written, so every device pulls them. The endpoint checks the
  definition first (`FormSchema::definitionProblem`, no tooth chart) and
  that a key keeps its type across versions.
- `archive_form(jsonb)` sets `archived_at`, refused while a practitioner of
  the clinic still has the form (`in_use`).

`clintra_app` keeps `SELECT` only on both tables (000071), so a pushed write
stays refused. `clintra_forms` holds exactly what the functions need:
column `SELECT` on `memberships` and `practitioners`, `SELECT`/`INSERT` and
the `name`/`archived_at` and `is_current` UPDATEs on the two tables, and the
audit and ledger column INSERTs; it is granted CREATE on the schema for the
migration's own step only. `practitioners.specialty_id` is a pushed profile
column, owner only in an enforced clinic, and must name a template the
clinic can see that is not archived (`practitioner_profile_invalid`).

A visit's specialty row is held to its definition by `SyncOpApplier`
(`invalid_form_value`), and a new one must be the visit's practitioner's
form and its only row of that template (`form_not_for_visit`); the clinical
writer, completed-visit and correction rules are the general row's.
`tests/Feature/Rls/FormPublishingTest.php` and
`tests/Feature/Rls/SpecialtyFormDataTest.php` cover them.

## Attachments

`attachments` (`2026_09_12_000096_create_attachments_tables.php`) is a synced
table built as every one now is: a client-made uuid, composite keys to the
row's organization (branch, patient, visit, creator, remover), `rev`, ENABLE
and FORCE RLS with one organization-wide policy for USING and WITH CHECK.
`clintra_app` holds `SELECT`, `INSERT` and the `UPDATE` of `title`, `kind`,
`taken_on`, `removed_at` and `removed_by`; no `DELETE`.
`SyncOpApplier`'s attachment rule refuses a delete
(`attachment_immutable`), a row that is not well formed or a removal undone
(`attachment_invalid`), a visit of another patient (`attachment_invalid`),
a creator or remover not of the clinic or not the proven person, and in an
enforced clinic a change by anyone but the uploader or an owner
(`permission_denied`). `title` is a clinical column for a support session
(`SupportAccess::CLINICAL_COLUMNS`).

`attachment_files` holds the bytes, FORCE RLS on `org_id = current_org()`;
`clintra_app` may `INSERT` and `UPDATE (thumb)` only. The endpoints run on
the request's RLS-bound connection: a row of another clinic is invisible
(404). An upload needs the acting member to be the row's creator; the file
must match the row's size and sha256 and its type read from its first
bytes; a second upload of the same bytes is accepted, different bytes are
`attachment_exists`; a clinic over its quota (`attachments.quota_bytes`,
`ATTACHMENTS_QUOTA_BYTES`, 2 GB by default, counted from the recorded sizes
of stored files under an advisory lock per clinic) is `quota_exceeded`. A
download needs clinical reading (owner, practitioner, a member linked to a
practitioner, or `clinical.view`) or being the uploader, and is sent with
`nosniff`, `private, no-store` and `Content-Disposition: attachment`; a
support session is refused (403). `tests/Feature/Rls/AttachmentsTest.php`
covers each rule.

The panel reads a clinic's usage through
`platform.admin_org_attachment_usage` (`2026_09_12_000097`), owned by
`clintra_admin_stats`, which holds `SELECT` of `attachments (id, org_id,
size_bytes)` and `attachment_files (attachment_id, org_id)` only — never a
byte of a file.

## Visit reviews

`2026_09_12_000098_add_visit_reviews.php` adds the visit review (AI.md). All
three tables are FORCE RLS on `org_id = current_org()` and none is synced:

- `clinic_review_settings` (one row per clinic; none reads as off): clintra_app
  may only SELECT it. It is written by
  `platform.admin_set_review_settings`, owned by clintra_admin_features, after
  the panel's step-up; turning a clinic on needs the confirmation flag, and
  every call writes `org.review_settings` to the admin log with the mode and
  cap only.
- `visit_reviews`: clintra_app INSERTs a request (ReviewController builds the
  scrubbed input from the server's own rows) and may UPDATE only `status`,
  `input` and `finished_at` — a cancel, or expiring a review older than two
  minutes. The worker logs in as clintra_worker and can do nothing but
  EXECUTE `review_claim()` and `review_finish(uuid, jsonb)`, owned by
  clintra_jobs (BYPASSRLS, so they claim across clinics), which hold the
  columns those bodies use and SELECT on `patients(id, full_name, phone)` for
  the answer's scrubber check. `review_claim()` expires stale rows and takes
  the oldest queued one `FOR UPDATE SKIP LOCKED`; `review_finish()` writes
  only a row still `running`, so a cancelled or expired review is never
  written over. A CHECK holds that an ended review keeps no input; its hash
  stays.
- `visit_review_marks`: append-only (INSERT and SELECT for clintra_app).

The patient's consent is three columns of `patient_clinical_profiles`
(`review_consent`, `review_consent_by`, `review_consent_at`), granted to
clintra_app with that row's other writable columns and held by the applier
(set together; the claimant is the acting member). The panel's usage figures
come from `platform.admin_org_review_usage`, owned by clintra_admin_stats,
which reads counts and tokens, never content.
`tests/Feature/Reviews/VisitReviewsTest.php` and
`tests/Feature/Rls/FeatureRolesTest.php` cover each rule.

## Confirmation links and automatic messages

`visit_links`, `visit_responses`, `clinic_message_settings` and `auto_messages` are FORCE RLS on
`org_id = current_org()` (2026_09_12_000099, 000100). clintra_app inserts links and never changes one; it only reads
answers, settings and automatic messages. The public link page runs as clintra_app with no clinic: it reaches a link
only through `link_page()` / `link_respond()`, owned by clintra_links (2026_09_12_000102), and the webhook only through
`messages_webhook()`, owned by clintra_jobs; both roles are BYPASSRLS and hold exactly the columns their bodies use
(FeatureRolesTest). The internet-facing page shares no owner with the worker's claim functions. The worker, as
clintra_worker, can only execute `messages_enqueue()`, `messages_claim()` and `messages_finish()`. Every server write
of a pulled row has a null-device ledger row. The panel's switch is `platform.admin_set_message_settings`
(clintra_admin_features, step-up, admin log `org.message_settings`); its figures `platform.admin_org_message_usage`
(clintra_admin_stats). `tests/Feature/Links` and `tests/Feature/Messages` cover each rule.

## The live turn

`turn_settings` (synced) and `device_syncs` (server only) are FORCE RLS on `org_id = current_org()`
(2026_09_12_000103). clintra_app inserts and updates a branch's turn settings (`enabled`, `near_at`, `updated_by`,
`updated_at` only) and never deletes one; the applier's turn settings rule lets only an active owner of the clinic set
them, in every clinic. The pull writes `device_syncs` for the token's device (insert, or `synced_at` at most once a
minute) and never for a support session. `link_page()` (clintra_links) reads, for the visit's own doctor, branch and
day only: the visits' status, position and times, the day's delay, the weekday's start and that day's exception, the
doctor's completed consultations there over 30 days, the branch's turn settings and its devices' last sync — no id,
name, service or note leaves the function. `tests/Feature/Links/LiveTurnPageTest.php` covers each rule.
