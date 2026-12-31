import { describe, expect, it } from "vitest";
import type { Piastres } from "./money";
import { buildPrevisitSummary, type PrevisitInput } from "./previsitSummary";
import { EMPTY_VITALS, type VisitVitals } from "./vitals";

const vitals = (values: Partial<VisitVitals>): VisitVitals => ({ ...EMPTY_VITALS, ...values });

function input(overrides: Partial<PrevisitInput> = {}): PrevisitInput {
  return {
    today: "2026-12-28",
    earlier: [{ day: "2026-08-24", endedAt: "2026-08-24T08:30:00.000Z", vitals: vitals({ weight: 68, systolic: 120, diastolic: 80 }) }],
    current: vitals({}),
    attachments: [],
    ranOut: [],
    followUp: null,
    plan: null,
    owed: 0 as Piastres,
    ...overrides,
  };
}

const values = (summary: ReturnType<typeof buildPrevisitSummary>) => summary?.lines.map((line) => `${line.label} ${line.value}`);

describe("buildPrevisitSummary", () => {
  it("shows nothing on a first visit", () => {
    expect(buildPrevisitSummary(input({ earlier: [] }))).toBeNull();
  });

  it("heads the lines with the last completed visit's day, and has none when nothing changed", () => {
    const summary = buildPrevisitSummary(input());
    expect(summary).toEqual({ heading: "اللي اتغيّر من آخر زيارة (24 / 8)", lines: [] });
  });

  it("reads a weight change of 2 kg or 3 %, against the last visit that has a weight", () => {
    expect(values(buildPrevisitSummary(input({ current: vitals({ weight: 74 }) })))).toEqual(["الوزن زاد 6 كيلو 68 ← 74"]);
    expect(values(buildPrevisitSummary(input({ current: vitals({ weight: 66.5 }) })))).toEqual([]);
    expect(values(buildPrevisitSummary(input({ current: vitals({ weight: 66 }) })))).toEqual(["الوزن نقص 2 كيلو 68 ← 66"]);
    // 3 % of a child's 20 kg is 0.6 kg.
    const child = input({ earlier: [{ day: "2026-12-01", endedAt: null, vitals: vitals({ weight: 20 }) }], current: vitals({ weight: 20.6 }) });
    expect(values(buildPrevisitSummary(child))).toEqual(["الوزن زاد 0.6 كيلو 20 ← 20.6"]);
    // Exactly 3 % counts.
    const exact = input({ earlier: [{ day: "2026-12-01", endedAt: null, vitals: vitals({ weight: 60 }) }], current: vitals({ weight: 61.8 }) });
    expect(values(buildPrevisitSummary(exact))).toEqual(["الوزن زاد 1.8 كيلو 60 ← 61.8"]);
    // A later visit with no weight does not hide the earlier one.
    const gap = input({ earlier: [...input().earlier, { day: "2026-10-01", endedAt: null, vitals: vitals({}) }], current: vitals({ weight: 74 }) });
    expect(buildPrevisitSummary(gap)?.heading).toBe("اللي اتغيّر من آخر زيارة (1 / 10)");
    expect(values(buildPrevisitSummary(gap))).toEqual(["الوزن زاد 6 كيلو 68 ← 74"]);
  });

  it("reads a pressure change of 15 either way", () => {
    expect(values(buildPrevisitSummary(input({ current: vitals({ systolic: 135, diastolic: 80 }) })))).toEqual(["الضغط زاد 120/80 ← 135/80"]);
    expect(values(buildPrevisitSummary(input({ current: vitals({ systolic: 106, diastolic: 65 }) })))).toEqual(["الضغط قل 120/80 ← 106/65"]);
    expect(values(buildPrevisitSummary(input({ current: vitals({ systolic: 134, diastolic: 94 }) })))).toEqual([]);
    expect(values(buildPrevisitSummary(input({ current: vitals({ systolic: 140, diastolic: 60 }) })))).toEqual(["الضغط اتغيّر 120/80 ← 140/60"]);
  });

  it("counts an attachment added at 06:00 Cairo the day after a visit with no end time as new (clinic day, not UTC)", () => {
    const summary = buildPrevisitSummary(input({
      earlier: [{ day: "2026-12-20", endedAt: null, vitals: vitals({}) }],
      // 04:00 UTC on the 21st is 06:00 on the 21st in Cairo: the next clinic day.
      attachments: [{ id: "late", title: "تحليل", takenOn: "2026-12-21", createdAt: "2026-12-21T04:00:00.000Z" }],
    }));
    expect(summary?.lines.map((line) => line.kind)).toEqual(["attachment"]);
  });

  it("does not count one added at 01:00 Cairo after an evening visit with no end time: still the visit's clinic day", () => {
    const summary = buildPrevisitSummary(input({
      earlier: [{ day: "2026-12-20", endedAt: null, vitals: vitals({}) }],
      // 23:00 UTC on the 20th is 01:00 on the 21st in Cairo, before the clinic day ends at 06:00.
      attachments: [{ id: "late", title: "تحليل", takenOn: "2026-12-21", createdAt: "2026-12-20T23:00:00.000Z" }],
    }));
    expect(summary?.lines.map((line) => line.kind) ?? []).not.toContain("attachment");
  });

  it("lists attachments added after the last visit ended, by Cairo time", () => {
    const summary = buildPrevisitSummary(input({
      attachments: [
        { id: "a1", title: "صورة تحليل", takenOn: "2026-12-20", createdAt: "2026-12-20T09:00:00.000Z" },
        // Before the visit ended: not new.
        { id: "a0", title: "قديمة", takenOn: "2026-08-24", createdAt: "2026-08-24T08:00:00.000Z" },
      ],
    }));
    expect(summary?.lines).toEqual([{ kind: "attachment", label: "مرفق جديد:", value: "صورة تحليل 20 / 12", attachmentId: "a1" }]);
  });

  it("says how long ago a drug ran out, across a month's end", () => {
    const summary = buildPrevisitSummary(input({ today: "2027-01-02", ranOut: [
      { name: "Amlodipine 5mg", endDay: "2026-12-30" },
      { name: "Metformin", endDay: "2027-01-01" },
      // Ran out before the last visit: the doctor saw that then.
      { name: "Amoxicillin", endDay: "2025-02-01" },
    ] }));
    expect(values(summary)).toEqual(["دوا خلص: Amlodipine 5mg من 3 أيام", "دوا خلص: Metformin من يوم"]);
    // In another year than the last visit's, the day shows its year.
    expect(summary?.heading).toBe("اللي اتغيّر من آخر زيارة (24 / 8 / 2026)");
  });

  it("names a follow-up that was due, the plan's session and what is owed", () => {
    const summary = buildPrevisitSummary(input({ followUp: { dueDate: "2026-11-24" }, plan: "جلسة 4 من 6", owed: 150000 as Piastres,
      formatOwed: (owed) => `${(owed / 100).toLocaleString("en-US")} ج.م` }));
    expect(values(summary)).toEqual(["المتابعة: كانت المفروض 24 / 11", "الخطة: جلسة 4 من 6", "متبقي: 1,500 ج.م"]);
    expect(values(buildPrevisitSummary(input({ followUp: { dueDate: "2026-12-28" } })))).toEqual(["المتابعة: النهارده"]);
    // Not due yet: nothing.
    expect(values(buildPrevisitSummary(input({ followUp: { dueDate: "2027-01-10" } })))).toEqual([]);
  });
});
