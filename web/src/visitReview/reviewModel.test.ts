import { describe, expect, it } from "vitest";
import { appendDiagnosis, reviewPanelState, reviewStrings, suggestionMarks, type ReviewPanelInput } from "./reviewModel";
import { DEMO_RESULT, nextMonthStart, type VisitReview } from "./reviewTransport";

const SETTINGS = { mode: "visible", available: true, remaining: 412, resets_on: "2027-01-01" } as const;

function input(overrides: Partial<ReviewPanelInput> = {}): ReviewPanelInput {
  return {
    settings: SETTINGS, isVisitPractitioner: true, readsClinical: true, visitOpen: true, consent: "yes", formReady: true,
    review: null, requestError: null, changedLocally: false, timedOut: false, ...overrides,
  };
}

function review(overrides: Partial<VisitReview> = {}): VisitReview {
  return {
    id: "r1", visit_id: "v1", mode: "visible", status: "done", failure: null, result: DEMO_RESULT, held_until_completed: false,
    changed: false, created_at: "2026-12-28T10:00:00Z", finished_at: "2026-12-28T10:00:05Z", marks: [], ...overrides,
  };
}

describe("reviewPanelState", () => {
  it("shows nothing while the clinic's mode is off, to anyone but the visit's doctor, or while the settings load", () => {
    expect(reviewPanelState(input({ settings: { ...SETTINGS, mode: "off" } })).kind).toBe("hidden");
    expect(reviewPanelState(input({ isVisitPractitioner: false })).kind).toBe("hidden");
    expect(reviewPanelState(input({ settings: null })).kind).toBe("hidden");
    expect(reviewPanelState(input({ requestError: { error: "review_off" } })).kind).toBe("hidden");
  });

  it("asks for complaint and first impression, then consent once per patient, then offers the review with what is left", () => {
    expect(reviewPanelState(input({ formReady: false })).kind).toBe("not_ready");
    expect(reviewPanelState(input({ consent: null })).kind).toBe("consent");
    expect(reviewPanelState(input({ consent: "no" })).kind).toBe("consent_refused");
    expect(reviewPanelState(input())).toEqual({ kind: "ready", remaining: 412 });
  });

  it("names the month's cap with the day it comes back, and a visit's own cap", () => {
    expect(reviewPanelState(input({ settings: { ...SETTINGS, remaining: 0 } }))).toEqual({ kind: "cap", resetsOn: "2027-01-01" });
    expect(reviewPanelState(input({ requestError: { error: "cap_reached", resetsOn: "2027-02-01" } }))).toEqual({ kind: "cap", resetsOn: "2027-02-01" });
    expect(reviewPanelState(input({ requestError: { error: "visit_cap_reached" } })).kind).toBe("visit_cap");
    expect(reviewStrings.cap("2027-01-01")).toBe("مراجعات الشهر خلصت. بترجع يوم 1 / 1.");
  });

  it("is offline without the server, or when the feature cannot answer, and every other refusal leaves the visit as it is", () => {
    expect(reviewPanelState(input({ settings: "offline" })).kind).toBe("offline");
    expect(reviewPanelState(input({ requestError: "offline" })).kind).toBe("offline");
    expect(reviewPanelState(input({ settings: { ...SETTINGS, available: false } })).kind).toBe("offline");
    expect(reviewPanelState(input({ requestError: { error: "review_running" } })).kind).toBe("failed");
  });

  it("runs, gives up after 90 s, shows the answer, and says when the form changed after it", () => {
    expect(reviewPanelState(input({ review: review({ status: "queued", result: null }) })).kind).toBe("running");
    expect(reviewPanelState(input({ review: review({ status: "running", result: null }), timedOut: true })).kind).toBe("timed_out");
    expect(reviewPanelState(input({ review: review({ status: "expired", result: null }) })).kind).toBe("timed_out");
    expect(reviewPanelState(input({ review: review({ status: "failed", failure: "dose", result: null }) })).kind).toBe("failed");
    const done = reviewPanelState(input({ review: review() }));
    expect(done).toMatchObject({ kind: "result", changed: false, readOnly: false });
    expect(reviewPanelState(input({ review: review({ changed: true }) }))).toMatchObject({ kind: "result", changed: true });
    expect(reviewPanelState(input({ review: review(), changedLocally: true }))).toMatchObject({ kind: "result", changed: true });
  });

  it("a cancelled review leaves the panel as before it", () => {
    expect(reviewPanelState(input({ review: review({ status: "cancelled", result: null }) }))).toEqual({ kind: "ready", remaining: 412 });
  });

  it("a silent review waits for the visit to be completed, then takes the doctor's judgement", () => {
    expect(reviewPanelState(input({ review: review({ mode: "silent", result: null, held_until_completed: true }) })).kind).toBe("silent_waiting");
    const after = reviewPanelState(input({ visitOpen: false, review: review({ mode: "silent", marks: [
      { id: "m1", item: null, mark: "neutral", marked_by: "d", marked_at: "x" }, { id: "m2", item: null, mark: "useful", marked_by: "d", marked_at: "y" },
    ] }) }));
    expect(after).toMatchObject({ kind: "silent_done", judgement: "useful", canJudge: true });
    expect(reviewPanelState(input({ visitOpen: false, isVisitPractitioner: false, review: review({ mode: "silent" }) })))
      .toMatchObject({ kind: "silent_done", canJudge: false });
  });

  it("a completed visit shows its review read-only to who reads clinical text, and nothing to the front desk", () => {
    expect(reviewPanelState(input({ visitOpen: false, review: review() }))).toMatchObject({ kind: "result", readOnly: true });
    expect(reviewPanelState(input({ visitOpen: false, readsClinical: false, review: review() })).kind).toBe("hidden");
    expect(reviewPanelState(input({ visitOpen: false, review: null })).kind).toBe("hidden");
  });
});

describe("appendDiagnosis", () => {
  it("appends the name once, after what the doctor wrote", () => {
    expect(appendDiagnosis("", "أنيميا")).toBe("أنيميا");
    expect(appendDiagnosis("أنيميا ", "قصور الغدة الدرقية")).toBe("أنيميا، قصور الغدة الدرقية");
    expect(appendDiagnosis("أنيميا، قصور الغدة الدرقية", "قصور الغدة الدرقية")).toBe("أنيميا، قصور الغدة الدرقية");
  });
});

describe("suggestionMarks and nextMonthStart", () => {
  it("keeps each suggestion's last mark", () => {
    const marks = suggestionMarks(review({ marks: [
      { id: "a", item: 0, mark: "dismissed", marked_by: "d", marked_at: "1" }, { id: "b", item: 0, mark: "added", marked_by: "d", marked_at: "2" },
      { id: "c", item: null, mark: "useful", marked_by: "d", marked_at: "3" },
    ] }));
    expect([...marks.entries()]).toEqual([[0, "added"]]);
  });

  it("is the first of next month in Cairo, across the year's end", () => {
    expect(nextMonthStart(new Date("2026-12-31T22:30:00Z"))).toBe("2027-02-01");
    expect(nextMonthStart(new Date("2026-12-31T21:30:00Z"))).toBe("2027-01-01");
    expect(nextMonthStart(new Date("2026-12-28T10:00:00Z"))).toBe("2027-01-01");
    expect(nextMonthStart(new Date("2026-03-10T10:00:00Z"))).toBe("2026-04-01");
  });
});
