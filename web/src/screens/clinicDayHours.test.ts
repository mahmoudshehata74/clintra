import { afterEach, describe, expect, it, vi } from "vitest";
import { crossedClinicDay } from "../auth/useIdleLock";
import { computeExpectedCashTotal } from "../db/cashClose";
import { InvoiceStatus, type Invoice, type Schedule, type Visit } from "../db/types";
import { emptyTaken, proposeOnDay, type PlannerSession } from "../domain/bookAllPlanner";
import type { Piastres } from "../domain/money";
import { isOutsideWorkingHours } from "../domain/scheduleExceptions";
import { ScheduleMode } from "../domain/scheduleMode";
import { clinicDay, clinicInstant, clockTimeInCairo } from "../domain/time";
import { VisitSource } from "../domain/visitSource";
import { VisitStatus } from "../domain/visitStatus";
import { findNextSlotAtOrAfter } from "./day/bookingAvailability";
import { computeGridRows } from "./day/dayGrid";
import { computeEmptySlots } from "./day/emptySlots";
import { computePastDueVisits } from "./day/pastDueVisits";
import { lastFinishedWeek } from "./reports/weeklyReportModel";

/**
 * START-5: an evening clinic on Thursday 31 December 2026, 20:00 to 01:00, seen with the clock pinned at 23:50 that
 * evening, 00:30 the next morning and 06:00, when the next clinic day starts. Cairo is UTC+2 in December.
 */
const EVENING = "2026-12-31";
const AT = { "23:50": "2026-12-31T21:50:00.000Z", "00:30": "2026-12-31T22:30:00.000Z", "06:00": "2027-01-01T04:00:00.000Z" } as const;
type Moment = keyof typeof AT;
const DAY_AT: Record<Moment, string> = { "23:50": EVENING, "00:30": EVENING, "06:00": "2027-01-01" };

const schedule: Schedule = {
  id: "schedule-thursday",
  practitioner_id: "practitioner-1",
  location_id: "location-1",
  weekday: 4,
  start_time: "20:00",
  end_time: "01:00",
  mode: ScheduleMode.Slots,
  slot_minutes: 30,
  max_capacity: null,
  resource_count: 1,
  rev: 1,
};

function visit(id: string, time: string | null, overrides: Partial<Visit> = {}): Visit {
  return {
    id,
    org_id: "org-1",
    location_id: "location-1",
    practitioner_id: "practitioner-1",
    patient_id: `patient-${id}`,
    service_id: null,
    care_plan_item_id: null,
    visit_date: EVENING,
    position: 1,
    scheduled_at: time === null ? null : clinicInstant(EVENING, time),
    status: VisitStatus.Booked,
    is_overbooked: false,
    source: VisitSource.Phone,
    arrived_at: null,
    started_at: null,
    ended_at: null,
    cancel_reason: null,
    rescheduled_from: null,
    created_by: "membership-1",
    created_at: "2026-12-30T10:00:00.000Z",
    note: null,
    rev: 1,
    ...overrides,
  };
}

function invoice(id: string, issuedAt: string, paid: number): Invoice {
  return {
    id, org_id: "org-1", location_id: "location-1", number: 1, issued_year: 2026, series: 1, patient_id: "patient-1",
    practitioner_id: "practitioner-1", visit_id: null, total: paid as Piastres, paid: paid as Piastres, status: InvoiceStatus.Paid,
    issued_at: issuedAt, rev: 1,
  };
}

afterEach(() => {
  vi.useRealTimers();
});

describe.each(Object.keys(AT) as Moment[])("with the clock at %s", (moment) => {
  const now = new Date(AT[moment]);
  const today = DAY_AT[moment];

  it("the day screen's today, the bar's date and the weekly report's today are the clinic day", () => {
    vi.useFakeTimers({ now, toFake: ["Date"] });
    expect(clinicDay()).toBe(today);
    // The weekly report's last finished week and the dashboard's month follow it.
    expect(lastFinishedWeek(clinicDay())).toEqual(lastFinishedWeek(today));
  });

  it("the idle lock keeps the evening's session until 06:00", () => {
    const evening = Date.parse(AT["23:50"]);
    expect(crossedClinicDay(evening, now.getTime())).toBe(moment === "06:00");
  });

  it("the evening's grid lists 00:00 and 00:30 after 23:30, a visit at 00:30 in its slot, and 01:30 outside after them", () => {
    const rows = computeGridRows(schedule, [visit("late", "00:30"), visit("outside", "01:30", { position: 2 })]);
    expect(rows.map((row) => row.time)).toEqual([
      "20:00", "20:30", "21:00", "21:30", "22:00", "22:30", "23:00", "23:30", "00:00", "00:30", "01:30",
    ]);
    expect(rows.find((row) => row.time === "00:30")?.visit?.id).toBe("late");
    expect(rows.at(-1)).toMatchObject({ time: "01:30", isOutsideHours: true });
    expect(isOutsideWorkingHours(visit("late", "00:30"), schedule)).toBe(false);
  });

  it("a walk-in on the evening takes the next free slot after now, past midnight too", () => {
    const empty = computeEmptySlots(schedule, [visit("late", "00:30")]);
    const next = findNextSlotAtOrAfter(empty, clockTimeInCairo(now.toISOString()));
    // At 00:30 its own slot is taken and nothing is left; at 06:00 a new day starts, and with the same hours its
    // walk-in goes to 20:00, not to a slot of the night before.
    expect(next).toBe({ "23:50": "00:00", "00:30": null, "06:00": "20:00" }[moment]);
  });

  it("the day close counts a payment at 00:30 with the evening, and one at 06:00 with the next day", () => {
    const invoices = [invoice("evening", AT["23:50"], 10000), invoice("late", AT["00:30"], 20000), invoice("morning", AT["06:00"], 40000)];
    expect(computeExpectedCashTotal(invoices, "location-1", today)).toBe(today === EVENING ? 30000 : 40000);
  });

  it("a queue visit of the evening is not past due before the session ends at 01:00, and is once the day has passed", () => {
    const queue = { ...schedule, mode: ScheduleMode.Queue, slot_minutes: null, max_capacity: 20 };
    const due = computePastDueVisits([visit("queued", null)], [queue], EVENING, now);
    expect(due.map((row) => row.id)).toEqual(moment === "06:00" ? ["queued"] : []);
  });

  it("booking all sessions offers the evening's 00:30 until it has begun, and nothing of it is past the next morning", () => {
    const session: PlannerSession = { itemId: "item-1", sequence: 1, serviceId: "service-1", minGapDays: 0 };
    const proposal = proposeOnDay(
      { practitionerId: "practitioner-1", locationId: "location-1", schedules: [schedule], exceptions: [], visits: [],
        now: { day: today, time: clockTimeInCairo(now.toISOString()) } },
      session,
      EVENING,
      "00:30",
      emptyTaken(),
    );
    // At 23:50 the 00:30 slot is still to come; at 00:30 it has begun and none is left after it; at 06:00 "now" is
    // another day than the evening's, so its slots are not checked against now's time.
    expect([proposal.status, proposal.time]).toEqual(
      { "23:50": ["free", "00:30"], "00:30": ["full", null], "06:00": ["free", "00:30"] }[moment],
    );
  });
});
