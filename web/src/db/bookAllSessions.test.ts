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
import { CarePlanItemStatus, CarePlanStatus, type CarePlan, type CarePlanItem, type Membership, type Schedule } from "./types";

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
    const groups = new Set(ops.map((op) => op.group_id));
    expect(groups.size).toBe(3);
    for (const group of groups) {
      // The visit, its session's link, and the plan's own refresh when the link changes it (db/carePlans.ts).
      const entities = ops.filter((op) => op.group_id === group).map((op) => op.entity);
      expect(entities.slice(0, 2)).toEqual(["visits", "care_plan_items"]);
      expect(entities.slice(2).every((entity) => entity === "care_plans")).toBe(true);
    }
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
