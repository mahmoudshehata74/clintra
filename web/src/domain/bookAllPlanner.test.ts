import { describe, expect, it } from "vitest";
import { ScheduleExceptionType, type Schedule, type ScheduleException, type Visit } from "../db/types";
import { applyChanges, BOOK_ALL_MAX_SESSIONS, planBookAll, ProposalStatus, proposeOnDay, emptyTaken, type PlannerInput, type PlannerSession } from "./bookAllPlanner";
import { ScheduleMode } from "./scheduleMode";
import { cairoInstant, type ClinicDay, type ClockTime } from "./time";
import { VisitSource } from "./visitSource";
import { VisitStatus } from "./visitStatus";

const SATURDAY = 6;
const TUESDAY = 2;

function schedule(weekday: number, overrides: Partial<Schedule> = {}): Schedule {
  return {
    id: `s-${weekday}-${overrides.location_id ?? "loc-1"}`, practitioner_id: "doc-1", location_id: "loc-1", weekday, start_time: "17:00",
    end_time: "20:00", mode: ScheduleMode.Slots, slot_minutes: 30, max_capacity: null, resource_count: 1, rev: 1, ...overrides,
  };
}

let sequence = 0;
function visit(day: ClinicDay, time: ClockTime | null, overrides: Partial<Visit> = {}): Visit {
  sequence++;
  return {
    id: `v-${sequence}`, org_id: "org-1", location_id: "loc-1", practitioner_id: "doc-1", patient_id: "p-other", service_id: null,
    care_plan_item_id: null, visit_date: day, position: sequence, scheduled_at: time === null ? null : cairoInstant(day, time),
    status: VisitStatus.Booked, is_overbooked: false, source: VisitSource.Phone, arrived_at: null, started_at: null, ended_at: null,
    cancel_reason: null, rescheduled_from: null, created_by: "m-1", created_at: "2026-12-01T08:00:00.000Z", note: null, rev: 1, ...overrides,
  };
}

const sessions = (count: number, gap = 3): PlannerSession[] =>
  Array.from({ length: count }, (_, index) => ({ itemId: `item-${index + 4}`, sequence: index + 4, serviceId: "svc-1", minGapDays: gap }));

function input(overrides: Partial<PlannerInput> = {}): PlannerInput {
  return {
    sessions: sessions(5), previousDay: null, weekdays: new Set([SATURDAY, TUESDAY]), time: "17:30", startDay: "2026-12-29",
    practitionerId: "doc-1", locationId: "loc-1", schedules: [schedule(SATURDAY), schedule(TUESDAY)], exceptions: [], visits: [], ...overrides,
  };
}

const summary = (rows: ReturnType<typeof planBookAll>) => rows.map((row) => [row.sequence, row.day, row.time, row.status]);

