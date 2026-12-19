import type { AuditAction, IdentityRolloutNotice, RemoteAuditLog, SyncOp } from "../db/types";

/**
 * The outcome of pushing one op, keyed back to it by op_id so a batch push
 * can report per-op results. Matches POST /api/sync/push's five statuses
 * exactly (api/app/Support/Sync/SyncOpApplier.php,
 * api/app/Http/Controllers/SyncPushController.php) — see
 * docs/sync-plan.md's Q2/Q11 for why there are five, not three.
 */
export type PushOpResult =
  /** rev is the row's new server rev; sync/engine.ts writes it back to the local row. */
  | { op_id: string; status: "accepted"; rev: number }
  /** The transport had already seen this exact op_id — proof of dedup, not an error. */
  | { op_id: string; status: "duplicate" }
  /** A genuine business conflict; reason is a short machine code (e.g. "conflict_slot_taken"), not free text. */
  | { op_id: string; status: "rejected"; reason: string }
  /** A server bug or unmodelled failure, never a business conflict — retried with backoff, never reviewed (Q11). */
  | { op_id: string; status: "failed"; reason: string }
  /** Never attempted: an earlier op in the same batch, same entity_id, was rejected or failed first (Q2). */
  | { op_id: string; status: "blocked" };

/** One row of server-side history this device does not have applied locally yet. */
export interface PulledChange {
  /** Matches db.table(entity) exactly — one of the syncable tables (sync/syncableTables.ts). */
  entity: string;
  entity_id: string;
  /** The row's rev as of this change; written to the local row once applied. */
  rev: number;
  /** The entity's current full state, or null when it has since been deleted. */
  payload: Record<string, unknown> | null;
}

export interface PullSinceResult {
  /** Opaque; pass back on the next call to resume from here. */
  cursor: string;
  /** True when more remains beyond this page — call again with `cursor` before considering a pull cycle done. */
  hasMore: boolean;
  /** Changes the server has that this device does not, oldest first. */
  changes: PulledChange[];
  /**
   * The requesting device's own number series, as the server holds it
   * (`device_series` on GET /api/sync/pull and /api/sync/bootstrap —
   * docs/schema.md's v16 additions), so a device registered before series
   * existed learns its own. Absent or null when the transport has none to
   * report (FakeTransport, or a request with no device behind it).
   */
  deviceSeries?: number | null;
  codeNotices?: { id: string; purpose: "device" | "owner_recovery"; issued_at: string }[];
  supportSessions?: { device_id: string; admin_name: string; expires_at: string }[];
  /** The organization switch. Null means off; undefined means this transport supplies no signal. */
  identityEnforcedAt?: string | null;
  identityRolloutAutoAt?: string | null;
  identityRollout?: IdentityRolloutNotice | null;
  identityMemberships?: { id: string; username: string | null; permissions: string[] }[];
}

/**
 * The seam a real Laravel backend slots into. No call site anywhere in this
 * app is allowed to hardcode which implementation it talks to — every caller
 * takes a SyncTransport and depends on nothing beyond this interface.
 * FakeTransport (sync/fakeTransport.ts) implements it against a second local
 * database standing in for the network, for tests and for the app until a
 * real device credential exists to construct HttpTransport with (see its own
 * doc comment in sync/httpTransport.ts for why that switch isn't wired up
 * yet). Both implementations must return exactly this shape regardless of
 * how differently their underlying "servers" are built.
 */
