import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ClintraDatabase } from "../db/database";
import type { DeviceRegistration } from "../db/types";
import { generateIdentityKey, IdentityRequestError, setupOwnerAccount, signIn } from "./identityClient";
import text from "./identityStrings";
import { generatePinSalt, hashPin, verifyPin } from "./pinHash";

let db: ClintraDatabase;
let device: DeviceRegistration;

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-owner-setup-test-${crypto.randomUUID()}`);
  device = {
    id: "device-1", org_id: "org-1", location_id: "location-1", membership_id: "owner-1", registered_at: "2026-12-20T10:00:00.000Z",
    pull_cursor: null, token: "1|token", series: 1, identity_enforced_at: "2026-12-20T10:00:00.000Z", owner_setup: "this_device",
  };
  await db.device.put(device);
  await db.memberships.put({
    id: "owner-1", user_id: "user-1", org_id: "org-1", role: "owner", location_scope: "all", practitioner_scope: "all",
    practitioner_id: null, pin_hash: null, pin_salt: null, is_active: true, rev: 1, username: null, permissions: ["reports.view"],
  } as never);
  await db.device_keys.add({ device_id: "device-1", bound: true, ...await generateIdentityKey() });
});

afterEach(async () => {
  vi.unstubAllGlobals();
  await db.delete();
});

function ownerInput(username: string) {
  const pinSalt = generatePinSalt();
  return { username, password: "a long owner password", pinHash: hashPin("2468", pinSalt), pinSalt };
}

function stubServer(answer: (body: Record<string, string>) => Response) {
  const calls: { url: string; init?: RequestInit }[] = [];
  vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
    calls.push({ url, init });
    if (url.endsWith("/health")) return new Response("{}", { status: 503 });
    return answer(JSON.parse(String(init?.body)));
  }));
  return calls;
}

describe("setupOwnerAccount", () => {
  it("sends the account with this device's proof, then keeps the credential with the PIN and the owner's account fields", async () => {
    const calls = stubServer((body) => Response.json({
      membership_id: "owner-1", role: "owner", permissions: ["reports.view", "staff.manage"], display_name: null,
      username: "dr.sami", pin_hash: body.pin_hash, pin_salt: body.pin_salt, rev: 2, must_change_password: false,
      credential_id: body.credential_id,
    }));

    const result = await setupOwnerAccount(db, device, ownerInput("Dr.Sami"));

    const request = calls.find((call) => call.url.endsWith("/auth/owner-setup"));
    const sent = JSON.parse(String(request?.init?.body));
    expect(sent).toMatchObject({ username: "Dr.Sami", password: "a long owner password" });
    expect(verifyPin("2468", sent.pin_salt, sent.pin_hash)).toBe(true);
    expect(new Headers(request?.init?.headers).get("X-Clintra-Device-Proof")).toMatch(/^v1\.\d+\.[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]{86}$/);
    expect(result.username).toBe("dr.sami");

    const credential = await db.credentials.get(sent.credential_id);
    expect(credential).toMatchObject({ membership_id: "owner-1", device_id: "device-1", must_change_password: false, pin_salt: sent.pin_salt });
    expect(verifyPin("2468", credential!.pin_salt!, credential!.pin_hash!)).toBe(true);
    expect(await db.memberships.get("owner-1")).toMatchObject({
      username: "dr.sami", permissions: ["reports.view", "staff.manage"], rev: 2, pin_hash: "", pin_salt: null,
    });
    expect(await db.device.get("device-1")).not.toHaveProperty("owner_setup");
  });

  it("a refusal shows the server's message and stores nothing", async () => {
    stubServer(() => Response.json({ error: "username_taken", message: text.usernameTaken }, { status: 409 }));

    await expect(setupOwnerAccount(db, device, ownerInput("owner")))
      .rejects.toEqual(new IdentityRequestError(text.usernameTaken, "username_taken"));

    expect(await db.credentials.count()).toBe(0);
    expect(await db.memberships.get("owner-1")).toMatchObject({ username: null, pin_hash: null });
    expect((await db.device.get("device-1"))?.owner_setup).toBe("this_device");
  });

  it("a device the server does not count as the first one moves to waiting for it", async () => {
    stubServer(() => Response.json({ error: "owner_setup_unavailable", message: text.ownerSetupUnavailable }, { status: 403 }));

    await expect(setupOwnerAccount(db, device, ownerInput("owner"))).rejects.toBeInstanceOf(IdentityRequestError);

    expect((await db.device.get("device-1"))?.owner_setup).toBe("first_device");
    expect(await db.credentials.count()).toBe(0);
  });

  it("a device whose key was never bound does not try", async () => {
    await db.device_keys.update("device-1", { bound: false });
    const calls = stubServer(() => Response.json({}));

    await expect(setupOwnerAccount(db, device, ownerInput("owner")))
      .rejects.toBeInstanceOf(IdentityRequestError);
    expect(calls.filter((call) => call.url.endsWith("/auth/owner-setup"))).toHaveLength(0);
  });
});

describe("signIn binds the device key only when registration did not", () => {
  const login = (body: Record<string, string>) => Response.json({
    membership_id: "owner-1", role: "owner", permissions: [], display_name: null, username: "owner",
    pin_hash: null, pin_salt: null, rev: 1, must_change_password: false, credential_id: body.credential_id,
  });

  it("a device registered with its key sends none at sign-in", async () => {
    const calls = stubServer(login);

    await signIn(db, device, "owner", "a long owner password");

    const sent = JSON.parse(String(calls.find((call) => call.url.endsWith("/auth/login"))?.init?.body));
    expect(sent.device_public_key).toBeNull();
  });

  it("a device registered by an older app sends its key once, then counts it bound", async () => {
    await db.device_keys.update("device-1", { bound: false });
    const calls = stubServer(login);

    await signIn(db, device, "owner", "a long owner password");

    const sent = JSON.parse(String(calls.find((call) => call.url.endsWith("/auth/login"))?.init?.body));
    expect(sent.device_public_key).toEqual((await db.device_keys.get("device-1"))?.public_key);
    expect((await db.device_keys.get("device-1"))?.bound).toBe(true);
  });
});
