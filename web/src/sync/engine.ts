import type { Table } from "dexie";
import { id } from "../domain/id";
import type { ClintraDatabase } from "../db/database";
import { getDeviceId } from "../db/deviceRegistration";
import { MUTATION_EVENT_NAME } from "../db/mutate";
import { AuditAction, type SyncOp } from "../db/types";
import { rebaseUnsent } from "./baseRevChain";
import { prepareIdentityOps } from "./sealer";
import { pushOpsBody } from "./httpTransport";
import { applyPulledRow, familyTables, foldChildOpsOfRejectedCreate } from "./pullCollisions";
import { backOffGroup, GROUP_REJECTED_REASON, recordRefusedGroup } from "./syncGroups";
import { CorrectionReason, settleRefusedLateEdit } from "./correctionReview";
import { pruneRemoteAuditRows, runAuditPull, runAuditPush, type AuditSyncOutcome } from "./auditSync";
import { hasAuditEndpoints, SyncAuthError, SyncSignInRequiredError, type PulledChange, type PullSinceResult, type PushOpResult, type SyncTransport } from "./transport";
import { SyncOrganizationSuspendedError } from "./transport";
import { isOrganizationSuspended, setOrganizationSuspended } from "./organizationSuspension";
import { setCodeNotices } from "./codeNotices";
import { setSupportSessions } from "./supportSessions";
import { isSupportMode } from "../auth/supportMode";

const DEFAULT_INTERVAL_MS = 10_000;
export const MAX_PUSH_OPS = 200;
export const MAX_PUSH_BYTES = 2 * 1024 * 1024;

/** Take whole groups, including members interleaved with other ops. One oversized group or op travels alone. */
function firstPushBatch(ops: readonly SyncOp[]): SyncOp[] {
  const batch: SyncOp[] = [];
  const includedGroups = new Set<string>();
  const encoder = new TextEncoder();
  const emptyBytes = encoder.encode(pushOpsBody([])).byteLength;
  let bytes = emptyBytes;
  for (const op of ops) {
    const groupId = op.group_id;
    if (groupId !== undefined && includedGroups.has(groupId)) continue;
    const run = groupId === undefined ? [op] : ops.filter((candidate) => candidate.group_id === groupId);
    const nextBytes = bytes + encoder.encode(pushOpsBody(run)).byteLength - emptyBytes + (batch.length ? 1 : 0);
    if (batch.length && (batch.length + run.length > MAX_PUSH_OPS || nextBytes > MAX_PUSH_BYTES)) break;
    batch.push(...run);
    if (groupId !== undefined) includedGroups.add(groupId);
    bytes = nextBytes;
  }
  return batch;
}

/**
 * Resolves a sync_ops/pulled-change "entity" string to its Dexie table by
 * asking the database itself, the same reasoning as
 * fakeTransport.ts's own tableForEntity: the single source of truth for
 * what a name maps to is the schema declared in database.ts, not a second
 * hand-maintained list here.
 */
function resolveTable(db: ClintraDatabase, entity: string): Table<unknown, string> {
  try {
    return db.table(entity) as Table<unknown, string>;
  } catch {
    throw new Error(`sync_engine_unknown_entity:${entity}`);
  }
}

/**
 * Dispatched on `window` when a transport call fails with a 401 — the one
 * transport failure this app must never let sit as an invisible
 * `console.error` (docs/sync-plan.md's Q10; see SyncAuthError's own doc
 * comment). No listener exists yet (SyncStatusChip's fourth state is a
 * separate, later step), but the event fires regardless so that step has
 * something to attach to rather than needing engine.ts changed again.
 */
export const SYNC_AUTH_ERROR_EVENT_NAME = "clintra:sync-auth-error";

/**
 * A refused credential asks for a re-activation; a device that only lacks
 * its first password sign-in since enforcement records the enforcement
 * instead, and the lock screen says what to do (auth/EnforcementNotice.tsx).
 */
