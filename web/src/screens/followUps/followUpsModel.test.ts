import { describe, expect, it } from "vitest";
import {
  CarePlanItemStatus,
  CarePlanStatus,
  FollowUpCloseReason,
  FollowUpStatus,
  type CarePlan,
  type CarePlanItem,
  type FollowUp,
  type Patient,
  type Visit,
} from "../../db/types";
import type { Piastres } from "../../domain/money";
import { LocationScope, PractitionerScope } from "../../domain/scope";
import { addDaysToClinicDay, cairoInstant, clinicInstant, type ClinicDay } from "../../domain/time";
import { VisitSource } from "../../domain/visitSource";
import { VisitStatus } from "../../domain/visitStatus";
import { buildFollowUpsModel, type FollowUpsAccess, type FollowUpsSources } from "./followUpsModel";

// The Sunday clinic day at 00:05 on Monday in Cairo.
const TODAY: ClinicDay = "2026-12-27";
const NOW = new Date(clinicInstant(TODAY, "00:05"));
const ago = (days: number) => addDaysToClinicDay(TODAY, -days);

const ALL: FollowUpsAccess = {
  membership: { org_id: "org-1", location_scope: LocationScope.All, practitioner_scope: PractitionerScope.All, practitioner_id: null },
  listedLocationIds: new Set(),
  listedPractitionerIds: new Set(),
};

function patient(id: string, name: string, overrides: Partial<Patient> = {}): Patient {
  return { id, org_id: "org-1", full_name: name, phone: "+201001234567", gender: null, birth_year: null, note: null, created_at: NOW.toISOString(), rev: 1, ...overrides };
}

function visit(id: string, patientId: string, day: ClinicDay, status: Visit["status"], overrides: Partial<Visit> = {}): Visit {
  return {
    id, org_id: "org-1", location_id: "location-1", practitioner_id: "doctor-1", patient_id: patientId, service_id: "service-1",
    care_plan_item_id: null, visit_date: day, position: 1, scheduled_at: null, status, is_overbooked: false, source: VisitSource.Phone,
    arrived_at: null, started_at: null, ended_at: null, cancel_reason: null, rescheduled_from: null, created_by: "m-1",
    created_at: NOW.toISOString(), note: null, rev: 1, ...overrides,
  };
}

function followUp(id: string, origin: Visit, due: ClinicDay, overrides: Partial<FollowUp> = {}): FollowUp {
  return {
    id, org_id: origin.org_id, location_id: origin.location_id, patient_id: origin.patient_id, practitioner_id: origin.practitioner_id,
    visit_id: origin.id, due_date: due, status: FollowUpStatus.Open, closed_reason: null, closed_by: null, closed_at: null,
    created_by: "m-1", created_at: NOW.toISOString(), rev: 1, ...overrides,
  };
}

function sources(overrides: Partial<FollowUpsSources>): FollowUpsSources {
  return {
    followUps: [], visits: [], patients: [], carePlans: [], carePlanItems: [],
    practitionerNames: new Map([["doctor-1", "أحمد المصري"], ["doctor-2", "سارة"]]),
    serviceNames: new Map([["service-1", "علاج طبيعي"]]),
    messages: [], access: ALL, now: NOW, ...overrides,
  };
}

