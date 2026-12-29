import { beforeEach, describe, expect, it } from "vitest";
import { setActiveMembershipId } from "../auth/session";
import { describeAuditVerb } from "../domain/auditVerb";
import { id } from "../domain/id";
import { Role } from "../domain/role";
import { VisitSource } from "../domain/visitSource";
import { VisitStatus } from "../domain/visitStatus";
import { ClintraDatabase } from "./database";
import { closeFollowUp, FollowUpError, setVisitFollowUp } from "./followUps";
import { seedDatabase } from "./seed";
import { AuditAction, FollowUpCloseReason, FollowUpStatus, type Membership, type Visit } from "./types";

let db: ClintraDatabase;
let doctor: Membership;
let assistant: Membership;

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-follow-ups-test-${crypto.randomUUID()}`);
  await seedDatabase(db);
  const memberships = await db.memberships.toArray();
  doctor = memberships.find((membership) => membership.practitioner_id !== null)!;
  assistant = memberships.find((membership) => membership.role === Role.Assistant)!;
  setActiveMembershipId(doctor.id);
});

/** A visit of the doctor's, written straight into the store. */
async function makeVisit(overrides: Partial<Visit> = {}): Promise<Visit> {
  const [patient] = await db.patients.toArray();
  const [location] = await db.locations.toArray();
  const visit: Visit = {
    id: id(),
    org_id: location.org_id,
    location_id: location.id,
    practitioner_id: doctor.practitioner_id!,
    patient_id: patient.id,
    service_id: null,
    care_plan_item_id: null,
    visit_date: "2026-12-27",
    position: 900 + Math.floor(Math.random() * 1000),
    scheduled_at: null,
    status: VisitStatus.InRoom,
    is_overbooked: false,
    source: VisitSource.Phone,
    arrived_at: null,
    started_at: null,
    ended_at: null,
    cancel_reason: null,
    rescheduled_from: null,
    created_by: doctor.id,
    created_at: "2026-12-27T08:00:00.000Z",
    note: null,
    rev: 1,
    ...overrides,
  };
  await db.visits.add(visit);
  return visit;
}

async function writesNothing(write: () => Promise<unknown>, error: string) {
  const counts = async () => [await db.follow_ups.count(), await db.audit_log.count(), await db.sync_ops.count()];
  const before = await counts();
  await expect(write()).rejects.toThrow(error);
  expect(await counts()).toEqual(before);
}

describe("setVisitFollowUp", () => {
  it("creates one row for the visit, then moves and closes it, each write audited and queued", async () => {
    const visit = await makeVisit();
    const created = await setVisitFollowUp(db, visit.id, { kind: "due", dueDate: "2027-01-10" });
    expect(created).toMatchObject({
      visit_id: visit.id,
      patient_id: visit.patient_id,
      practitioner_id: visit.practitioner_id,
      location_id: visit.location_id,
      due_date: "2027-01-10",
      status: FollowUpStatus.Open,
      created_by: doctor.id,
    });

    await setVisitFollowUp(db, visit.id, { kind: "due", dueDate: "2027-01-03" });
    const closed = await setVisitFollowUp(db, visit.id, { kind: "none" });
    expect(closed).toMatchObject({
      id: created.id,
      due_date: "2027-01-03",
      status: FollowUpStatus.Closed,
      closed_reason: FollowUpCloseReason.NotNeeded,
      closed_by: doctor.id,
    });
    expect(await db.follow_ups.count()).toBe(1);

    const audit = (await db.audit_log.toArray()).filter((row) => row.entity === "follow_ups").sort((a, b) => a.seq - b.seq);
    expect(audit.map((row) => [row.action, describeAuditVerb(row)])).toEqual([
      [AuditAction.Create, "حدّد متابعة"],
      [AuditAction.Update, "غيّر ميعاد المتابعة"],
      [AuditAction.Update, "قفل المتابعة"],
    ]);
    const ops = (await db.sync_ops.toArray())
      .filter((op) => op.entity === "follow_ups")
      .sort((a, b) => a.created_at.localeCompare(b.created_at));
    expect(ops.map((op) => op.action)).toEqual([AuditAction.Create, AuditAction.Update, AuditAction.Update]);
  });

  it("opens a closed one again from a date, and writes nothing for the same choice twice", async () => {
    const visit = await makeVisit({ status: VisitStatus.Completed });
    await setVisitFollowUp(db, visit.id, { kind: "none" });
    const closed = await db.follow_ups.where("visit_id").equals(visit.id).first();
    // Made as "من غير متابعة": its date is the visit's day plus a week.
    expect(closed?.due_date).toBe("2027-01-03");
    const opsBefore = await db.sync_ops.count();
    await setVisitFollowUp(db, visit.id, { kind: "none" });
    expect(await db.sync_ops.count()).toBe(opsBefore);

    const reopened = await setVisitFollowUp(db, visit.id, { kind: "due", dueDate: "2027-01-27" });
    expect(reopened).toMatchObject({ status: FollowUpStatus.Open, closed_reason: null, closed_by: null, closed_at: null });
    expect(describeAuditVerb((await db.audit_log.orderBy("seq").last())!)).toBe("رجّع المتابعة");
  });

  it("refuses anyone but the visit's doctor, and writes nothing", async () => {
    const visit = await makeVisit();
    setActiveMembershipId(assistant.id);
    await writesNothing(() => setVisitFollowUp(db, visit.id, { kind: "due", dueDate: "2027-01-10" }), FollowUpError.NotPractitioner);
  });

  it("refuses a visit that is not in the room or completed", async () => {
    for (const status of [VisitStatus.Booked, VisitStatus.Arrived, VisitStatus.Cancelled, VisitStatus.NoShow]) {
      const visit = await makeVisit({ status });
      await writesNothing(() => setVisitFollowUp(db, visit.id, { kind: "due", dueDate: "2027-01-10" }), FollowUpError.VisitNotOpen);
    }
  });

  it("refuses a date on or before the visit's day, or more than 730 days after it", async () => {
    const visit = await makeVisit();
    for (const dueDate of ["2026-12-27", "2026-12-01", "2028-12-27", "2027-02-30"]) {
      await writesNothing(() => setVisitFollowUp(db, visit.id, { kind: "due", dueDate }), FollowUpError.InvalidDate);
    }
  });

  it("refuses a visit that does not exist", async () => {
    await writesNothing(() => setVisitFollowUp(db, "no-such-visit", { kind: "none" }), FollowUpError.VisitNotFound);
  });

  it("refuses a visit row reused for another patient after a follow-up was set on it, and leaves that follow-up alone", async () => {
    const visit = await makeVisit();
    const earlier = await setVisitFollowUp(db, visit.id, { kind: "due", dueDate: "2027-01-10" });
    // The slot was freed and booked again for someone else, keeping the visit's id (db/visitBooking.ts).
    await db.visits.update(visit.id, { patient_id: "patient-2" });
    await writesNothing(() => setVisitFollowUp(db, visit.id, { kind: "due", dueDate: "2027-01-03" }), FollowUpError.OtherPatient);
    expect(await db.follow_ups.get(earlier.id)).toEqual(earlier);
  });
});

describe("closeFollowUp", () => {
  it("lets anyone close an open one, with its reason and who closed it", async () => {
    const visit = await makeVisit();
    const followUp = await setVisitFollowUp(db, visit.id, { kind: "due", dueDate: "2027-01-10" });
    setActiveMembershipId(assistant.id);
    const closed = await closeFollowUp(db, followUp.id, FollowUpCloseReason.Unreachable);
    expect(closed).toMatchObject({ status: FollowUpStatus.Closed, closed_reason: FollowUpCloseReason.Unreachable, closed_by: assistant.id });
    expect(closed.closed_at).not.toBeNull();
  });

  it("lets only the follow-up's own doctor close it as not needed", async () => {
    const visit = await makeVisit();
    const followUp = await setVisitFollowUp(db, visit.id, { kind: "due", dueDate: "2027-01-10" });
    setActiveMembershipId(assistant.id);
    await writesNothing(() => closeFollowUp(db, followUp.id, FollowUpCloseReason.NotNeeded), FollowUpError.NotPractitioner);
    setActiveMembershipId(doctor.id);
    const closed = await closeFollowUp(db, followUp.id, FollowUpCloseReason.NotNeeded);
    expect(closed).toMatchObject({ closed_reason: FollowUpCloseReason.NotNeeded, closed_by: doctor.id });
  });

  it("refuses one already closed or missing, and writes nothing", async () => {
    const visit = await makeVisit();
    const followUp = await setVisitFollowUp(db, visit.id, { kind: "none" });
    await writesNothing(() => closeFollowUp(db, followUp.id, FollowUpCloseReason.Refused), FollowUpError.AlreadyClosed);
    await writesNothing(() => closeFollowUp(db, "no-such-follow-up", FollowUpCloseReason.Refused), FollowUpError.NotFound);
  });
});