async function handleAuthError(db: ClintraDatabase, error: SyncAuthError): Promise<void> {
  if (!(error instanceof SyncSignInRequiredError)) {
    notifySyncAuthError();
    return;
  }
  const deviceId = getDeviceId();
  if ((await db.device.get(deviceId))?.identity_enforced_at !== error.enforcedAt) {
    await db.device.update(deviceId, { identity_enforced_at: error.enforcedAt });
  }
}

function notifySyncAuthError(): void {
  if (typeof window !== "undefined") {
    window.dispatchEvent(new Event(SYNC_AUTH_ERROR_EVENT_NAME));
  }
}

/**
 * How many consecutive transport-level failures (a thrown error from
 * `pushOps`/`pullSince` itself — the network is down, or the server isn't
 * responding at all, as opposed to an ordinary per-op `rejected`/`failed`
 * result) before `SyncStatusChip` distinguishes "server not responding"
 * from a plain "شغّال محلي" (docs/sync-plan.md's Q10). Three is enough to
 * absorb one transient blip (a single dropped request) without flapping
 * the indicator, and few enough that a real outage surfaces within about
 * 30 seconds of normal cycle activity — not derived from the brief, which
 * only constrains the UI treatment ("a small indicator only"), not the
 * threshold.
 */
const TRANSPORT_FAILURE_THRESHOLD = 3;

let consecutiveTransportFailures = 0;

/** Dispatched whenever the transport-health counter crosses the threshold in either direction — SyncStatusChip's fourth state listens for this. */
export const SYNC_TRANSPORT_STATUS_EVENT_NAME = "clintra:sync-transport-status";

function notifyTransportStatusChanged(): void {
  if (typeof window !== "undefined") {
    window.dispatchEvent(new Event(SYNC_TRANSPORT_STATUS_EVENT_NAME));
  }
}

/** True once the transport has failed outright (not a per-op rejection) enough consecutive times in a row to call it "not responding" rather than a blip. */
export function isServerUnreachable(): boolean {
  return consecutiveTransportFailures >= TRANSPORT_FAILURE_THRESHOLD;
}

/** Test-only: reset between tests so one test's failures never leak into the next. */
export function resetTransportHealthForTests(): void {
  consecutiveTransportFailures = 0;
}

function recordTransportFailure(): void {
  const wasUnreachable = isServerUnreachable();
  consecutiveTransportFailures += 1;
  if (!wasUnreachable && isServerUnreachable()) {
    notifyTransportStatusChanged();
  }
}

function recordTransportSuccess(): void {
  const wasUnreachable = isServerUnreachable();
  consecutiveTransportFailures = 0;
  if (wasUnreachable) {
    notifyTransportStatusChanged();
  }
}

/**
 * How many consecutive `failed` results (never `rejected` — see
 * PushOpResult's own doc comment) an op can accumulate before it's treated
 * as needing support rather than quietly retried forever. Chosen as "more
 * than enough attempts for a transient blip to clear on its own, few enough
 * that a genuine server bug surfaces within a few minutes of normal sync
 * activity," not derived from any brief or server constraint.
 */
const FAILURE_ESCALATION_CAP = 5;

/** Exponential backoff between retries of a `failed` op, capped so a long-broken op still retries occasionally rather than never again. */
const MAX_BACKOFF_MS = 5 * 60_000;

function backoffMsFor(failureCount: number): number {
  return Math.min(1000 * 2 ** failureCount, MAX_BACKOFF_MS);
}

/**
 * A stable, quotable reference for an op that has failed enough times to
 * need support — derived from op_id rather than stored separately, so
 * there is nothing extra to persist or keep in sync. Returns null below the
 * cap: per docs/sync-plan.md's Q11, the assistant is never shown anything
 * about a `failed` op — no raw reason, no code — until it actually is one.
 */
export function describeFailedOpEscalation(op: SyncOp): { referenceCode: string } | null {
  if (op.failure_count < FAILURE_ESCALATION_CAP) {
    return null;
  }
  return { referenceCode: op.op_id.slice(0, 8).toUpperCase() };
}

