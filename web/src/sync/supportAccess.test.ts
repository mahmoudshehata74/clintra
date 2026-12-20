import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { generateIdentityKey } from "../auth/identityClient";
import { clearActiveSession, setActiveMembershipId } from "../auth/session";
import { ClintraDatabase } from "../db/database";
import { endSupportSession, mintSupportCode } from "./supportAccess";

/**
 * Support codes and ending a support session are owner actions; an enforced
 * clinic runs them as the person whose key signed the request
 * (person:enforced), so the request carries the acting person's proof as
 * well as the device's.
 */
let db: ClintraDatabase;
let calls: { url: string; headers: Headers }[];

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-support-access-test-${crypto.randomUUID()}`);
  await db.device.put({
    id: "device-1", org_id: "org-1", location_id: "location-1", membership_id: "owner-1", registered_at: "2026-12-20T10:00:00.000Z",
    pull_cursor: null, token: "1|token", series: 1, identity_enforced_at: "2026-12-20T10:00:00.000Z",
  });
  await db.device_keys.add({ device_id: "device-1", bound: true, ...await generateIdentityKey() });
  calls = [];
  vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
    calls.push({ url, headers: new Headers(init?.headers) });
    return url.endsWith("/health") ? new Response("{}", { status: 503 }) : Response.json({});
  }));
});

afterEach(async () => {
  vi.unstubAllGlobals();
  clearActiveSession();
  await db.delete();
});

const sent = () => calls.find((call) => call.url.includes("/support/"))!;

describe("support requests", () => {
  it("carry the acting person's proof with the device's when the person holds a credential on this device", async () => {
    await db.credentials.add({ id: "credential-1", device_id: "device-1", membership_id: "owner-1", must_change_password: false, ...await generateIdentityKey() });
    setActiveMembershipId("owner-1");

    await mintSupportCode(db, "location-1", 1, false);

    expect(sent().headers.get("X-Clintra-Device-Proof")).toMatch(/^v1\.\d+\./);
    expect(sent().headers.get("X-Clintra-Person-Proof")).toMatch(/^v1\.credential-1\.\d+\./);

    await endSupportSession(db, "support-device");
    expect(calls.filter((call) => call.url.includes("/support/devices/")).at(-1)?.headers.get("X-Clintra-Person-Proof")).toMatch(/^v1\.credential-1\./);
  });

  it("carry only the device's proof for a person without a credential here, as on a clinic that is not enforced", async () => {
    await db.device.update("device-1", { identity_enforced_at: null });
    setActiveMembershipId("owner-1");

    await mintSupportCode(db, "location-1", 1, false);

    expect(sent().headers.get("X-Clintra-Device-Proof")).toMatch(/^v1\./);
    expect(sent().headers.has("X-Clintra-Person-Proof")).toBe(false);
  });

  it("never sign with a credential whose password must still be changed", async () => {
    await db.credentials.add({ id: "credential-1", device_id: "device-1", membership_id: "owner-1", must_change_password: true, ...await generateIdentityKey() });
    setActiveMembershipId("owner-1");

    await mintSupportCode(db, "location-1", 1, false);

    expect(sent().headers.has("X-Clintra-Person-Proof")).toBe(false);
  });
});
