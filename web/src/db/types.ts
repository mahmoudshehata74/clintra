import type { CancelReason, VisitStatus } from "../domain/visitStatus";
import type { VisitSource } from "../domain/visitSource";
import type { ScheduleMode } from "../domain/scheduleMode";
import type { Role } from "../domain/role";
import type { LocationScope, PractitionerScope } from "../domain/scope";
import type { Piastres } from "../domain/money";
import type { ClinicDay, ClockTime, Instant } from "../domain/time";

export type { ClinicDay, ClockTime, Instant };

export const PlanTier = {
  Small: "small",
  Medium: "medium",
  Large: "large",
} as const;

export type PlanTier = (typeof PlanTier)[keyof typeof PlanTier];

export interface Organization {
  id: string;
  name: string;
  plan_tier: PlanTier;
  created_at: Instant;
}

export interface Location {
  id: string;
  org_id: string;
  name: string;
  address: string;
  phone: string;
  is_active: boolean;
}

export interface User {
  id: string;
  full_name: string;
  phone: string;
  email: string | null;
  is_active: boolean;
}

export interface Membership {
  id: string;
  user_id: string;
  org_id: string;
  role: Role;
  location_scope: LocationScope;
  practitioner_scope: PractitionerScope;
  /** Required only when practitioner_scope is "self". */
  practitioner_id: string | null;
  pin_hash: string | null;
  /**
   * Per-membership salt for pin_hash (Argon2id). Nullable for rows written
   * before database version 9, and for any membership whose PIN has not been
   * set yet. See db/deviceRegistration.ts's sibling auth modules
   * (auth/pinHash.ts) and docs/schema.md's v9 additions.
   */
  pin_salt: string | null;
  is_active: boolean;
  /**
   * The name this organization uses for the member, trimmed, at most 120
   * characters (docs/schema.md's v21 additions). Null — or absent, on a row
   * stored before the column existed — reads as the user's full_name:
   * domain/staffName.ts's staffName is the one place that decides.
   */
  display_name?: string | null;
  username?: string | null;
  permissions?: string[];
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

/** Natural key is the composite membership_id + location_id; `id` added as the Dexie primary key. */
export interface MembershipLocation {
  id: string;
  membership_id: string;
  location_id: string;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

/** Natural key is the composite membership_id + practitioner_id; `id` added as the Dexie primary key. */
export interface MembershipPractitioner {
  id: string;
  membership_id: string;
  practitioner_id: string;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

export interface Practitioner {
  id: string;
  org_id: string;
  user_id: string | null;
  full_name: string;
  specialty_id: string;
  /** Trimmed; "" means no title (domain/practitionerProfile.ts). */
  title: string;
  is_active: boolean;
  /** The medical syndicate registration number, trimmed; null when none is on record (docs/schema.md's v18 additions). */
  syndicate_number: string | null;
  /** Server-assigned; see docs/schema.md's v12 additions. */
  rev: number;
}

/** Natural key is the composite practitioner_id + location_id; `id` added as the Dexie primary key. */
export interface PractitionerLocation {
  id: string;
  practitioner_id: string;
  location_id: string;
  is_active: boolean;
  rev: number;
}

export interface Service {
  id: string;
  org_id: string;
  name: string;
  duration_minutes: number;
  default_price: Piastres;
  is_active: boolean;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

export interface ServicePriceOverride {
  id: string;
  service_id: string;
  practitioner_id: string | null;
  location_id: string | null;
  price: Piastres;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

export interface Schedule {
  id: string;
  practitioner_id: string;
  location_id: string;
  /** 0-6. */
  weekday: number;
  start_time: ClockTime;
  end_time: ClockTime;
  mode: ScheduleMode;
  /**
   * The mode from next_mode_from on — a slots/queue switch dated tomorrow by
   * the working-hours editor (db/scheduleModeSwitch.ts). Null, or absent on
   * a row written before it existed, with no switch pending. Read a day's
   * mode through effectiveScheduleMode, never mode alone.
   */
  next_mode?: ScheduleMode | null;
  /** The first Cairo day next_mode applies to; set and cleared with next_mode. */
  next_mode_from?: ClinicDay | null;
  /** Slots mode only. */
  slot_minutes: number | null;
  /** Queue mode only. */
  max_capacity: number | null;
  /** Defaults to 1. */
  resource_count: number;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

export const ScheduleExceptionType = {
  Closed: "closed",
  Extra: "extra",
  Shifted: "shifted",
} as const;

export type ScheduleExceptionType = (typeof ScheduleExceptionType)[keyof typeof ScheduleExceptionType];

export interface ScheduleException {
  id: string;
  practitioner_id: string;
  date: ClinicDay;
  type: ScheduleExceptionType;
  start_time: ClockTime | null;
  end_time: ClockTime | null;
  shift_minutes: number | null;
  /**
   * A closure's optional reason ("سبب الإجازة"), at most 200 characters;
   * null when none was given and on a date's own hours (docs/schema.md's
   * v27 additions). Optional: a row stored or pulled before it reads as
   * having none.
   */
  reason?: string | null;
  /** Server-assigned; see docs/schema.md's v26 additions. */
  rev: number;
}

export interface Patient {
  id: string;
  org_id: string;
  full_name: string;
  phone: string | null;
  gender: string | null;
  birth_year: number | null;
  note: string | null;
  created_at: Instant;
  /**
   * When the patient was archived (db/patientArchive.ts); null while they
   * are not. Absent on a row written before docs/schema.md's v25 additions
   * and not yet upgraded or pulled again — read as not archived.
   */
  archived_at?: Instant | null;
  /**
   * The patient asked for no automatic messages (P9): set by the front desk, or by a "وقف" reply. Absent on a row
   * written before docs/schema.md's v37 additions — read as false.
   */
  messages_opt_out?: boolean;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

export interface Visit {
  id: string;
  org_id: string;
  location_id: string;
  practitioner_id: string;
  patient_id: string;
  service_id: string | null;
  /** Left null in v1. */
  care_plan_item_id: string | null;
  visit_date: ClinicDay;
  position: number;
  /** Null in queue mode. */
  scheduled_at: Instant | null;
  /**
   * Equal to scheduled_at, except entirely absent (not merely null) when
   * is_overbooked is true. Backs the unique index below: IndexedDB excludes
   * a record from a compound index the moment any of its key path
   * components is undefined, so overbooked visits are simply invisible to
   * this index instead of colliding with each other. See docs/schema.md.
   */
  unique_scheduled_at?: Instant;
  status: VisitStatus;
  is_overbooked: boolean;
  source: VisitSource;
  arrived_at: Instant | null;
  started_at: Instant | null;
  ended_at: Instant | null;
  cancel_reason: CancelReason | null;
  rescheduled_from: string | null;
  /** Membership id. */
  created_by: string;
  created_at: Instant;
  /**
   * The doctor's quick free-text note on this visit — null when there is
   * none, never an empty string (db/visitNote.ts's setVisitNote normalises
   * that). Added in local database version 14; see docs/schema.md.
   */
  note: string | null;
  /**
   * Mirrors the server's row-versioning column of the same name
   * (`enforce_row_rev()`, `2026_09_12_000012_add_row_versioning.php`) —
   * never assigned by this device, only ever overwritten by (a) the
   * response to an accepted push of this row, or (b) a pulled row's own
   * `rev` (see sync/engine.ts). A row this device created but has never
   * had confirmed by a real server starts at 1, the same value the
   * server's own INSERT trigger would assign — see database.ts's version
   * 12 upgrade for why that specific number, not 0, is what an
   * unconfirmed row gets.
   */
  rev: number;
}

/** Natural key is the composite practitioner_id + location_id + date; `id` added as the Dexie primary key. */
export interface DayState {
  id: string;
  practitioner_id: string;
  location_id: string;
  date: ClinicDay;
  delay_minutes: number;
  is_closed: boolean;
  /** Derived from started_at to ended_at. */
  avg_consult_minutes: number | null;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

export const InvoiceStatus = {
  Unpaid: "unpaid",
  Partial: "partial",
  Paid: "paid",
  Void: "void",
} as const;

export type InvoiceStatus = (typeof InvoiceStatus)[keyof typeof InvoiceStatus];

export interface Invoice {
  id: string;
  org_id: string;
  location_id: string;
  /** Sequential per location per calendar year within one device's series (see issued_year and series). */
  number: number;
  /**
   * The Africa/Cairo calendar year `number` is scoped to (see
   * domain/time.ts's cairoYear) — a real, indexed field rather than a value
   * derived from issued_at on read, since the compound unique index backing
   * `number`'s per-location-per-year uniqueness needs an actual key path.
   * Added alongside that index in local database version 7.
   */
  issued_year: number;
  /**
   * The number series of the device that minted `number` (its
   * DeviceRegistration.series): each device numbers only inside its own
   * series, so two devices at one location can never mint the same
   * invoice number, and a printed number never changes. 1 for every row
   * written before local database version 15. See docs/schema.md's v16
   * additions.
   */
  series: number;
  patient_id: string;
  practitioner_id: string;
  visit_id: string | null;
  total: Piastres;
  paid: Piastres;
  status: InvoiceStatus;
  issued_at: Instant;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

export interface InvoiceItem {
  id: string;
  invoice_id: string;
  service_id: string;
  description: string;
  qty: number;
  unit_price: Piastres;
  total: Piastres;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

/**
 * A visit's prescription — at most one per visit (unique visit_id). Created
 * together with its first item by db/prescriptions.ts, which mints its
 * number inside this device's own series exactly like an invoice's
 * (location_id, issued_year, series, number). Locked once printed_at is set:
 * neither it nor its items change again, on this device or on the server.
 * See docs/schema.md's v17 additions.
 */
export interface Prescription {
  id: string;
  org_id: string;
  location_id: string;
  visit_id: string;
  patient_id: string;
  practitioner_id: string;
  /** The number series of the device that minted `number` (DeviceRegistration.series). */
  series: number;
  /** The Africa/Cairo calendar year `number` is scoped to (domain/time.ts's cairoYear). */
  issued_year: number;
  /** Sequential per location per calendar year within one device's series. */
  number: number;
  /**
   * The diagnosis as the first print put it on paper: the visit's as it
   * stood then, or null until then, when the visit had none, or when that
   * print left it off ("اطبع التشخيص" off) — so reprints repeat the choice.
   */
  diagnosis: string | null;
  /** Set once, by the first print; null while the prescription is still editable. */
  printed_at: Instant | null;
  /** Membership id — the practitioner who wrote it. */
  created_by: string;
  created_at: Instant;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

/** One drug line on a prescription. */
export interface PrescriptionItem {
  id: string;
  prescription_id: string;
  /** Trimmed, never empty (e.g. "Diclofenac 50mg"). */
  name: string;
  /** e.g. "Tablet", "Gel". */
  form: string | null;
  /** The Arabic dosage line; trimmed, never empty. */
  instructions: string;
  /** What prints: the duration as typed or chosen ("شهر", "7 أيام"). */
  duration: string | null;
  /**
   * The duration as a number of days, 1 to 730, read from `duration`
   * (domain/rxDuration.ts); null when the text says no number or the drug is
   * ongoing. Absent on a row from before v33, which reads as null.
   */
  duration_days?: number | null;
  /** "مستمر": taken with no end. Absent on a row from before v33, which reads as false. */
  is_ongoing?: boolean;
  note: string | null;
  /** 1-based, in append order; removing an item does not renumber the rest. */
  position: number;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

/** One drug line of a saved prescription list, as a drug line holds it. */
export interface PrescriptionTemplateItem {
  name: string;
  form: string | null;
  instructions: string;
  duration: string | null;
  duration_days: number | null;
  is_ongoing: boolean;
  note: string | null;
}

/**
 * "روشتات محفوظة" (docs/schema.md's v33 additions): a practitioner's saved
 * drug list, added to a visit's prescription in one tap. Never deleted:
 * archived. One active name per practitioner.
 */
export interface PrescriptionTemplate {
  id: string;
  org_id: string;
  practitioner_id: string;
  /** Trimmed, 1 to 80 characters. */
  name: string;
  /** 1 to 20 drug lines, in order. */
  items: PrescriptionTemplateItem[];
  archived_at: Instant | null;
  /** Membership id: the practitioner's login that saved it. */
  created_by: string;
  created_at: Instant;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

export const PaymentMethod = {
  Cash: "cash",
  Card: "card",
  Wallet: "wallet",
  Transfer: "transfer",
} as const;

export type PaymentMethod = (typeof PaymentMethod)[keyof typeof PaymentMethod];

export interface Payment {
  id: string;
  invoice_id: string;
  /**
   * Denormalised from the invoice at write time (not just derivable by a
   * join) so receipt_number's per-location sequence, and its backing unique
   * index, can be queried and enforced directly on this table. Added in
   * local database version 7.
   */
  location_id: string;
  amount: Piastres;
  method: PaymentMethod;
  /** Sequential per location within one device's series, across all time — never reused, never per-invoice or per-year. */
  receipt_number: string;
  /** The minting device's number series — see Invoice.series. */
  series: number;
  note: string | null;
  /**
   * True when a cash_close already existed for this payment's location and
   * day at the moment it was recorded — a late payment on an already-closed
   * day, flagged so it stands out in the audit log rather than silently
   * blending into the closed day's numbers. Added in local database version 7.
   */
  after_close: boolean;
  /** Membership id. */
  created_by: string;
  created_at: Instant;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

export interface CashClose {
  id: string;
  location_id: string;
  date: ClinicDay;
  /**
   * The drawer's opening float, counted before the day's first payment
   * (docs/schema.md's v24 additions); 0 on every close stored before it.
   * total_expected includes it.
   */
  opening_amount: Piastres;
  /** opening_amount plus the paid sum of the day's invoices (db/cashClose.ts). */
  total_expected: Piastres;
  total_collected: Piastres;
  difference: Piastres;
  /** Required when difference is not zero. */
  difference_note: string | null;
  /** Membership id. */
  closed_by: string;
  closed_at: Instant;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

export const AuditAction = {
  Create: "create",
  Update: "update",
  Delete: "delete",
} as const;

export type AuditAction = (typeof AuditAction)[keyof typeof AuditAction];

export interface AuditLog {
  id: string;
  org_id: string;
  actor_membership_id: string;
  entity: string;
  entity_id: string;
  action: AuditAction;
  before: unknown | null;
  after: unknown | null;
  at: Instant;
  credential_id?: string | null;
  proof?: string | null;
  /**
   * A strictly monotonic, globally-unique write counter — never two writes
   * ever share a value, unlike `at`, which is millisecond-resolution and can
   * collide between two mutations of the same entity written back to back.
   * Reserved inside the same transaction as the row itself (see db/mutate.ts,
   * the same pattern invoices.number already uses), so it survives a reload
   * and two tabs writing at once, not just same-process ordering. This is
   * what `undoMostRecentMutation` compares to decide "most recent" — never
   * `at` directly.
   */
  seq: number;
}

/**
 * An audit row as the audit sheet and the invoice read it, whichever device
 * wrote it (db/auditEntries.ts): this device's own `audit_log` row without
 * its device-local `seq`, or a row pulled from another device.
 */
export type AuditEntry = Omit<AuditLog, "seq" | "credential_id" | "proof">;

/**
 * An audit row another device of the organization wrote, pulled from
 * GET /api/audit/pull (sync/auditSync.ts; docs/audit-sync.md). Kept in its
 * own store, `remote_audit_log`, so nothing that reasons about this
 * device's own `seq` (undo, the session-link restore) ever sees it. Never
 * edited; deleted only by the 60-day retention (sync/auditSync.ts's
 * pruneRemoteAuditRows). Added in database version 23.
 */
export interface RemoteAuditLog extends AuditEntry {
  /** The scope tags its device pushed (domain/auditScope.ts); null = organization-wide. */
  location_id: string | null;
  practitioner_id: string | null;
  /** The device that wrote it. */
  device_id: string;
}

/**
 * One outbound change, queued for the future sync transport. Added in
 * database version 2, alongside the audited mutation pipeline (see
 * db/mutate.ts). op_id is its own primary key, distinct from entity_id.
 */
export interface SyncOp {
  op_id: string;
  entity: string;
  entity_id: string;
  action: AuditAction;
  payload: unknown;
  device_id: string;
  created_at: Instant;
  actor_membership_id?: string | null;
  credential_id?: string | null;
  proof?: string | null;
  /** The canonical message for the stored proof, including the revision sent on the wire. */
  proof_message?: string;
  synced_at: Instant | null;
  /**
   * The entity's `rev` as this device last saw it, required by the server
   * for every update/delete (docs/sync-plan.md's Q5) and never sent for a
   * create — there is no prior row to have a rev at all. Set once, at
   * queue time, by db/mutate.ts; never revised afterward.
   */
  base_rev: number | null;
  /**
   * How many consecutive times the transport has reported this exact op
   * `failed` (a server bug, never a business conflict — docs/sync-plan.md's
   * Q11). Drives the backoff `next_retry_at` below and, past a cap, an
   * escalation to "needs support" (sync/engine.ts). Never incremented for
   * `rejected` or `blocked` — only `failed`.
   */
  failure_count: number;
  /** Set after a `failed` result; this op is not resent before this instant. Null means eligible now. */
  next_retry_at: Instant | null;
  /**
   * Ops written as one change that only makes sense whole (a queue
   * reorder's position moves — db/visitQueue.ts) share one id: the server
   * applies them together or not at all, and a refused group leaves one
   * review (sync/engine.ts). Absent on every other op. Not indexed, so no
   * database version.
   */
  group_id?: string;
  /** For an op in a group: the row as it was before this op, so a refused group can put its rows back. Never sent. */
  group_before?: unknown;
}

/**
 * Written by the sync engine when the transport rejects a pushed op — the
 * op itself is never deleted or marked synced, so nothing about the write is
 * lost; this is the record an assistant reviews. Added in database version 6.
 */
export interface SyncReview {
  id: string;
  op_id: string;
  entity: string;
  entity_id: string;
  reason: string;
  payload: unknown;
  needs_review: boolean;
  created_at: Instant;
  /**
   * The rejected op's own action and base_rev, carried over so
   * sync/reviewActions.ts can decide how to resolve this without
   * re-reading a sync_ops row that may already be gone (e.g. after
   * resolution deletes it). A `create` rejection (a slot/unique-key
   * collision) has no server row to rebase onto under this entity_id at
   * all — docs/sync-plan.md's Q7; only an `update`/`delete` rejection
   * with a real `base_rev` is ever rebasable.
   */
  action: AuditAction;
  base_rev: number | null;
}

/**
 * This browser's device registration: its stable id and the org+location it
 * serves. Exactly one row per browser — the row's `id` IS the device_id. The
 * single source of truth for these three ids (see db/deviceRegistration.ts's
 * getDeviceBinding), so the eventual Laravel-backed registration is a
 * one-file change. Added in database version 8; the device id moved here from
 * localStorage, which no longer holds device identity.
 */
/**
 * One of this device's own settings (db/preferences.ts), keyed by name —
 * today only "appearance". Added in database version 22; local-only: never
 * synced, never audited, so it stays with this browser.
 */
export interface DevicePreference {
  key: string;
  value: string;
}

export interface IdentityRolloutNotice {
  /** When enforcement starts whatever is left; null while no owner account is ready. */
  enforce_at: string | null;
  /** Active members without a username, by membership id. */
  members: string[];
  /** Live devices nobody has signed in on with a password. */
  devices: { id: string; location_id: string; series: number }[];
}

export interface DeviceRegistration {
  id: string;
  support?: { expires_at: string; include_clinical: boolean; admin_name: string };
  org_id: string;
  /** Last organization enforcement timestamp reported by pull or bootstrap. */
  identity_enforced_at?: string | null;
  identity_rollout_auto_at?: string | null;
  /** What still blocks automatic enforcement, while the server announces it. */
  identity_rollout?: IdentityRolloutNotice | null;
  location_id: string;
  registered_at: Instant;
  /**
   * The last `sync_ledger.seq` this device has pulled (sync/engine.ts's
   * runPullCycle), opaque to this app the same way it is opaque to the
   * server's own client contract (docs/sync-plan.md's Q9). Null means this
   * device has never pulled anything yet. Kept here, not localStorage, for
   * the same reason the device id itself moved here in version 8: it
   * shares fate with the data it governs.
   */
  pull_cursor: string | null;
  /** The last pull page still had more history to fetch. */
  pull_has_more?: boolean;
  /**
   * The membership POST /api/devices/register resolved from the
   * activation code's owner phone — null for a device bound the old way
   * (db/seed.ts's demo/dev fallback, which never talks to a real server).
   * Added in database version 13.
   */
  membership_id: string | null;
  /**
   * The Sanctum bearer token from a real POST /api/devices/register
   * response — the credential sync/httpTransport.ts's HttpTransport sends
   * as `Authorization: Bearer <token>`. Null until real registration
   * completes. This is the one place it is ever stored; never logged,
   * never put in a URL (auth/RegistrationScreen.tsx, db/registration.ts).
   * Added in database version 13.
   */
  token: string | null;
  /**
   * This device's number series at its location, assigned by
   * POST /api/devices/register (or learned from the next pull or bootstrap,
   * for a device registered before series existed). Invoice and receipt
   * numbers are minted only inside it (db/visitCompletion.ts,
   * db/payments.ts). Null until the server has said — minting then refuses
   * (device_series_unknown) rather than guess. The seed/demo device, which
   * never talks to a server, is series 1. Added in database version 15.
   */
  series: number | null;
  /**
   * The highest number this device has minted in each of its series
   * (db/deviceRegistration.ts's numberMarkKey => number): invoices and
   * prescriptions per location, series and issued year, receipts per
   * location and series. Minting reads it together with the local max
   * (reserveNextNumber), so a number stays reserved after the row that
   * carried it is displaced by a pulled row and never reaches the server.
   * Absent until the first mint on a device registered after version 19,
   * which reads as no marks. Added in database version 19.
   */
  number_marks?: Record<string, number>;
  /**
   * The highest local `audit_log.seq` the server has answered for
   * (sync/auditSync.ts's runAuditPush): every row above it is still to go
   * up, so a device starts by pushing every row it holds. Absent reads as 0.
   * Added in database version 23.
   */
  audit_pushed_seq?: number;
  /**
   * The last `device_audit_log.seq` this device has pulled
   * (sync/auditSync.ts's runAuditPull). Absent or null: the next pull is
   * the first, which starts 14 Cairo days back. Added in database version 23.
   */
  audit_pull_cursor?: string | null;
  /**
   * An enforced clinic whose owner had no account when this device
   * registered: "this_device" creates it ("إنشاء حسابك", auth/OwnerSetup.tsx),
   * "first_device" waits for the clinic's first device (or owner recovery).
   * Cleared once this device creates the account; absent otherwise. Not
   * indexed, so no database version.
   */
  owner_setup?: "this_device" | "first_device";
}

export interface IdentityKeyPair {
  private_key: CryptoKey;
  public_key: JsonWebKey;
}

export interface DeviceKey extends IdentityKeyPair {
  device_id: string;
  bound?: boolean;
}

export interface PersonCredential extends IdentityKeyPair {
  id: string;
  device_id: string;
  membership_id: string;
  must_change_password: boolean;
  pin_hash?: string;
  pin_salt?: string;
}

// Declared now, unused in v1, no screens.

export const SpecialtyTemplateGeneration = {
  None: "none",
  Repeat: "repeat",
  Sequence: "sequence",
  Interval: "interval",
} as const;

export type SpecialtyTemplateGeneration =
  (typeof SpecialtyTemplateGeneration)[keyof typeof SpecialtyTemplateGeneration];

export const SpecialtyTemplatePricingMode = {
  PerItem: "per_item",
  Package: "package",
} as const;

export type SpecialtyTemplatePricingMode =
  (typeof SpecialtyTemplatePricingMode)[keyof typeof SpecialtyTemplatePricingMode];

export interface SpecialtyTemplate {
  id: string;
  /** Null means a system-wide template. */
  org_id: string | null;
  key: string;
  name: string;
  generation: SpecialtyTemplateGeneration;
  default_count: number | null;
  gap_days: number | null;
  resource_type: string | null;
  pricing_mode: SpecialtyTemplatePricingMode;
  stall_days: number | null;
  unit_label: string;
  provider_label: string;
  /** A clinic's own form, removed (P6): visits already written keep showing it; no doctor picks it again. */
  archived_at?: Instant | null;
  /** Server-assigned (P6); the contract's own rows carry none. */
  rev?: number;
}

export interface FormDefinition {
  id: string;
  template_id: string;
  version: number;
  schema: unknown;
  is_current: boolean;
  rev?: number;
}

/** Natural key is the composite visit_id + form_definition_id; `id` added as the Dexie primary key. */
export interface VisitFormData {
  id: string;
  visit_id: string;
  form_definition_id: string;
  data: unknown;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

/**
 * One correction of a completed visit's form (docs/schema.md's v28
 * additions, docs/design-clinical-corrections.md): the form as it stood
 * (`previous_data`, at `replaced_rev`) and as the correction left it
 * (`new_data`), with the reason. Written once by db/visitCorrections.ts,
 * never updated or deleted, here or on the server.
 */
export interface VisitFormRevision {
  id: string;
  org_id: string;
  visit_id: string;
  visit_form_data_id: string;
  /** 1, 2, 3… per form row, in correction order. */
  revision_no: number;
  /** The form row's rev this correction replaced. */
  replaced_rev: number;
  previous_data: unknown;
  new_data: unknown;
  /** Trimmed, 3 to 500 characters. */
  reason: string;
  /** Membership id: the visit's doctor or an owner. */
  corrected_by: string;
  corrected_at: Instant;
  /** The correcting device; the server stores its token's device whatever this says. */
  device_id: string;
  /** Server-assigned; always 1, since a revision is never updated. */
  rev: number;
}

/** A care plan's stored status (docs/schema.md's v20 additions); completed and stalled are derived, never stored (domain/carePlan.ts). */
export const CarePlanStatus = {
  Active: "active",
  Stopped: "stopped",
} as const;

export type CarePlanStatus = (typeof CarePlanStatus)[keyof typeof CarePlanStatus];

/** A session's stored status; done, booked and suggested are derived from its linked visit (domain/carePlan.ts). */
export const CarePlanItemStatus = {
  Planned: "planned",
  Skipped: "skipped",
} as const;

export type CarePlanItemStatus = (typeof CarePlanItemStatus)[keyof typeof CarePlanItemStatus];

/**
 * A patient's course of treatment with one practitioner (docs/schema.md's
 * v20 additions), created from a visit and written only through
 * db/carePlans.ts.
 */
export interface CarePlan {
  id: string;
  org_id: string;
  location_id: string;
  template_id: string;
  patient_id: string;
  practitioner_id: string;
  goal: string;
  diagnosis: string;
  /** The number of sessions not skipped; kept current by the writers. */
  planned_count: number;
  /** The sum of the prices of the sessions not skipped; kept current by the writers. */
  total_price: Piastres;
  /**
   * Always 0 and never read: what was paid is derived from the payments on
   * the invoices of the plan's linked visits (domain/carePlan.ts's
   * carePlanPaid).
   */
  paid: Piastres;
  status: CarePlanStatus;
  started_at: Instant;
  /**
   * The last session's display date (Cairo midnight), recomputed by the
   * writers; started_at while no session has a date yet.
   */
  expected_end: Instant;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

/** One session of a care plan. */
export interface CarePlanItem {
  id: string;
  care_plan_id: string;
  service_id: string;
  /** 1-based place in the plan, in creation order; never changes. */
  sequence: number;
  /** The visit that books this session; null while it is not booked. The only link between the two (visits.care_plan_item_id stays null). */
  visit_id: string | null;
  /** Days after the previous session's date this one is suggested for; 0 for a plan's first session. */
  min_gap_days: number;
  /** Unused in v1: always null. */
  depends_on_item_id: string | null;
  /** The service's effective price when the session was planned; what its visit is billed at. */
  price: Piastres;
  status: CarePlanItemStatus;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

/** How a message was handed to the patient: the app opens WhatsApp or the SMS app; nothing is sent by a provider. */
export const MessageChannel = {
  WhatsApp: "whatsapp",
  Sms: "sms",
} as const;

export type MessageChannel = (typeof MessageChannel)[keyof typeof MessageChannel];

/**
 * One message the app opened WhatsApp or SMS for (docs/schema.md's v19
 * additions). Written at that moment; only marked_sent_at ever changes
 * afterwards, and a message is never deleted (db/messages.ts).
 */
export interface Message {
  id: string;
  org_id: string;
  location_id: string;
  patient_id: string;
  visit_id: string | null;
  /** One of domain/messageTemplates.ts's six keys. */
  template_key: string;
  channel: MessageChannel;
  /** The patient's E.164 number, as it was when the message was opened. */
  phone: string;
  /** The rendered text handed to WhatsApp or SMS. */
  body: string;
  attempted_at: Instant;
  /** Set by hand ("اتبعتت"); null when not marked. */
  marked_sent_at: Instant | null;
  /** Membership id — whoever opened the message. */
  created_by: string;
  created_at: Instant;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

/**
 * An organization's edited body for one editable template key — an
 * override of the default that ships with the app
 * (domain/messageTemplates.ts). No row means the default applies.
 */
export interface MessageTemplate {
  id: string;
  org_id: string;
  /** One of the five editable keys; "custom" has no override. */
  key: string;
  body: string;
  /** Membership id — whoever last edited it. */
  updated_by: string;
  updated_at: Instant;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

export const FollowUpStatus = {
  Open: "open",
  Closed: "closed",
} as const;

export type FollowUpStatus = (typeof FollowUpStatus)[keyof typeof FollowUpStatus];

/** Why a follow-up was closed: "من غير متابعة", the patient refused, or could not be reached. */
export const FollowUpCloseReason = {
  NotNeeded: "not_needed",
  Refused: "refused",
  Unreachable: "unreachable",
} as const;

export type FollowUpCloseReason = (typeof FollowUpCloseReason)[keyof typeof FollowUpCloseReason];

/**
 * The follow-up a visit's practitioner asked for ("متابعة بعد"), one per
 * visit and never deleted (docs/schema.md's v32 additions). Whether it is
 * booked or done is derived from the patient's later visits, never stored
 * (domain/followUps.ts).
 */
export interface FollowUp {
  id: string;
  org_id: string;
  location_id: string;
  patient_id: string;
  practitioner_id: string;
  /** Unique: one follow-up per visit. */
  visit_id: string;
  due_date: ClinicDay;
  status: FollowUpStatus;
  /** Null while open. */
  closed_reason: FollowUpCloseReason | null;
  /** Membership id — who closed it; null while open. */
  closed_by: string | null;
  closed_at: Instant | null;
  /** Membership id — the practitioner's login that set it first. */
  created_by: string;
  created_at: Instant;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

/** One current medication on a clinical profile: its name, and its dose when given. */
export interface ProfileMedication {
  name: string;
  dose: string | null;
}

/**
 * A patient's clinical profile (docs/schema.md's v34 additions): allergies
 * — or "مفيش حساسية معروفة", never both — chronic conditions and current
 * medications. One per patient, clinical: practitioners write it, the front
 * desk is shown none of it. Never deleted.
 */
/** A patient's answer to the visit review (patient_clinical_profiles.review_consent). */
export type ReviewConsent = "yes" | "no";

export interface PatientClinicalProfile {
  id: string;
  org_id: string;
  /** Unique: one profile per patient. */
  patient_id: string;
  /** Trimmed, at most 20. */
  allergies: string[];
  no_known_allergies: boolean;
  /** Trimmed, at most 20. */
  chronic_conditions: string[];
  /** At most 30. */
  current_medications: ProfileMedication[];
  /**
   * The patient's answer to the visit review (AI.md): "yes", "no", or none
   * yet; who recorded it and when, set exactly when it is. Absent on a row
   * written before the column existed.
   */
  review_consent?: ReviewConsent | null;
  review_consent_by?: string | null;
  review_consent_at?: Instant | null;
  /** Membership id: who changed it last. */
  updated_by: string;
  updated_at: Instant;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

/** What an attachment is (docs/design-phase-2-4.md, P7; screen 29's chips). */
export const AttachmentKind = {
  Photo: "photo",
  Xray: "xray",
  Lab: "lab",
  Report: "report",
  Other: "other",
} as const;
export type AttachmentKind = (typeof AttachmentKind)[keyof typeof AttachmentKind];

export type AttachmentMime = "image/jpeg" | "image/png" | "image/webp" | "application/pdf";

/**
 * A patient's file (docs/schema.md's v36 additions): its metadata, synced;
 * the bytes go up through the attachment endpoints and stay on this device
 * in attachment_blobs. Only title, kind, taken_on and the removal change.
 */
export interface Attachment {
  id: string;
  org_id: string;
  location_id: string;
  patient_id: string;
  visit_id: string | null;
  kind: AttachmentKind;
  /** 1 to 120 characters, trimmed. A support session receives none (null). */
  title: string | null;
  taken_on: ClinicDay;
  mime: AttachmentMime;
  size_bytes: number;
  /** Lower-case hex of the file's bytes. */
  sha256: string;
  width: number | null;
  height: number | null;
  has_thumb: boolean;
  /** Membership id: who added it. */
  created_by: string;
  created_at: Instant;
  removed_at: Instant | null;
  removed_by: string | null;
  /** Server-assigned; see rev's own doc comment on Visit. */
  rev: number;
}

/**
 * This device's copy of an attachment's file or thumbnail, never synced. A
 * waiting one is the only copy until it is uploaded and is never dropped; an
 * uploaded one is a cache, dropped oldest-used first past the cap
 * (db/attachmentBlobs.ts).
 */
export interface AttachmentBlob {
  /** "<attachment id>:file" or "<attachment id>:thumb". */
  id: string;
  attachment_id: string;
  part: "file" | "thumb";
  blob: Blob;
  size: number;
  state: "waiting" | "uploaded" | "refused";
  /** Why the server refused it, kept for the sync review (the file stays openable). */
  refusal: string | null;
  used_at: Instant;
}

/**
 * A branch's live turn settings (TURN.md, screen 35), set by the owner: whether
 * the patient's link follows the turn on the visit's day, and at how many
 * ahead the patient is told. No row reads as on, at 4 (domain/turnInput.ts).
 */
export interface TurnSettings {
  id: string;
  org_id: string;
  location_id: string;
  enabled: boolean;
  /** 1 to 4. */
  near_at: number;
  updated_by: string;
  updated_at: Instant;
  rev: number;
}

/**
 * A message's confirmation link (P9, docs/schema.md's v37 additions): made by the device when it opens the message;
 * only the token's sha256 is stored, the token itself is only in the text handed to WhatsApp. Never changed.
 */
export interface VisitLink {
  id: string;
  org_id: string;
  visit_id: string;
  /** Lower-case sha256 hex of the token. */
  token_hash: string;
  /** 06:00 Cairo the morning after the visit's day (domain/visitLink.ts). */
  expires_at: Instant;
  created_by: string;
  created_at: Instant;
  rev: number;
}

/** An automatic message's state (auto_messages.status, P9). */
export type AutoMessageStatus = "queued" | "sent" | "delivered" | "read" | "failed" | "skipped";

/**
 * An automatic message (P9, docs/schema.md's v37 additions): written by the server only, pulled; one per visit, kind
 * and visit time. Never a body or a phone.
 */
export interface AutoMessage {
  id: string;
  org_id: string;
  location_id: string;
  visit_id: string;
  patient_id: string;
  template_key: "booking_confirmation" | "appointment_reminder";
  visit_at: Instant;
  status: AutoMessageStatus;
  /** Why it was not sent (skipped or failed): "opted_out", "visit_changed", "cap_reached", ... */
  reason: string | null;
  sent_at: Instant | null;
  created_at: Instant;
  updated_at: Instant;
  rev: number;
}

/** "هاجي" or "عايز أأجّل" (visit_responses.response). */
/** "on_way": "أنا في الطريق" from the live turn's page on the visit's day (TURN.md). */
export type VisitResponseKind = "coming" | "postpone" | "on_way";

/** A patient's answer to a link or a WhatsApp button (P9): written by the server only, pulled. The latest one wins. */
export interface VisitResponse {
  id: string;
  org_id: string;
  visit_id: string;
  link_id: string | null;
  response: VisitResponseKind;
  created_at: Instant;
  rev: number;
}