/**
 * One push cycle: reads every unsent sync_ops row (synced_at is null) that
 * is not currently backed off (next_retry_at is null or already past),
 * excludes any that already have an open (undismissed) sync_review row so a
 * standing conflict is not re-pushed and re-reviewed on every single tick,
 * pushes the rest in chronological order, and applies the result per op:
 *
 * - accepted/duplicate mark synced_at and clear any backoff state; accepted
 *   additionally writes the server's returned rev back to the local row
 *   (skipped for a delete — there is no local row left to write it to).
 * - rejected (a genuine business conflict) writes a sync_review row and
 *   leaves the sync_op exactly as it was. A rejected create also takes its
 *   children's queued ops out of the queue and into that review row's
 *   payload (sync/pullCollisions.ts's foldChildOpsOfRejectedCreate): on the
 *   server each would only fail on its foreign key, and a failed op is
 *   retried indefinitely. A late autosave of a form whose visit was
 *   completed meanwhile (`correction_required`) puts the row back as the
 *   server holds it and keeps the latest local text in the review
 *   (sync/correctionReview.ts's settleRefusedLateEdit).
 * - failed (a server bug, never a business conflict — docs/sync-plan.md's
 *   Q11) never enters sync_review; it increments the op's own failure
 *   counter and sets next_retry_at per backoffMsFor, so it is retried
 *   automatically rather than resent on every tick regardless of outcome.
 * - blocked (an earlier op in the same batch, same entity_id, already
 *   failed or was rejected — Q2) is left exactly as it was, to be resent
 *   next cycle once whatever blocked it has resolved.
 *
 * An op of a group (SyncOp.group_id, sync/syncGroups.ts) is settled with
 * its group: a refused group leaves one review for the whole change and
 * puts its rows back (recordRefusedGroup) — its `group_rejected` ops add
 * nothing of their own — and a failed one backs the whole group off, so a
 * group is never resent in part.
 */
export async function runSyncCycle(db: ClintraDatabase, transport: SyncTransport): Promise<void> {
  if (isSupportMode()) return;
  const allOps = await db.sync_ops.toArray();
  const nowIso = new Date().toISOString();
  const unsent = allOps.filter(
    (op) => op.synced_at === null && (op.next_retry_at === null || op.next_retry_at <= nowIso),
  );
  if (unsent.length === 0) {
    return;
  }

  const reviews = await db.sync_review.toArray();
  const openReviewOpIds = new Set(reviews.filter((review) => review.needs_review).map((review) => review.op_id));

  const toSend = unsent
    .filter((op) => !openReviewOpIds.has(op.op_id))
    .sort((a, b) => a.created_at.localeCompare(b.created_at));
  if (toSend.length === 0) {
    return;
  }

  let remaining = toSend;
  const blockedEntities = new Set<string>();
  const blockedGroups = new Set<string>();
  while (remaining.length > 0) {
    let batch: SyncOp[];
    let results: PushOpResult[];
    let storedBatch: SyncOp[];
    try {
      // The sealer needs every unsent op, including ones held by backoff or review.
      // Read again after each result so the next batch sees rebased revisions.
      const currentOps = await db.sync_ops.toArray();
      const currentById = new Map(currentOps.map((op) => [op.op_id, op]));
      const sendable = remaining.map((op) => currentById.get(op.op_id)).filter((op): op is SyncOp => op !== undefined);
      const sealed = await prepareIdentityOps(db, getDeviceId(), currentOps.filter((op) => op.synced_at === null), sendable);
      if (sealed.length === 0) return;
      batch = firstPushBatch(sealed);
      storedBatch = batch.map((op) => currentById.get(op.op_id) ?? op);
      results = await transport.pushOps(batch);
      recordTransportSuccess();
    } catch (error) {
      if (error instanceof SyncOrganizationSuspendedError) {
        setOrganizationSuspended(true);
        return;
      }
      if (error instanceof SyncAuthError) {
        await handleAuthError(db, error);
        return;
      }
      recordTransportFailure();
      return;
    }

    await applyPushResults(db, storedBatch, results);
    const sentIds = new Set(batch.map((op) => op.op_id));
    if (!remaining.some((op) => sentIds.has(op.op_id))) return;
    for (const result of results) {
      if (result.status !== "failed" && result.status !== "rejected" && result.status !== "blocked") continue;
      const op = batch.find((candidate) => candidate.op_id === result.op_id);
      if (!op) continue;
      blockedEntities.add(op.entity_id);
      if (op.group_id !== undefined) blockedGroups.add(op.group_id);
    }
    // A blocked member holds its entire group, including members on other rows.
    let changed: boolean;
    do {
      changed = false;
      for (const op of remaining) {
        if (op.group_id !== undefined && blockedEntities.has(op.entity_id) && !blockedGroups.has(op.group_id)) {
          blockedGroups.add(op.group_id);
          changed = true;
        }
      }
    } while (changed);
    remaining = remaining.filter((op) => !sentIds.has(op.op_id)
      && !blockedEntities.has(op.entity_id)
      && (op.group_id === undefined || !blockedGroups.has(op.group_id)));
  }
}

