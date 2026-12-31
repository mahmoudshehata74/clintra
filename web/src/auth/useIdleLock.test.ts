import { describe, expect, it } from "vitest";
import { crossedClinicDay } from "./useIdleLock";

// docs/auth-plan.md, decision 3: the PIN is required again on the first
// foreground after a calendar-day rollover (the clinic's day, Cairo).
describe("crossedClinicDay", () => {
  it("is false within one clinic day, however long the gap", () => {
    expect(crossedClinicDay(Date.parse("2026-12-14T06:00:00Z"), Date.parse("2026-12-14T21:59:00Z"))).toBe(false);
  });

  it("is true once the clinic day has changed at 06:00, even by a minute", () => {
    // 05:59 and 06:01 Cairo time (UTC+2 in December).
    expect(crossedClinicDay(Date.parse("2026-12-15T03:59:00Z"), Date.parse("2026-12-15T04:01:00Z"))).toBe(true);
  });

  it("is false a minute across midnight: an evening clinic's day goes on until 06:00", () => {
    // 23:59 and 00:01 Cairo time.
    expect(crossedClinicDay(Date.parse("2026-12-14T21:59:00Z"), Date.parse("2026-12-14T22:01:00Z"))).toBe(false);
  });

  it("follows the clinic's midnight, not UTC's", () => {
    // 01:00 and 03:00 Cairo on the same day, either side of UTC midnight.
    expect(crossedClinicDay(Date.parse("2026-12-14T23:00:00Z"), Date.parse("2026-12-15T01:00:00Z"))).toBe(false);
  });

  it("is true across several days", () => {
    expect(crossedClinicDay(Date.parse("2026-12-10T08:00:00Z"), Date.parse("2026-12-14T08:00:00Z"))).toBe(true);
  });
});
