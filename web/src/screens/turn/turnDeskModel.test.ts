import { describe, expect, it } from "vitest";
import type { Visit } from "../../db/types";
import type { TurnContext } from "../../domain/turnInput";
import { VisitSource } from "../../domain/visitSource";
import { VisitStatus } from "../../domain/visitStatus";
import { buildLateList, buildNearList, lateStepReachedAt, type TurnDeskSources } from "./turnDeskModel";

// 19:00 in Cairo (UTC+2): the doctor started at 18:00; consultations take 15 minutes.
const NOW = new Date("2026-12-29T17:00:00.000Z");
const at = (hm: string) => `2026-12-29T${hm}:00.000Z`;

function visit(id: string, position: number, status: Visit["status"], overrides: Partial<Visit> = {}): Visit {
  return {
    id, org_id: "org", location_id: "loc", practitioner_id: "doc", patient_id: `p-${id}`, service_id: null, care_plan_item_id: null,
    visit_date: "2026-12-29", position, scheduled_at: null, status, is_overbooked: false, source: VisitSource.Phone,
    arrived_at: null, started_at: null, ended_at: null, cancel_reason: null, rescheduled_from: null, created_by: "m",
    created_at: at("08:00"), note: null, rev: 1, ...overrides,
  };
}

const context: TurnContext = { mode: "queue", delayMinutes: 0, sessionStart: at("16:00"), history: { median: 15, count: 20 }, nearAt: 3 };
const day = [
  visit("a", 1, VisitStatus.Completed, { started_at: at("16:00"), ended_at: at("16:15") }),
  visit("b", 2, VisitStatus.InRoom, { started_at: at("16:55") }),
  visit("c", 3, VisitStatus.Booked),
  visit("d", 4, VisitStatus.Arrived),
  visit("e", 5, VisitStatus.Booked),
  visit("f", 6, VisitStatus.Cancelled),
  visit("g", 7, VisitStatus.Booked),
];

function sources(overrides: Partial<TurnDeskSources> = {}): TurnDeskSources {
  return {
    dayVisits: day, context, now: NOW,
    patientsById: new Map([
      ["p-c", { full_name: "هدى إبراهيم", phone: "+201001234567", gender: "female" }],
      ["p-e", { full_name: "محمود سيد", phone: "+201001234568", gender: "male" }],
      ["p-g", { full_name: "سلمى حسن", phone: null, gender: "female" }],
    ]),
    responseByVisitId: new Map([["c", "on_way" as const]]),
    sentByVisitId: new Map([["c", { turn_near: at("16:41") }]]),
    ...overrides,
  };
}

describe("buildNearList", () => {
  it("lists those not arrived whose turn is near, nearest first, with the time, on the way and sent", () => {
    expect(buildNearList(sources()).map((row) => [row.visit.id, row.turn.ahead, row.turn.state])).toEqual([["c", 1, "next"], ["e", 3, "near"]]);
    // A cancelled visit holds no place: g has four ahead, near at a setting of 4.
    const rows = buildNearList(sources({ context: { ...context, nearAt: 4 } }));
    expect(rows.map((row) => [row.visit.id, row.turn.ahead, row.turn.state])).toEqual([["c", 1, "next"], ["e", 3, "near"], ["g", 4, "near"]]);
    expect(rows[0]).toMatchObject({ name: "هدى إبراهيم", female: true, hasPhone: true, onWay: true, sentAt: at("16:41"), from: "19:10", to: "19:10" });
    expect(rows[2]).toMatchObject({ hasPhone: false, onWay: false, sentAt: null });
  });

  it("leaves out the arrived, the farther than the setting, and a turn passed; at most 5", () => {
    expect(buildNearList(sources({ context: { ...context, nearAt: 1 } })).map((row) => row.visit.id)).toEqual(["c"]);
    const passed = [...day.slice(0, 2), visit("c", 3, VisitStatus.Booked), visit("x", 8, VisitStatus.InRoom, { started_at: at("16:58") })];
    expect(buildNearList(sources({ dayVisits: passed })).map((row) => row.visit.id)).toEqual([]);
    const many = [visit("done", 1, VisitStatus.Completed, { started_at: at("16:00"), ended_at: at("16:15") }),
      ...Array.from({ length: 8 }, (_, i) => visit(`m${i}`, i + 2, VisitStatus.Booked))];
    expect(buildNearList(sources({ dayVisits: many, context: { ...context, nearAt: 4 } }))).toHaveLength(5);
    // Before the doctor starts nobody is close yet.
    expect(buildNearList(sources({ dayVisits: many.slice(1), context: { ...context, sessionStart: at("18:00"), nearAt: 4 } }))).toEqual([]);
  });
});

describe("buildLateList", () => {
  const late = { ...context, delayMinutes: 40, sessionStart: at("18:00") };
  const notStarted = [visit("c", 1, VisitStatus.Booked), visit("d", 2, VisitStatus.Arrived), visit("e", 3, VisitStatus.Booked)];

  it("appears from a 15 minute delay, with each one not arrived, their time before and after", () => {
    expect(buildLateList(sources({ dayVisits: notStarted, context: { ...late, delayMinutes: 10 } }), null)).toEqual([]);
    const rows = buildLateList(sources({ dayVisits: notStarted, context: late, now: new Date(at("16:30")) }), null);
    expect(rows.map((row) => [row.visit.id, row.wasFrom, row.from])).toEqual([["c", "20:00", "20:40"], ["e", "20:15", "20:55"]]);
  });

  it("reads a row sent only when its message came after the delay reached its step", () => {
    const sent = new Map([["c", { doctor_late: at("16:10") }], ["e", { doctor_late: at("16:25") }]]);
    const rows = buildLateList(sources({ dayVisits: notStarted, context: late, now: new Date(at("16:30")), sentByVisitId: sent }), at("16:20"));
    expect(rows.map((row) => [row.visit.id, row.sentAt])).toEqual([["c", null], ["e", at("16:25")]]);
  });
});

describe("lateStepReachedAt", () => {
  it("is when the delay last climbed into its current 15-minute step", () => {
    const changes = [
      { at: at("15:00"), before: 0, after: 20 },
      { at: at("15:30"), before: 20, after: 35 },
      { at: at("15:40"), before: 35, after: 40 },
    ];
    expect(lateStepReachedAt(changes, 40)).toBe(at("15:30"));
    expect(lateStepReachedAt(changes.slice(0, 1), 20)).toBe(at("15:00"));
    expect(lateStepReachedAt([], 20)).toBeNull();
  });
});