async function applyPushResults(db: ClintraDatabase, toSend: readonly SyncOp[], results: readonly PushOpResult[]): Promise<void> {
  const now = new Date().toISOString();

  for (const result of results) {
    if (result.status === "blocked") {
      continue;
    }

    if (result.status === "accepted" || result.status === "duplicate") {
      await db.sync_ops.update(result.op_id, { synced_at: now, failure_count: 0, next_retry_at: null });

      if (result.status === "accepted") {
        const op = toSend.find((candidate) => candidate.op_id === result.op_id);
        if (op && op.action !== AuditAction.Delete) {
          await resolveTable(db, op.entity).update(op.entity_id, { rev: result.rev });
        }
      }
      continue;
    }

    const op = toSend.find((candidate) => candidate.op_id === result.op_id);
    if (!op) {
      continue;
    }

    if (result.status === "failed") {
      const failureCount = op.failure_count + 1;
      const nextRetryAt = new Date(Date.now() + backoffMsFor(failureCount)).toISOString();
      if (op.group_id !== undefined) {
        await backOffGroup(db, op.group_id, failureCount, nextRetryAt);
        continue;
      }
      await db.sync_ops.update(op.op_id, { failure_count: failureCount, next_retry_at: nextRetryAt });
      continue;
    }

    // rejected
    const reason = result.reason;
    if (op.group_id !== undefined) {
      if (reason !== GROUP_REJECTED_REASON) {
        await recordRefusedGroup(db, op, reason, now);
      }
      continue;
    }
    const isRefusedLateEdit = op.entity === "visit_form_data" && reason === CorrectionReason.Required;
    await db.transaction("rw", [...familyTables(db, op.entity), db.audit_log, db.sync_ops, db.sync_review], async () => {
      const payload = isRefusedLateEdit
        ? await settleRefusedLateEdit(db, op)
        : op.action === AuditAction.Create
          ? await foldChildOpsOfRejectedCreate(db, op)
          : op.payload;
      await db.sync_review.add({
        id: id(),
        op_id: op.op_id,
        entity: op.entity,
        entity_id: op.entity_id,
        reason,
        payload,
        needs_review: true,
        created_at: now,
        action: op.action,
        base_rev: op.base_rev,
      });
    });
  }

  // This device's own later writes of a row an accepted update just moved on.
  const stillUnsent = (await db.sync_ops.toArray()).filter((op) => op.synced_at === null);
  for (const { opId, baseRev } of rebaseUnsent(toSend, results, stillUnsent)) {
    await db.sync_ops.update(opId, { base_rev: baseRev });
  }
}

/**
 * Applies one pulled/bootstrapped change to its entity's local table — an
 * upsert by id (sync/pullCollisions.ts's applyPulledRow, which also settles a
 * local row of a different id holding the same unique key, so a collision
 * never fails the cycle), or a delete when payload is null. Shared by
 * runBootstrapWindow and runPullCycle's own loop below: both receive the
 * identical PulledChange shape, and both apply it the same way.
 */
