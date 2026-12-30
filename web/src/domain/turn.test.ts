import { describe, expect, it } from "vitest";
import cases from "../../../contract/turn-cases.json";
import { computeTurn, type TurnInput, type TurnMode, type TurnVisit } from "./turn";
import { DEFAULT_NEAR_AT } from "./turnInput";

// contract/turn-cases.json: the same table the API's TurnCalculatorTest runs.
describe("computeTurn", () => {
  it("has at least 40 shared cases", () => {
    expect(cases.cases.length).toBeGreaterThanOrEqual(40);
  });

  it.each(cases.cases.map((entry) => [entry.name, entry] as const))("%s", (_name, entry) => {
    expect(computeTurn(entry.input as TurnInput)).toEqual(entry.expected);
  });
});

/** mulberry32: a small seeded generator, so a failing day can be played again. */
function seeded(seed: number): () => number {
  let state = seed;
  return () => {
    state = (state + 0x6d2b79f5) | 0;
    let t = Math.imul(state ^ (state >>> 15), 1 | state);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

const START = Date.parse("2026-12-29T16:00:00Z");
const at = (minute: number): string => new Date(START + minute * 60_000).toISOString();

/**
 * A random day played forward a minute at a time: some patients never come, the rest arrive at random; the doctor
 * mostly calls the first one waiting and sometimes jumps to a later one (an urgent case). Returns the day at its end.
 */
function playDay(random: () => number, mode: TurnMode): { visits: TurnVisit[]; minute: number } {
  const count = 6 + Math.floor(random() * 11);
  const plan = Array.from({ length: count }, (_, index) => ({
    comes: random() < 0.7,
    arrival: Math.floor(random() * 15 * count) - 10,
    noTime: random() < 0.1,
    consult: 5 + Math.floor(random() * 15),
    index,
  }));
  const visits: TurnVisit[] = plan.map((_, index) => ({
    status: random() < 0.2 ? "confirmed" : "booked",
    position: index + 1,
    scheduled_at: mode === "slots" ? at(index * 15) : null,
    arrived_at: null,
    started_at: null,
    ended_at: null,
  }));
  const end = Math.floor(random() * 15 * count);
  let room: number | null = null;
  for (let minute = -10; minute <= end; minute++) {
    for (const entry of plan) {
      if (entry.comes && entry.arrival === minute) {
        visits[entry.index] = { ...visits[entry.index], status: "arrived", arrived_at: entry.noTime ? null : at(minute) };
      }
    }
    if (room !== null && minute >= Date.parse(visits[room].started_at!) / 60_000 - START / 60_000 + plan[room].consult) {
      visits[room] = { ...visits[room], status: "completed", ended_at: at(minute) };
      room = null;
    }
    if (room === null && minute >= 0) {
      const waiting = visits.flatMap((visit, index) => (visit.status === "arrived" ? [index] : []));
      if (waiting.length > 0) {
        room = random() < 0.2 ? waiting[Math.floor(random() * waiting.length)] : waiting[0];
        visits[room] = { ...visits[room], status: "in_room", started_at: at(minute) };
      }
    }
  }
  return { visits, minute: end };
}

function turnInput(mode: TurnMode, visits: TurnVisit[], minute: number, mine: number): TurnInput {
  return {
    mode, now: at(minute), delay_minutes: 0, session_start: at(0), history_median: 12, history_count: 20,
    visits, mine, near_at: 3, synced_at: null,
  };
}

const atHome = (visit: TurnVisit): boolean => visit.status === "booked" || visit.status === "confirmed";

describe.each(["queue", "slots"] as const)("computeTurn on random days (%s)", (mode) => {
  const days = Array.from({ length: 1000 }, (_, seed) => ({ seed, ...playDay(seeded(seed + 1), mode) }));

  it("marking a passed patient as missed never changes anybody else's count", () => {
    let passes = 0;
    const changed: string[] = [];
    for (const { seed, visits, minute } of days) {
      const turns = visits.map((_, index) => computeTurn(turnInput(mode, visits, minute, index)));
      const counts = turns.map((turn) => turn.ahead);
      visits.forEach((_, passed) => {
        if (turns[passed].state !== "passed") {
          return;
        }
        passes++;
        const marked = visits.map((other, index) => (index === passed ? { ...other, status: "no_show" } : other));
        marked.forEach((_, index) => {
          if (index === passed) {
            return;
          }
          const ahead = computeTurn(turnInput(mode, marked, minute, index)).ahead;
          if (ahead !== counts[index]) {
            changed.push(`seed ${seed}, ${passed} missed, ${index}: ${counts[index]} -> ${ahead}`);
          }
        });
      });
    }
    expect(changed).toEqual([]);
    expect(passes).toBeGreaterThan(100);
  });

  it("one call never raises the count of somebody at home by more than one", () => {
    let calls = 0;
    const raised: string[] = [];
    for (const { seed, visits, minute } of days) {
      const now = minute + 1;
      const candidates = visits.flatMap((visit, index) => (visit.status === "arrived" ? [index] : []));
      for (const called of candidates) {
        const after = visits.map((visit, index) =>
          index === called
            ? { ...visit, status: "in_room", started_at: at(now) }
            : visit.status === "in_room"
              ? { ...visit, status: "completed", ended_at: at(now) }
              : visit,
        );
        calls++;
        visits.forEach((visit, index) => {
          if (!atHome(visit)) {
            return;
          }
          const before = computeTurn(turnInput(mode, visits, now, index)).ahead;
          const later = computeTurn(turnInput(mode, after, now, index)).ahead;
          if (later - before > 1) {
            raised.push(`seed ${seed}, ${called} called, ${index}: ${before} -> ${later}`);
          }
        });
      }
    }
    expect(raised).toEqual([]);
    expect(calls).toBeGreaterThan(100);
  });

  it("someone who waited and left, marked cancelled or missed, passes nobody and un-passes nobody", () => {
    let left = 0;
    const flipped: string[] = [];
    for (const { seed, visits, minute } of days) {
      const passed = visits.map((_, index) => computeTurn(turnInput(mode, visits, minute, index)).state === "passed");
      visits.forEach((visit, leaving) => {
        if (visit.status !== "arrived" || visit.arrived_at === null) {
          return;
        }
        left++;
        const status = (seed + leaving) % 2 === 0 ? "cancelled" : "no_show";
        const after = visits.map((other, index) => (index === leaving ? { ...other, status } : other));
        after.forEach((_, index) => {
          if (index !== leaving && (computeTurn(turnInput(mode, after, minute, index)).state === "passed") !== passed[index]) {
            flipped.push(`seed ${seed}, ${leaving} ${status}, ${index} was ${passed[index] ? "" : "not "}passed`);
          }
        });
      });
    }
    expect(flipped).toEqual([]);
    expect(left).toBeGreaterThan(100);
  });
});

it("the default near setting is the contract's, as the API's is", () => {
  expect(DEFAULT_NEAR_AT).toBe(cases.default_near_at);
});