export interface SyncTransport {
  /** Pushes ops (any order the caller likes) and returns one result per op, in the same order. */
  pushOps(ops: readonly SyncOp[]): Promise<PushOpResult[]>;
  /** Pulls one page of changes recorded since cursor (null for everything). */
  pullSince(cursor: string | null): Promise<PullSinceResult>;
  /**
   * Pulls one page of the brief's 60-day-back/60-day-forward window's
   * *current* state — today's schedule, fast — called once, in a loop
   * until hasMore is false, only before a device's very first ever
   * pullSince (sync/engine.ts's runPullCycle gates this on
   * device.pull_cursor being null). Never touches pullSince's own cursor;
   * whatever this returns is re-delivered, harmlessly, by the ordinary
   * pullSince backfill that always follows it. See
   * api/app/Support/Sync/SyncBootstrapPuller.php's doc comment for the
   * full design and docs/dry-run.md's scenario 17 for the problem this
   * solves.
   */
  pullBootstrap(cursor: string | null): Promise<PullSinceResult>;
}

/** One audit row as POST /api/audit/push takes it (docs/audit-sync.md's "Rows going up"). */
export interface WireAuditRow {
  id: string;
  credential_id?: string;
  proof?: string;
  org_id: string;
  location_id: string | null;
  practitioner_id: string | null;
  actor_membership_id: string;
  entity: string;
  entity_id: string;
  action: AuditAction;
  before: unknown | null;
  after: unknown | null;
  at: string;
}

/**
 * The outcome of pushing one audit row, keyed back to it by id
 * (api/app/Support/Sync/DeviceAuditPusher.php): accepted, duplicate (already
 * stored, the same row) and rejected are final; failed is sent again later.
 */
export type PushAuditResult =
  | { id: string; status: "accepted" | "duplicate" }
  | { id: string; status: "rejected" | "failed"; reason: string };

export interface PullAuditResult {
  /** Opaque; pass back on the next call. */
  cursor: string;
  hasMore: boolean;
  /** Other devices' rows, oldest first. */
  rows: RemoteAuditLog[];
}

/**
 * The audit endpoints (docs/audit-sync.md): their own push and pull, apart
 * from the entity sync above. HttpTransport and FakeTransport implement
 * both interfaces; a test double that implements only SyncTransport simply
 * has no audit sync (sync/engine.ts checks with hasAuditEndpoints).
 */
export interface AuditTransport {
  /** Pushes up to 200 rows; one result per row, in the same order. */
  pushAuditRows(rows: readonly WireAuditRow[]): Promise<PushAuditResult[]>;
  /** Pulls one page of other devices' rows after cursor (null: the first pull, 14 Cairo days back). */
  pullAuditSince(cursor: string | null): Promise<PullAuditResult>;
}

export function hasAuditEndpoints(transport: SyncTransport): transport is SyncTransport & AuditTransport {
  const candidate = transport as Partial<AuditTransport>;
  return typeof candidate.pushAuditRows === "function" && typeof candidate.pullAuditSince === "function";
}

/**
 * Thrown by a SyncTransport when the server rejects the request's
 * credential outright (HTTP 401) — distinct from every PushOpResult/pull
 * failure above, which all mean "the request was authenticated but this
 * particular op/page has a problem." An expired or revoked device
 * credential is a different class of fact the assistant can actually act
 * on (re-register the device), so sync/engine.ts must never let this reach
 * a generic `console.error` the way an ordinary thrown transport error
 * still does (docs/sync-plan.md's Q10) — see engine.ts's own handling.
 */
export class SyncAuthError extends Error {
  constructor() {
    super("sync_unauthenticated");
    this.name = "SyncAuthError";
  }
}

/**
 * The 401 of a live device nobody has signed in on since its organization
 * made password sign-in mandatory. The device itself is fine: a password
 * sign-in on it binds its key and sync resumes, so this never asks for a
 * re-activation.
 */
export class SyncSignInRequiredError extends SyncAuthError {
  readonly enforcedAt: string;

  constructor(enforcedAt: string) {
    super();
    this.name = "SyncSignInRequiredError";
    this.enforcedAt = enforcedAt;
  }
}

export class SyncOrganizationSuspendedError extends Error {
  constructor() {
    super("org_disabled");
    this.name = "SyncOrganizationSuspendedError";
  }
}