async function applyChange(
  db: ClintraDatabase,
  change: { entity: string; entity_id: string; payload: Record<string, unknown> | null },
  pending: ReadonlySet<string>,
): Promise<void> {
  const table = resolveTable(db, change.entity);
  if (change.payload === null) {
    await table.delete(change.entity_id);
    return;
  }
  if (pending.has(rowKey(change.entity, change.entity_id)) && (await isNoNewerThanLocal(table, change.entity_id, change.payload))) {
    return;
  }
  await applyPulledRow(db, change.entity, change.payload);
}

/**
 * Applies one pulled page in one read-write transaction over every table,
 * so the rows with pending writes, read at its start, stay exact until it
 * commits: a write the user makes meanwhile waits for the page, and the
 * next page sees its op. Read once outside it, a tap landing while a long
 * page was still being applied had its row overwritten by that page.
 */
async function applyPage(db: ClintraDatabase, changes: readonly PulledChange[], identityMemberships?: PullSinceResult["identityMemberships"]): Promise<void> {
  await db.transaction("rw", db.tables, async () => {
    const pending = await rowsWithPendingWrites(db);
    for (const change of changes) {
      await applyChange(db, change, pending);
    }
    if (identityMemberships?.length) {
      await db.memberships.bulkUpdate(identityMemberships.map(({ id, ...changes }) => ({ key: id, changes })));
    }
  });
}

function rowKey(entity: string, entityId: string): string {
  return `${entity}:${entityId}`;
}

/**
 * The rows this device has written and not pushed yet, whose writes are
 * still on their way up (no open review holds them back). Read once per
 * pulled page.
 */
async function rowsWithPendingWrites(db: ClintraDatabase): Promise<Set<string>> {
  const reviews = await db.sync_review.toArray();
  const heldBack = new Set(reviews.filter((review) => review.needs_review).map((review) => review.op_id));
  const ops = await db.sync_ops.toArray();
  return new Set(
    ops.filter((op) => op.synced_at === null && !heldBack.has(op.op_id)).map((op) => rowKey(op.entity, op.entity_id)),
  );
}

/**
 * A pulled row at a rev this device already holds carries nothing the
 * local row lacks: it is the server's copy from before this device's own
 * later, unsent writes — typically the echo of a push that was in flight
 * while the user went on writing the same row (the #44 live failure: a
 * pulled "booked" over a local "arrived" made the next tap an invalid
 * transition that wrote nothing). Such a row is skipped; those writes'
 * push and the pull after it bring the server's row. A newer rev — another
 * device moved the row on — is applied as before, and the unsent write
 * meets its conflict on push.
 */
async function isNoNewerThanLocal(table: Table<unknown, string>, entityId: string, payload: Record<string, unknown>): Promise<boolean> {
  const local = (await table.get(entityId)) as { rev?: unknown } | undefined;
  const localRev = typeof local?.rev === "number" ? local.rev : null;
  const pulledRev = typeof payload.rev === "number" ? payload.rev : null;
  return localRev !== null && pulledRev !== null && pulledRev <= localRev;
}

/** The sync_review reason recordDeviceSeries leaves when the server reports a different series than the one this device already mints in. */
export const DEVICE_SERIES_CONFLICT_REASON = "device_series_conflict";

/**
 * Records this device's number series from a pull or bootstrap page
 * (docs/schema.md's v16 additions). The only expected change is null to a
 * number: a device registered before series existed learning its own. A
 * series this device already holds is never overwritten — numbers already
 * printed in it must keep meaning what they meant — so a different non-null
 * value from the server is logged and left for a person as one sync_review
 * row (entity "device", reason device_series_conflict, both values in its
 * payload; one open row at a time, not one per cycle). That row has no op
 * behind it and no rev to compare, so the review sheet shows it — with its
 * reference code — but never offers to resolve it: it needs support, not a
 * choice between two versions.
 */