describe("planBookAll", () => {
  it("proposes the chosen weekdays from the start day, each at least its gap after the one before", () => {
    // Tuesday 29 December 2026 on: Tue 29, Sat 2 Jan, Tue 5 Jan, Sat 9 Jan, Tue 12 Jan — across the year's end.
    expect(summary(planBookAll(input()))).toEqual([
      [4, "2026-12-29", "17:30", "free"],
      [5, "2027-01-02", "17:30", "free"],
      [6, "2027-01-05", "17:30", "free"],
      [7, "2027-01-09", "17:30", "free"],
      [8, "2027-01-12", "17:30", "free"],
    ]);
    // A week's gap skips the next chosen day.
    expect(planBookAll(input({ sessions: sessions(3, 7) })).map((row) => row.day)).toEqual(["2026-12-29", "2027-01-05", "2027-01-12"]);
    // The first gap counts from the last booked session.
    expect(planBookAll(input({ sessions: sessions(1, 7), previousDay: "2026-12-26" }))[0].day).toBe("2027-01-02");
  });

  it("moves a taken time to the nearest free slot that day, the later one on a tie, and marks it", () => {
    const rows = planBookAll(input({ sessions: sessions(1), visits: [visit("2026-12-29", "17:30")] }));
    expect(rows[0]).toMatchObject({ time: "18:00", status: ProposalStatus.Moved, requestedTime: "17:30" });
  });

  it("counts the doctor's visit at another branch at that time as taken, and a cancelled one as free", () => {
    const elsewhere = visit("2026-12-29", "17:30", { location_id: "loc-2" });
    expect(planBookAll(input({ sessions: sessions(1), visits: [elsewhere] }))[0]).toMatchObject({ time: "18:00", status: "moved" });
    const cancelled = visit("2026-12-29", "17:30", { status: VisitStatus.Cancelled });
    expect(planBookAll(input({ sessions: sessions(1), visits: [cancelled] }))[0]).toMatchObject({ time: "17:30", status: "free" });
  });

  it("never proposes two sessions on one slot", () => {
    const rows = planBookAll(input({ sessions: sessions(2, 0), weekdays: new Set([TUESDAY]) }));
    expect(rows.map((row) => [row.day, row.time])).toEqual([["2026-12-29", "17:30"], ["2026-12-29", "18:00"]]);
  });

  it("shows a closed day with its reason, books nothing there, and goes on from the next chosen weekday", () => {
    const closure: ScheduleException = {
      id: "x-1", practitioner_id: "doc-1", date: "2027-01-02", type: ScheduleExceptionType.Closed, start_time: null, end_time: null,
      shift_minutes: null, reason: "إجازة للدكتور", rev: 1,
    };
    expect(summary(planBookAll(input({ sessions: sessions(3), exceptions: [closure] })))).toEqual([
      [4, "2026-12-29", "17:30", "free"],
      [5, "2027-01-02", null, "closed"],
      [6, "2027-01-05", "17:30", "free"],
    ]);
    expect(planBookAll(input({ sessions: sessions(3), exceptions: [closure] }))[1].reason).toBe("إجازة للدكتور");
    // A weekday the doctor does not work at this branch reads as closed, with no reason.
    expect(planBookAll(input({ sessions: sessions(1), schedules: [schedule(TUESDAY, { location_id: "loc-2" })] }))[0]).toMatchObject({
      status: "closed", reason: null,
    });
  });

  it("says a day is full when no slot is free, and goes on", () => {
    const allTaken = ["17:00", "17:30", "18:00", "18:30", "19:00", "19:30"].map((time) => visit("2026-12-29", time));
    expect(summary(planBookAll(input({ sessions: sessions(2), visits: allTaken })))).toEqual([
      [4, "2026-12-29", null, "full"],
      [5, "2027-01-02", "17:30", "free"],
    ]);
  });

  it("adds to a queue day with no time, up to its capacity", () => {
    const queue = [schedule(TUESDAY, { mode: ScheduleMode.Queue, slot_minutes: null, max_capacity: 2 })];
    const rows = planBookAll(input({ sessions: sessions(3, 0), weekdays: new Set([TUESDAY]), schedules: queue, visits: [visit("2026-12-29", null)] }));
    expect(summary(rows)).toEqual([
      [4, "2026-12-29", null, "free"],
      [5, "2026-12-29", null, "full"],
      [6, "2027-01-05", null, "free"],
    ]);
    expect(rows[0].mode).toBe(ScheduleMode.Queue);
  });

  it("proposes nothing past 180 days, and at most 40 sessions", () => {
    const far = planBookAll(input({ sessions: sessions(2, 178), weekdays: new Set([TUESDAY]) }));
    expect(far.map((row) => [row.day, row.status])).toEqual([["2026-12-29", "free"], [null, "beyond"]]);
    expect(planBookAll(input({ sessions: sessions(45, 0), weekdays: new Set([0, 1, 2, 3, 4, 5, 6]) }))).toHaveLength(BOOK_ALL_MAX_SESSIONS);
    expect(planBookAll(input({ weekdays: new Set() })).every((row) => row.status === "beyond")).toBe(true);
  });

  it("takes each day's first slot with no time asked, and is empty with no sessions", () => {
    expect(planBookAll(input({ sessions: sessions(1), time: null }))[0]).toMatchObject({ time: "17:00", status: "free" });
    expect(planBookAll(input({ sessions: [] }))).toEqual([]);
  });

  it("reads a visit's time in Cairo: one at 17:00 Cairo (15:00 UTC) takes the 17:00 slot", () => {
    const atFive = visit("2026-12-29", "17:00");
    expect(planBookAll(input({ sessions: sessions(1), time: "17:00", visits: [atFive] }))[0]).toMatchObject({ time: "17:30", status: "moved" });
  });

  it("offers no slot already past today", () => {
    const now = { day: "2026-12-29", time: "17:40" as const };
    expect(planBookAll(input({ sessions: sessions(1), time: "17:30", now }))[0]).toMatchObject({ time: "18:00", status: "moved" });
  });

  it("reads a visit's time in Cairo: one at 00:15 Cairo the next day does not take tonight's slot", () => {
    const late = visit("2026-12-29", null, { scheduled_at: cairoInstant("2026-12-30", "00:15") });
    expect(planBookAll(input({ sessions: sessions(1), time: "17:00", visits: [late] }))[0]).toMatchObject({ time: "17:00", status: "free" });
  });
});

describe("proposeOnDay", () => {
  it("is what غيّر asks: another day and time for one session", () => {
    const base = input();
    const row = proposeOnDay(base, sessions(1)[0], "2027-01-09", "19:00", emptyTaken());
    expect(row).toMatchObject({ day: "2027-01-09", time: "19:00", status: "free" });
    expect(proposeOnDay(base, sessions(1)[0], "2027-01-09", "21:00", emptyTaken())).toMatchObject({ time: "19:30", status: "moved" });
  });
});

describe("applyChanges", () => {
  it("places changed rows against each other too: two changed onto one slot do not share it", () => {
    const base = input({ sessions: sessions(3) });
    const planned = planBookAll(base);
    const changes = new Map([
      ["item-5", { day: "2027-01-09", time: "17:30" as const }],
      ["item-6", { day: "2027-01-09", time: "17:30" as const }],
    ]);
    const rows = applyChanges(planned, changes, base);
    expect(rows.map((row) => [row.day, row.time, row.status])).toEqual([
      ["2026-12-29", "17:30", "free"],
      ["2027-01-09", "17:30", "free"],
      ["2027-01-09", "18:00", "moved"],
    ]);
  });

  it("keeps a queue day's capacity across changed rows, and a day past the horizon is beyond", () => {
    const queue = [schedule(TUESDAY, { mode: ScheduleMode.Queue, slot_minutes: null, max_capacity: 1 })];
    const base = input({ sessions: sessions(2, 7), weekdays: new Set([TUESDAY]), schedules: queue, time: null });
    const planned = planBookAll(base);
    const both = applyChanges(planned, new Map([["item-5", { day: "2026-12-29", time: null }]]), base);
    expect(both.map((row) => row.status)).toEqual(["free", "full"]);
    const far = applyChanges(planned, new Map([["item-5", { day: "2027-07-06", time: null }]]), base);
    expect(far[1]).toMatchObject({ status: "beyond", day: null });
  });
});