describe("buildFollowUpsModel: follow-ups", () => {
  const people = [patient("p-a", "أحمد"), patient("p-b", "بسمة", { gender: "female", phone: null }), patient("p-c", "كريم"), patient("p-d", "دينا")];
  const origins = people.map((person) => visit(`v-${person.id}`, person.id, ago(30), VisitStatus.Completed));

  it.each([
    ["2026-12-31", "23:59", false],
    ["2027-01-01", "00:30", false],
    ["2027-01-01", "05:59", false],
    ["2027-01-01", "06:00", true],
  ] as const)("moves a follow-up from due today to overdue at 06:00 (%s %s Cairo)", (day, time, overdue) => {
    const model = buildFollowUpsModel(sources({
      patients: people, visits: origins,
      followUps: [followUp("due-this-evening", origins[0], "2026-12-31")],
      now: new Date(cairoInstant(day, time)),
    }));
    expect(model.overdue.map((row) => row.dueDate)).toEqual(overdue ? ["2026-12-31"] : []);
    expect(model.week.map((row) => row.dueDate)).toEqual(overdue ? [] : ["2026-12-31"]);
  });

  it("puts open ones due before today in overdue, oldest first, and those due today to six days ahead in week", () => {
    const model = buildFollowUpsModel(sources({
      patients: people,
      visits: origins,
      followUps: [
        followUp("f-a", origins[0], ago(1)),
        followUp("f-b", origins[1], ago(12)),
        followUp("f-c", origins[2], TODAY),
        followUp("f-d", origins[3], addDaysToClinicDay(TODAY, 7)),
      ],
    }));
    expect(model.overdue.map((row) => row.followUp.id)).toEqual(["f-b", "f-a"]);
    expect(model.week.map((row) => row.followUp.id)).toEqual(["f-c"]);
    expect(model.overdue[0]).toMatchObject({ name: "بسمة", hasPhone: false, female: true, doctorName: "أحمد المصري" });
  });

  it("leaves out closed ones, booked or done ones, and keeps one whose later visit was cancelled", () => {
    const model = buildFollowUpsModel(sources({
      patients: people,
      visits: [
        ...origins,
        visit("later-b", "p-b", addDaysToClinicDay(TODAY, 3), VisitStatus.Booked),
        visit("later-c", "p-c", ago(2), VisitStatus.Completed),
        visit("later-d", "p-d", ago(2), VisitStatus.Cancelled),
      ],
      followUps: [
        followUp("f-a", origins[0], ago(5), { status: FollowUpStatus.Closed, closed_reason: FollowUpCloseReason.Refused, closed_by: "m-1", closed_at: NOW.toISOString() }),
        followUp("f-b", origins[1], ago(5)),
        followUp("f-c", origins[2], ago(5)),
        followUp("f-d", origins[3], ago(5)),
      ],
    }));
    expect(model.overdue.map((row) => row.followUp.id)).toEqual(["f-d"]);
  });

  it("leaves out one whose visit never finished, and one on a visit row now booked for another patient", () => {
    const cancelled = visit("v-cancelled", "p-a", ago(30), VisitStatus.Cancelled);
    const missed = visit("v-missed", "p-c", ago(30), VisitStatus.NoShow);
    // The row of p-d's visit was freed and reused for p-a: the follow-up still names p-d.
    const reused = visit("v-reused", "p-a", ago(30), VisitStatus.Completed);
    const model = buildFollowUpsModel(sources({
      patients: people,
      visits: [cancelled, missed, reused],
      followUps: [
        followUp("f-cancelled", cancelled, ago(5)),
        followUp("f-missed", missed, ago(5)),
        followUp("f-reused", reused, ago(5), { patient_id: "p-d" }),
      ],
    }));
    expect(model.overdue).toEqual([]);
    expect(model.patientCount).toBe(0);
  });

  it("leaves out an archived patient's follow-ups, overdue or this week", () => {
    const archived = people.map((person) => ({ ...person, archived_at: NOW.toISOString() }));
    const model = buildFollowUpsModel(sources({
      patients: archived,
      visits: origins,
      followUps: [followUp("f-a", origins[0], ago(1)), followUp("f-c", origins[2], TODAY)],
    }));
    expect(model.overdue).toEqual([]);
    expect(model.week).toEqual([]);
    expect(model.patientCount).toBe(0);
  });

  it("names the doctor only when the clinic has more than one", () => {
    const one = buildFollowUpsModel(sources({
      patients: people,
      visits: origins,
      followUps: [followUp("f-a", origins[0], ago(1))],
      practitionerNames: new Map([["doctor-1", "أحمد المصري"]]),
    }));
    expect(one.overdue[0].doctorName).toBe("");
  });

  it("says when a reminder was last opened", () => {
    const model = buildFollowUpsModel(sources({
      patients: people,
      visits: origins,
      followUps: [followUp("f-a", origins[0], ago(3))],
      messages: [{ visit_id: origins[0].id, template_key: "followup_due", attempted_at: cairoInstant(ago(2), "11:00") }],
    }));
    expect(model.overdue[0].lastReminderAt).toBe(cairoInstant(ago(2), "11:00"));
  });

  it("shows only the branches and doctors the membership may see", () => {
    const elsewhere = visit("v-x", "p-a", ago(30), VisitStatus.Completed, { location_id: "location-2" });
    const otherDoctor = visit("v-y", "p-c", ago(30), VisitStatus.Completed, { practitioner_id: "doctor-2" });
    const scoped = buildFollowUpsModel(sources({
      patients: people,
      visits: [elsewhere, otherDoctor],
      followUps: [followUp("f-x", elsewhere, ago(3)), followUp("f-y", otherDoctor, ago(3))],
      access: {
        membership: { org_id: "org-1", location_scope: LocationScope.Listed, practitioner_scope: PractitionerScope.Self, practitioner_id: "doctor-1" },
        listedLocationIds: new Set(["location-1"]),
        listedPractitionerIds: new Set(),
      },
    }));
    expect(scoped.overdue).toEqual([]);
    expect(scoped.patientCount).toBe(0);
  });
});