async function recordDeviceSeries(db: ClintraDatabase, deviceSeries: number | null | undefined): Promise<void> {
  if (deviceSeries === null || deviceSeries === undefined) {
    return;
  }

  const deviceId = getDeviceId();
  const device = await db.device.get(deviceId);
  if (!device || device.series === deviceSeries) {
    return;
  }

  if (device.series === null || device.series === undefined) {
    await db.device.update(deviceId, { series: deviceSeries });
    return;
  }

  console.error(`sync_engine_device_series_conflict: stored ${device.series}, server reports ${deviceSeries}`);
  const reviews = await db.sync_review.toArray();
  const alreadyOpen = reviews.some(
    (review) => review.needs_review && review.entity === "device" && review.reason === DEVICE_SERIES_CONFLICT_REASON,
  );
  if (alreadyOpen) {
    return;
  }
  await db.sync_review.add({
    id: id(),
    op_id: id(),
    entity: "device",
    entity_id: deviceId,
    reason: DEVICE_SERIES_CONFLICT_REASON,
    payload: { stored_series: device.series, server_series: deviceSeries },
    needs_review: true,
    created_at: new Date().toISOString(),
    action: AuditAction.Update,
    base_rev: null,
  });
}

/**
 * Drains GET /api/sync/bootstrap before this device's very first ever
 * pullSince — see SyncTransport.pullBootstrap's own doc comment for the
 * full design (docs/dry-run.md's scenario 17: a replacement device used to
 * see the org's *oldest* history before today's schedule, since pullSince
 * pages strictly oldest-first). Deliberately does not touch
 * device.pull_cursor — that field's only writer remains runPullCycle's own
 * loop below, so this function's success or failure can never change what
 * "has this device ever completed a pull cycle" means. A transport failure
 * here is swallowed, not rethrown: runPullCycle's ordinary backfill still
 * runs immediately afterward regardless, and since pull_cursor is still
 * null, the very next cycle retries bootstrap from the start — safe and
 * idempotent, since every row it delivers is also reachable by the
 * ordinary backfill that always follows it.
 */
async function runBootstrapWindow(db: ClintraDatabase, transport: SyncTransport, deviceId: string): Promise<void> {
  let cursor: string | null = null;
  let hasMore = true;

  while (hasMore) {
    let result;
    try {
      result = await transport.pullBootstrap(cursor);
      setOrganizationSuspended(false);
      recordTransportSuccess();
    } catch (error) {
      if (error instanceof SyncOrganizationSuspendedError) {
        setOrganizationSuspended(true);
        return;
      }
      if (error instanceof SyncAuthError) {
        await handleAuthError(db, error);
      } else {
        recordTransportFailure();
      }
      return;
    }

    await applyPage(db, result.changes, result.identityMemberships);
    await recordDeviceSeries(db, result.deviceSeries);
    if (result.codeNotices !== undefined) setCodeNotices(result.codeNotices, deviceId);
    if (result.supportSessions !== undefined) setSupportSessions(result.supportSessions);
    await db.device.update(deviceId, {
      ...(result.identityEnforcedAt === undefined ? {} : { identity_enforced_at: result.identityEnforcedAt }),
      ...(result.identityRolloutAutoAt === undefined ? {} : { identity_rollout_auto_at: result.identityRolloutAutoAt }),
      ...(result.identityRollout === undefined ? {} : { identity_rollout: result.identityRollout }),
    });

    cursor = result.cursor;
    hasMore = result.hasMore;
  }
}

/**
 * One pull cycle: resumes from this device's own persisted cursor
 * (device.pull_cursor — never localStorage, same reasoning as the device id
 * itself, db/deviceRegistration.ts), applies every returned change to its
 * entity's local table (a plain upsert by id, or a delete when payload is
 * null — a pulled row's rev travels with it, same as an accepted push's
 * does), and follows `hasMore` to completion before returning, so a first
 * pull over a paginated history does not stop halfway and call itself
 * "done" (docs/sync-plan.md's Q9; api/docs/rls.md's "The sync pull
 * endpoint"). Requires a registered device — the same standing assumption
 * every other sync entry point makes.
 *
 * device.pull_cursor being null means this device has never completed a
 * pull cycle at all (it starts null at registration and becomes a real
 * string, "0" or higher, the moment the loop below writes it even once) —
 * exactly the signal that distinguishes a genuinely fresh/replacement
 * device from one merely behind by a few minutes. Only that first case
 * ever runs runBootstrapWindow; every other call to this function skips it
 * entirely, unchanged from before that function existed.
 */
