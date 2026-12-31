import { describe, expect, it } from "vitest";
import cases from "../../../contract/clinic-day-cases.json";
import { afterMidnightText } from "./displayDate";
import {
  CLINIC_DAY_ENDS_AT,
  calendarDayInCairo,
  clinicDay,
  clinicInstant,
  compareClinicTimes,
  sessionMinutes,
  sessionsOverlap,
} from "./time";

// contract/clinic-day-cases.json: the same table the API's ClinicDayTest runs.
describe("the clinic day", () => {
  it("ends at the contract's hour", () => {
    expect(CLINIC_DAY_ENDS_AT).toBe(cases.day_ends_at);
  });

  it.each(cases.day_of.map((entry) => [entry.name, entry] as const))("%s", (_name, entry) => {
    expect(clinicDay(entry.instant)).toBe(entry.clinic_day);
    expect(clinicDay(new Date(entry.instant))).toBe(entry.clinic_day);
    expect(calendarDayInCairo(new Date(entry.instant))).toBe(entry.calendar_day);
  });

  it.each(cases.instant_of.map((entry) => [entry.name, entry] as const))("instant: %s", (_name, entry) => {
    expect(clinicInstant(entry.day, entry.time)).toBe(entry.instant);
    // Every time of a clinic day lands back on that clinic day.
    expect(clinicDay(clinicInstant(entry.day, entry.time))).toBe(entry.day);
  });

  it.each(cases.sessions.map((entry) => [entry.name, entry] as const))("session: %s", (_name, entry) => {
    const span = sessionMinutes(entry.start, entry.end);
    if (entry.valid) {
      expect(span).toEqual({ start: entry.start_minute, end: entry.end_minute });
    } else {
      expect(span).toBeNull();
    }
  });

  it.each(cases.overlaps.map((entry) => [entry.name, entry] as const))("overlap: %s", (_name, entry) => {
    const [a, b] = [entry.a, entry.b].map(([start, end]) => ({ start_time: start, end_time: end }));
    expect(sessionsOverlap(a, b)).toBe(entry.overlap);
    expect(sessionsOverlap(b, a)).toBe(entry.overlap);
  });

  it.each(cases.words.map((entry) => [entry.name, entry] as const))("words: %s", (_name, entry) => {
    expect(afterMidnightText(entry.instant)).toBe(entry.text);
  });

  it("lists 00:30 after 23:30 and 06:00 first", () => {
    expect(["00:30", "23:30", "06:00", "05:59", "12:00"].sort(compareClinicTimes)).toEqual([
      "06:00",
      "12:00",
      "23:30",
      "00:30",
      "05:59",
    ]);
  });
});

/** mulberry32: a small seeded generator, so a failing seed can be played again. */
function seeded(seed: number): () => number {
  let state = seed;
  return () => {
    state = (state + 0x6d2b79f5) | 0;
    let t = Math.imul(state ^ (state >>> 15), 1 | state);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

describe("every instant falls in exactly one clinic day", () => {
  it("over random days: each clinic day is the span from its 06:00 to the next day's 06:00, and days add up to their month", () => {
    const random = seeded(20261231);
    const failures: string[] = [];
    const from = Date.parse("2025-12-01T00:00:00Z");
    const to = Date.parse("2028-01-01T00:00:00Z");
    const byMonth = new Map<string, number>();
    const days = new Map<string, number>();
    for (let index = 0; index < 20_000; index += 1) {
      const instant = new Date(from + Math.floor(random() * (to - from)));
      const iso = instant.toISOString();
      const day = clinicDay(iso);
      const start = Date.parse(clinicInstant(day, "06:00"));
      const next = Date.parse(clinicInstant(addOne(day), "06:00"));
      // In exactly one: inside its own day's span, and outside the days on either side.
      if (!(start <= instant.getTime() && instant.getTime() < next)) failures.push(`${iso} not inside ${day}`);
      const amount = 1 + Math.floor(random() * 500);
      byMonth.set(day.slice(0, 7), (byMonth.get(day.slice(0, 7)) ?? 0) + amount);
      days.set(day, (days.get(day) ?? 0) + amount);
    }
    for (const [month, total] of byMonth) {
      const sum = [...days].filter(([day]) => day.startsWith(month)).reduce((acc, [, amount]) => acc + amount, 0);
      if (sum !== total) failures.push(`${month}: days ${sum} ≠ month ${total}`);
    }
    expect(failures).toEqual([]);
  });

  it("a day's span is 24 hours, or 23 and 25 on the clock-change days", () => {
    const lengths = new Set<number>();
    for (let day = "2026-01-01"; day < "2027-01-01"; day = addOne(day)) {
      lengths.add((Date.parse(clinicInstant(addOne(day), "06:00")) - Date.parse(clinicInstant(day, "06:00"))) / 3_600_000);
    }
    expect([...lengths].sort()).toEqual([23, 24, 25]);
  });
});

function addOne(day: string): string {
  const [year, month, date] = day.split("-").map(Number);
  return new Date(Date.UTC(year, month - 1, date + 1)).toISOString().slice(0, 10);
}
