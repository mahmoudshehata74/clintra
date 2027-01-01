import { afterEach, describe, expect, it, vi } from "vitest";
import { identityClock } from "./identityClient";

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe("identityClock", () => {
  it.each([170, -170])("keeps the server time when the wall clock moves by %i minutes during a health request", async (minutes) => {
    const serverTime = Date.parse("2027-01-01T14:00:00Z");
    let wallTime = serverTime;
    let monotonicTime = 0;
    vi.spyOn(Date, "now").mockImplementation(() => wallTime);
    vi.spyOn(performance, "now").mockImplementation(() => monotonicTime);
    const fetchHealth = vi.fn(async () => {
      wallTime += minutes * 60_000 + 20;
      monotonicTime += 20;
      return Response.json({ time: new Date(serverTime + 10).toISOString() });
    });
    vi.stubGlobal("fetch", fetchHealth);

    const url = `https://clinic-${minutes}.example/api`;
    expect(await identityClock(url)).toBe(serverTime + 20);
    wallTime += 1_000;
    monotonicTime += 1_000;
    expect(await identityClock(url)).toBe(serverTime + 1_020);
    expect(fetchHealth).toHaveBeenCalledTimes(1);
  });
});