export async function runPullCycle(db: ClintraDatabase, transport: SyncTransport): Promise<void> {
  const deviceId = getDeviceId();
  const device = await db.device.get(deviceId);
  if (!device) {
    throw new Error("pull_requires_registered_device");
  }

  if (device.pull_cursor === null) {
    await runBootstrapWindow(db, transport, deviceId);
    if (isOrganizationSuspended()) return;
  }

  let cursor = device.pull_cursor;
  let hasMore = true;

  while (hasMore) {
    let result;
    try {
      result = await transport.pullSince(cursor);
      setOrganizationSuspended(false);
      recordTransportSuccess();
    } catch (error) {
      if (error instanceof SyncOrganizationSuspendedError) {
        setOrganizationSuspended(true);
        return;
      }
      if (error instanceof SyncAuthError) {
        await handleAuthError(db, error);
        return;
      }
      recordTransportFailure();
      return;
    }

    await applyPage(db, result.changes, result.identityMemberships);
    await recordDeviceSeries(db, result.deviceSeries);
    if (result.codeNotices !== undefined) setCodeNotices(result.codeNotices, deviceId);
    if (result.supportSessions !== undefined) setSupportSessions(result.supportSessions);

    cursor = result.cursor;
    hasMore = result.hasMore;
    await db.device.update(deviceId, {
      pull_cursor: cursor,
      pull_has_more: hasMore,
      ...(result.identityEnforcedAt === undefined ? {} : { identity_enforced_at: result.identityEnforcedAt }),
      ...(result.identityRolloutAutoAt === undefined ? {} : { identity_rollout_auto_at: result.identityRolloutAutoAt }),
      ...(result.identityRollout === undefined ? {} : { identity_rollout: result.identityRollout }),
    });
  }
}

/** Feeds an audit pass's outcome into the same transport health the entity sync reports. */
function recordAuditOutcome(outcome: AuditSyncOutcome): void {
  if (outcome === "suspended") {
    setOrganizationSuspended(true);
  } else if (outcome === "unauthenticated") {
    notifySyncAuthError();
  } else if (outcome === "sign_in_required") {
    recordTransportSuccess(); // reachable; the pull before it recorded the enforcement
  } else if (outcome === "unreachable") {
    recordTransportFailure();
  } else {
    recordTransportSuccess();
  }
}

/**
 * The audit rows' part of a cycle (sync/auditSync.ts; docs/audit-sync.md):
 * this device's rows up, then the other devices' rows down. Skipped for a
 * transport with no audit endpoints (a test double), and stopped after the
 * push when the push could not reach the server.
 */
export async function runAuditCycle(db: ClintraDatabase, transport: SyncTransport): Promise<void> {
  if (isSupportMode()) {
    if (hasAuditEndpoints(transport)) recordAuditOutcome(await runAuditPull(db, transport));
    return;
  }
  if (!hasAuditEndpoints(transport)) {
    return;
  }
  const pushed = await runAuditPush(db, transport);
  recordAuditOutcome(pushed);
  if (pushed !== "done") {
    return;
  }
  recordAuditOutcome(await runAuditPull(db, transport));
}

export interface SyncEngineHandle {
  /** Runs a cycle immediately (subject to the same never-concurrent guard as the timer). */
  triggerSync: () => void;
  /** Detaches every listener and stops the timer. */
  stop: () => void;
}

/**
 * Whether this device can run a cycle yet, and a way to hear the moment it
 * can (db/deviceRegistration.ts's deviceReadiness): a pull needs the device
 * row, which the day screen's load writes after the engine has started.
 */
