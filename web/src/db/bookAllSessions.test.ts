import { beforeEach, describe, expect, it } from "vitest";
import { setActiveMembershipId } from "../auth/session";
import { planBookAll, type PlannerInput } from "../domain/bookAllPlanner";
import { id } from "../domain/id";
import type { Piastres } from "../domain/money";
import { GENERAL_SPECIALTY_TEMPLATE_ID } from "../domain/referenceData";
import { generateSlotTimes } from "../domain/schedule";
import { cairoInstant, weekdayOf } from "../domain/time";
import { VisitSource } from "../domain/visitSource";
import { VisitStatus } from "../domain/visitStatus";
import { BookAllError, bookAllSessions } from "./bookAllSessions";
import { ClintraDatabase } from "./database";
import { seedDatabase } from "./seed";
import { CarePlanItemStatus, CarePlanStatus, ScheduleExceptionType, type CarePlan, type CarePlanItem, type Membership, type Schedule, type SyncOp, type Visit } from "./types";
import { ScheduleMode } from "../domain/scheduleMode";
import { formatSlashDayMonth } from "../domain/slashDate";
import { runSyncCycle } from "../sync/engine";
import { describeLostBooking, describeSyncReview, SESSION_BOOKING_REFUSED_LABEL } from "../sync/reviewSummary";
import { GROUP_REJECTED_REASON } from "../sync/syncGroups";
import type { PullSinceResult, PushOpResult, SyncTransport } from "../sync/transport";

let db: ClintraDatabase;
let doctor: Membership;
let plan: CarePlan;
let items: CarePlanItem[];
let schedules: Schedule[];