describe("buildFollowUpsModel: stalled plans", () => {
  const yasser = patient("p-y", "ياسر");
  const plan: CarePlan = {
    id: "plan-1", org_id: "org-1", location_id: "location-1", template_id: "general", patient_id: "p-y", practitioner_id: "doctor-1",
    goal: "علاج طبيعي للركبة", diagnosis: "خشونة", planned_count: 4, total_price: 60000 as Piastres, paid: 0 as Piastres,
    status: CarePlanStatus.Active, started_at: cairoInstant(ago(40), "10:00"), expected_end: cairoInstant(ago(19), "00:00"), rev: 1,
  };
  const done = [visit("s1", "p-y", ago(40), VisitStatus.Completed), visit("s2", "p-y", ago(33), VisitStatus.Completed)];
  const item = (sequence: number, overrides: Partial<CarePlanItem> = {}): CarePlanItem => ({
    id: `item-${sequence}`, care_plan_id: "plan-1", service_id: "service-1", sequence, visit_id: done[sequence - 1]?.id ?? null,
    min_gap_days: sequence === 1 ? 0 : 7, depends_on_item_id: null, price: 15000 as Piastres, status: CarePlanItemStatus.Planned, rev: 1,
    ...overrides,
  });

  it("lists an active plan whose next session is more than a week overdue, with its tiles", () => {
    const model = buildFollowUpsModel(sources({ patients: [yasser], visits: done, carePlans: [plan], carePlanItems: [1, 2, 3, 4].map((n) => item(n)) }));
    expect(model.stalled).toHaveLength(1);
    expect(model.stalled[0]).toMatchObject({ done: 2, total: 4, stalledDays: 26, sessionsLeft: 2, valueLeft: 30000, lastVisitId: "s2" });
    expect(model.stalled[0].next.item.id).toBe("item-3");
    expect(model.stalledTiles).toEqual({ patients: 1, sessionsLeft: 2, valueLeft: 30000 });
  });

  it("leaves out an archived patient's plan", () => {
    const model = buildFollowUpsModel(sources({ patients: [{ ...yasser, archived_at: NOW.toISOString() }], visits: done, carePlans: [plan], carePlanItems: [1, 2, 3, 4].map((n) => item(n)) }));
    expect(model.stalled).toEqual([]);
    expect(model.stalledTiles).toEqual({ patients: 0, sessionsLeft: 0, valueLeft: 0 });
  });

  it("leaves out a stopped plan, a booked one, and skipped sessions from what is left", () => {
    const booked = visit("s3", "p-y", addDaysToClinicDay(TODAY, 2), VisitStatus.Booked);
    expect(buildFollowUpsModel(sources({ patients: [yasser], visits: done, carePlans: [{ ...plan, status: CarePlanStatus.Stopped }], carePlanItems: [1, 2, 3].map((n) => item(n)) })).stalled).toEqual([]);
    expect(buildFollowUpsModel(sources({ patients: [yasser], visits: [...done, booked], carePlans: [plan], carePlanItems: [item(1), item(2), item(3, { visit_id: "s3" })] })).stalled).toEqual([]);
    const skipped = buildFollowUpsModel(sources({ patients: [yasser], visits: done, carePlans: [plan], carePlanItems: [item(1), item(2), item(3), item(4, { status: CarePlanItemStatus.Skipped })] }));
    expect(skipped.stalled[0]).toMatchObject({ total: 3, sessionsLeft: 1, valueLeft: 15000 });
  });
});

describe("buildFollowUpsModel: lapsed patients", () => {
  it("lists patients last seen more than 180 days ago with nothing booked, newest first, and no one else", () => {
    const people = [
      patient("p-old", "قديم"), patient("p-older", "أقدم"), patient("p-recent", "قريب"), patient("p-booked", "محجوز"),
      patient("p-archived", "مؤرشف", { archived_at: NOW.toISOString() }), patient("p-open", "متابعة مفتوحة"), patient("p-edge", "حد"),
    ];
    const visits = [
      visit("v-old", "p-old", ago(181), VisitStatus.Completed),
      visit("v-older", "p-older", ago(400), VisitStatus.Completed),
      visit("v-recent", "p-recent", ago(100), VisitStatus.Completed),
      visit("v-booked-1", "p-booked", ago(300), VisitStatus.Completed),
      visit("v-booked-2", "p-booked", addDaysToClinicDay(TODAY, 10), VisitStatus.Booked),
      visit("v-archived", "p-archived", ago(300), VisitStatus.Completed),
      visit("v-open", "p-open", ago(300), VisitStatus.Completed),
      // Exactly 180 days: not yet.
      visit("v-edge", "p-edge", ago(180), VisitStatus.Completed),
    ];
    const model = buildFollowUpsModel(sources({ patients: people, visits, followUps: [followUp("f-open", visits[6], ago(250))] }));
    expect(model.lapsed.map((row) => row.patientId)).toEqual(["p-old", "p-older"]);
    // The overdue follow-up is listed there instead.
    expect(model.overdue.map((row) => row.patientId)).toEqual(["p-open"]);
    expect(model.patientCount).toBe(3);
  });

  it("lists a patient whose follow-up was fulfilled and who has not been seen for more than 180 days since", () => {
    const origin = visit("v-origin", "p-came", ago(400), VisitStatus.Completed);
    const came = visit("v-came", "p-came", ago(370), VisitStatus.Completed);
    const model = buildFollowUpsModel(sources({
      patients: [patient("p-came", "رجع")],
      visits: [origin, came],
      // Still open: "done" is never stored.
      followUps: [followUp("f-came", origin, ago(372))],
    }));
    expect(model.overdue).toEqual([]);
    expect(model.lapsed.map((row) => row.patientId)).toEqual(["p-came"]);
  });

  it("is empty with no data", () => {
    expect(buildFollowUpsModel(sources({}))).toEqual({
      overdue: [], week: [], stalled: [], stalledTiles: { patients: 0, sessionsLeft: 0, valueLeft: 0 }, lapsed: [], patientCount: 0,
    });
  });
});