export interface DeviceReadiness {
  isReady: () => boolean;
  subscribe: (listener: () => void) => () => void;
}

const ALWAYS_READY: DeviceReadiness = {
  isReady: () => true,
  subscribe: () => () => {},
};

/**
 * Drives runSyncCycle then runPullCycle, in that order, every cycle: on a
 * timer while the tab is visible, immediately on visibilitychange to
 * visible, and immediately after any mutate() commit (via the
 * MUTATION_EVENT_NAME window event) — including calls made through the
 * returned handle's triggerSync. A cycle already in flight is never
 * re-entered; a trigger that arrives mid-cycle is simply dropped; the next
 * cycle picks up whatever remains unsent or unpulled. Runs in the
 * background — no caller ever awaits a cycle to render a screen.
 *
 * No cycle runs before deviceReadiness says the device is ready; the first
 * one runs the moment it does, so a fresh load's first pull never waits for
 * the timer.
 */
export function startSyncEngine(
  db: ClintraDatabase,
  transport: SyncTransport,
  intervalMs: number = DEFAULT_INTERVAL_MS,
  deviceReadiness: DeviceReadiness = ALWAYS_READY,
): SyncEngineHandle {
  let isRunning = false;
  let hasPrunedAudit = false;
  let timerId: ReturnType<typeof setInterval> | null = null;
  let lastSuspendedCheck = Date.now();

  // Once per start: pulled audit rows past the 60-day window go.
  async function pruneAuditOnce(): Promise<void> {
    if (!hasPrunedAudit) {
      await pruneRemoteAuditRows(db);
      hasPrunedAudit = true;
    }
  }

  async function cycle() {
    if (isOrganizationSuspended()) {
      lastSuspendedCheck = Date.now();
      await runPullCycle(db, transport);
      if (isOrganizationSuspended()) return;
    }
    await runSyncCycle(db, transport);
    if (isOrganizationSuspended()) return;
    await pruneAuditOnce();
    await runPullCycle(db, transport);
    if (!isOrganizationSuspended()) await runAuditCycle(db, transport);
  }

  function runGuarded() {
    if (isRunning || !deviceReadiness.isReady()
      || (isOrganizationSuspended() && Date.now() - lastSuspendedCheck < 15 * 60_000)) {
      return;
    }
    isRunning = true;
    // Entity ops go up before audit rows, so the server holds the entities
    // first; each pull follows its push.
    cycle()
      .catch((error: unknown) => {
        console.error(error);
      })
      .finally(() => {
        if (isOrganizationSuspended()) lastSuspendedCheck = Date.now();
        isRunning = false;
      });
  }

  function stopTimer() {
    if (timerId !== null) {
      clearInterval(timerId);
      timerId = null;
    }
  }

  function startTimer() {
    stopTimer();
    timerId = setInterval(runGuarded, intervalMs);
  }

  function handleVisibilityChange() {
    if (document.visibilityState === "visible") {
      runGuarded();
      startTimer();
    } else {
      stopTimer();
    }
  }

  function handleOnline() {
    lastSuspendedCheck = -Infinity;
    runGuarded();
  }

  const hasDom = typeof document !== "undefined" && typeof window !== "undefined";

  if (hasDom) {
    document.addEventListener("visibilitychange", handleVisibilityChange);
    window.addEventListener(MUTATION_EVENT_NAME, runGuarded);
    window.addEventListener("online", handleOnline);
  }
  const unsubscribeDeviceReady = deviceReadiness.subscribe(runGuarded);

  if (!hasDom || document.visibilityState === "visible") {
    runGuarded();
    startTimer();
  }

  return {
    triggerSync: runGuarded,
    stop: () => {
      if (hasDom) {
        document.removeEventListener("visibilitychange", handleVisibilityChange);
        window.removeEventListener(MUTATION_EVENT_NAME, runGuarded);
        window.removeEventListener("online", handleOnline);
      }
      unsubscribeDeviceReady();
      stopTimer();
    },
  };
}