const START = "2027-01-05";

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-book-all-test-${crypto.randomUUID()}`);
  await seedDatabase(db);
  doctor = (await db.memberships.toArray()).find((membership) => membership.practitioner_id !== null)!;
  setActiveMembershipId(doctor.id);
  schedules = (await db.schedules.toArray()).filter((row) => row.practitioner_id === doctor.practitioner_id);
  const [patient] = await db.patients.toArray();
  const [, service] = await db.services.toArray();
  plan = {
    id: id(), org_id: doctor.org_id, location_id: schedules[0].location_id, template_id: GENERAL_SPECIALTY_TEMPLATE_ID, patient_id: patient.id,
    practitioner_id: doctor.practitioner_id!, goal: "علاج طبيعي", diagnosis: "خشونة", planned_count: 3, total_price: 0 as Piastres,
    paid: 0 as Piastres, status: CarePlanStatus.Active, started_at: "2027-01-01T08:00:00.000Z", expected_end: "2027-02-01T08:00:00.000Z", rev: 1,
  };
  items = [1, 2, 3].map((sequence) => ({
    id: id(), care_plan_id: plan.id, service_id: service.id, sequence, visit_id: null, min_gap_days: 3, depends_on_item_id: null,
    price: service.default_price, status: CarePlanItemStatus.Planned, rev: 1,
  }));
  await db.care_plans.add(plan);
  await db.care_plan_items.bulkAdd(items);
});

async function proposals(overrides: Partial<PlannerInput> = {}) {
  const firstSlot = generateSlotTimes(schedules.find((row) => row.weekday === weekdayOf(START))!)[1];
  return planBookAll({
    sessions: items.map((item) => ({ itemId: item.id, sequence: item.sequence, serviceId: item.service_id, minGapDays: item.min_gap_days })),
    previousDay: null, weekdays: new Set([weekdayOf(START), (weekdayOf(START) + 3) % 7]), time: firstSlot, startDay: START,
    practitionerId: plan.practitioner_id, locationId: plan.location_id, schedules, exceptions: await db.schedule_exceptions.toArray(),
    visits: await db.visits.toArray(), ...overrides,
  });
}

describe("bookAllSessions", () => {
  it("books every chosen session and links it, each session its own sync group of its visit and its link", async () => {
    const chosen = await proposals();
    expect(chosen.every((row) => row.status === "free")).toBe(true);
    expect(await bookAllSessions(db, plan, chosen)).toEqual({ booked: 3 });

    const stored = await db.care_plan_items.bulkGet(items.map((item) => item.id));
    const visits = await db.visits.bulkGet(stored.map((item) => item!.visit_id!));
    expect(visits.map((visit) => [visit!.visit_date, visit!.status, visit!.patient_id])).toEqual(
      chosen.map((row) => [row.day, VisitStatus.Booked, plan.patient_id]),
    );
    const ops = (await db.sync_ops.toArray()).sort((a, b) => a.created_at.localeCompare(b.created_at));
    const groups = new Set(ops.filter((op) => op.group_id !== undefined).map((op) => op.group_id));
    expect(groups.size).toBe(3);
    for (const group of groups) {
      expect(ops.filter((op) => op.group_id === group).map((op) => op.entity)).toEqual(["visits", "care_plan_items"]);
    }
    // The plan's refresh: once, last, in no group — another device's plan edit must not refuse a session with it.
    const planOps = ops.filter((op) => op.entity === "care_plans");
    expect(planOps).toHaveLength(1);
    expect(planOps[0].group_id).toBeUndefined();
    expect(ops.at(-1)).toBe(planOps[0]);
  });

  it("writes nothing when one chosen slot was taken meanwhile", async () => {
    const chosen = await proposals();
    const [location] = await db.locations.toArray();
    const second = chosen[1];
    const slots = generateSlotTimes(schedules.find((row) => row.weekday === weekdayOf(second.day!))!);
    await db.visits.add({
      id: id(), org_id: plan.org_id, location_id: location.id, practitioner_id: plan.practitioner_id, patient_id: plan.patient_id,
      service_id: null, care_plan_item_id: null, visit_date: second.day!, position: slots.indexOf(second.time!) + 1,
      scheduled_at: cairoInstant(second.day!, second.time!), unique_scheduled_at: cairoInstant(second.day!, second.time!),
      status: VisitStatus.Booked, is_overbooked: false, source: VisitSource.Phone, arrived_at: null, started_at: null, ended_at: null,
      cancel_reason: null, rescheduled_from: null, created_by: doctor.id, created_at: "2027-01-01T08:00:00.000Z", note: null, rev: 1,
    });
    const before = [await db.visits.count(), await db.sync_ops.count(), await db.audit_log.count()];

    await expect(bookAllSessions(db, plan, chosen)).rejects.toThrow(BookAllError.SlotTaken);
    expect([await db.visits.count(), await db.sync_ops.count(), await db.audit_log.count()]).toEqual(before);
    expect((await db.care_plan_items.bulkGet(items.map((item) => item.id))).map((item) => item!.visit_id)).toEqual([null, null, null]);
  });

  it("refuses nothing chosen, or a closed or full proposal", async () => {
    await expect(bookAllSessions(db, plan, [])).rejects.toThrow(BookAllError.NothingChosen);
    const [first] = await proposals();
    await expect(bookAllSessions(db, plan, [{ ...first, status: "closed", time: null }])).rejects.toThrow(BookAllError.NotBookable);
    expect(await db.sync_ops.count()).toBe(0);
  });
});

describe("bookAllSessions on the server", () => {
  /**
   * A server that refuses one session's group for its slot (its first op
   * the real reason, the rest group_rejected), may refuse the plan's own
   * refresh as stale, and accepts every other op.
   */
  class SessionServer implements SyncTransport {
    private readonly refusedDay: string | null;
    private readonly stalePlan: boolean;
    constructor(refusedDay: string | null, stalePlan: boolean) {
      this.refusedDay = refusedDay;
      this.stalePlan = stalePlan;
    }
    async pushOps(ops: readonly SyncOp[]): Promise<PushOpResult[]> {
      const refusedGroups = new Set(
        ops.filter((op) => op.entity === "visits" && (op.payload as Visit).visit_date === this.refusedDay).map((op) => op.group_id),
      );
      const seen = new Set<string | undefined>();
      return ops.map((op) => {
        if (op.group_id !== undefined && refusedGroups.has(op.group_id)) {
          const first = !seen.has(op.group_id);
          seen.add(op.group_id);
          return first
            ? { op_id: op.op_id, status: "rejected", reason: "conflict_slot_taken" }
            : { op_id: op.op_id, status: "rejected", reason: GROUP_REJECTED_REASON };
        }
        if (op.entity === "care_plans" && this.stalePlan) {
          return { op_id: op.op_id, status: "rejected", reason: "conflict_stale_rev" };
        }
        return { op_id: op.op_id, status: "accepted", rev: (op.base_rev ?? 0) + 1 };
      });
    }
    async pullSince(): Promise<PullSinceResult> {
      return { cursor: "0", hasMore: false, changes: [] };
    }
    async pullBootstrap(): Promise<PullSinceResult> {
      return { cursor: "0:", hasMore: false, changes: [] };
    }
  }

  async function syncUntilSettled(transport: SyncTransport): Promise<void> {
    for (let cycle = 0; cycle < 5; cycle++) {
      await runSyncCycle(db, transport);
    }
  }

  it("a slot another device took sends that one session to the review, named, and the others stay booked", async () => {
    const chosen = await proposals();
    await bookAllSessions(db, plan, chosen);
    await syncUntilSettled(new SessionServer(chosen[1].day, false));

    const stored = await db.care_plan_items.bulkGet(items.map((item) => item.id));
    expect(stored.map((item) => item!.visit_id === null)).toEqual([false, true, false]);
    const reviews = await db.sync_review.toArray();
    expect(reviews).toHaveLength(1);
    expect(describeSyncReview(reviews[0])).toBe(SESSION_BOOKING_REFUSED_LABEL);
    const patient = (await db.patients.get(plan.patient_id))!;
    expect(describeLostBooking(reviews[0], new Map([[patient.id, patient.full_name]]))).toBe(
      `${patient.full_name} — الساعة ${chosen[1].time} · ${formatSlashDayMonth(chosen[1].day!)} · جلسة 2`,
    );
    expect((await db.sync_ops.toArray()).filter((op) => op.entity === "visits").every((op) => op.synced_at !== null)).toBe(true);
  });

  it("another device's edit of the plan costs only its refresh: every session lands", async () => {
    const chosen = await proposals();
    await bookAllSessions(db, plan, chosen);
    await syncUntilSettled(new SessionServer(null, true));

    const stored = await db.care_plan_items.bulkGet(items.map((item) => item.id));
    expect(stored.every((item) => item!.visit_id !== null)).toBe(true);
    const visitOps = (await db.sync_ops.toArray()).filter((op) => op.entity === "visits" || op.entity === "care_plan_items");
    expect(visitOps.every((op) => op.synced_at !== null)).toBe(true);
  });

  it("books a queue day through the queue, with no time", async () => {
    const queueRows = schedules.map((row) => ({ ...row, mode: ScheduleMode.Queue, slot_minutes: null, max_capacity: 30 }));
    await db.schedules.bulkPut(queueRows);
    schedules = queueRows;
    const chosen = await proposals({ time: null });
    expect(chosen.every((row) => row.mode === ScheduleMode.Queue && row.time === null)).toBe(true);
    await bookAllSessions(db, plan, chosen);
    const visits = await db.visits.bulkGet((await db.care_plan_items.bulkGet(items.map((item) => item.id))).map((item) => item!.visit_id!));
    expect(visits.map((visit) => visit!.scheduled_at)).toEqual([null, null, null]);
  });

  it("refuses a day closed since it was proposed, writing nothing", async () => {
    const chosen = await proposals();
    await db.schedule_exceptions.add({
      id: id(), practitioner_id: plan.practitioner_id, date: chosen[2].day!, type: ScheduleExceptionType.Closed, start_time: null,
      end_time: null, shift_minutes: null, reason: null, rev: 1,
    });
    const before = [await db.visits.count(), await db.sync_ops.count()];
    await expect(bookAllSessions(db, plan, chosen)).rejects.toThrow(BookAllError.DayClosed);
    expect([await db.visits.count(), await db.sync_ops.count()]).toEqual(before);
  });
});
