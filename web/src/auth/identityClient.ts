import text from "./identityStrings";
import { getApiBaseUrl } from "../config/apiBaseUrl";
import type { ClintraDatabase } from "../db/database";
import type { DeviceRegistration, IdentityKeyPair, Membership, PersonCredential } from "../db/types";
import { requestProof } from "./proof";

export class IdentityRequestError extends Error {
  /** The server's error code (`error` in the body), when it sent one. */
  readonly code?: string;

  constructor(message: string, code?: string) {
    super(message);
    this.code = code;
  }
}

export async function generateIdentityKey(): Promise<IdentityKeyPair> {
  const keys = await crypto.subtle.generateKey({ name: "ECDSA", namedCurve: "P-256" }, false, ["sign", "verify"]);
  return { private_key: keys.privateKey, public_key: await crypto.subtle.exportKey("jwk", keys.publicKey) };
}

const clocks = new Map<string, { offset: number; sampledAt: number }>();

export async function identityClock(baseUrl: string): Promise<number> {
  const start = Date.now();
  const cached = clocks.get(baseUrl);
  if (cached && start >= cached.sampledAt && start - cached.sampledAt < 60_000) {
    return start + cached.offset;
  }

  try {
    const requestStartedAt = performance.now();
    const response = await fetch(`${baseUrl}/health`, { cache: "no-store" });
    if (response.ok) {
      const { time } = await response.json() as { time: string };
      const received = Date.now();
      // The device's wall clock can change while this request is in flight.
      const serverAtReceipt = Date.parse(time) + Math.round((performance.now() - requestStartedAt) / 2);
      const offset = serverAtReceipt - received;
      if (Number.isFinite(offset)) {
        clocks.set(baseUrl, { offset, sampledAt: received });
        return serverAtReceipt;
      }
    }
  } catch {
    // A temporary loss of the health endpoint can reuse the last offset.
  }
  return Date.now() + (cached?.offset ?? 0);
}

async function identityRequest<T>(
  device: DeviceRegistration, deviceKey: CryptoKey, path: string, payload: Record<string, unknown> | undefined,
  person?: PersonCredential, method = "POST",
): Promise<T> {
  const baseUrl = getApiBaseUrl();
  const url = `${baseUrl}${path}`;
  const body = payload === undefined ? undefined : JSON.stringify(payload);
  const time = await identityClock(baseUrl);
  const headers = new Headers({
    Accept: "application/json", Authorization: `Bearer ${device.token}`,
    "X-Clintra-Device-Proof": await requestProof(deviceKey, method, url, body ?? "", time),
  });
  if (body !== undefined) headers.set("Content-Type", "application/json");
  if (person) {
    headers.set("X-Clintra-Person-Proof", await requestProof(person.private_key, method, url, body ?? "", time, person.id));
  }
  const response = await fetch(url, { method, body, headers });
  if (!response.ok) {
    const data = await response.json().catch(() => null) as { message?: string; error?: string } | null;
    throw new IdentityRequestError(data?.message ?? text.requestFailed, data?.error);
  }
  return response.json();
}

interface Login extends Pick<Membership, "role" | "display_name" | "pin_hash" | "pin_salt" | "username" | "permissions" | "rev"> {
  membership_id: string;
  must_change_password: boolean;
}

/** This device's key, made once and kept (db.device_keys); registration makes it before the device exists. */
export async function deviceKeyFor(db: ClintraDatabase, deviceId: string) {
  let deviceKey = await db.device_keys.get(deviceId);
  if (!deviceKey) {
    const generated = { device_id: deviceId, ...await generateIdentityKey() };
    deviceKey = await db.transaction("rw", db.device_keys, async () => {
      const existing = await db.device_keys.get(deviceId);
      if (existing) return existing;
      await db.device_keys.add(generated);
      return generated;
    });
  }
  return deviceKey;
}

function identityDeviceKey(db: ClintraDatabase, device: DeviceRegistration) {
  return deviceKeyFor(db, device.id);
}

export async function signIn(db: ClintraDatabase, device: DeviceRegistration, username: string, password: string): Promise<PersonCredential> {
  const deviceKey = await identityDeviceKey(db, device);
  const keys = await generateIdentityKey();
  const id = crypto.randomUUID();
  const result = await identityRequest<Login>(device, deviceKey.private_key, "/auth/login", {
    username, password, credential_id: id, credential_public_key: keys.public_key,
    device_public_key: deviceKey.bound ? null : deviceKey.public_key,
  });
  const credential: PersonCredential = {
    id, ...keys, device_id: device.id, membership_id: result.membership_id, must_change_password: result.must_change_password,
  };
  await db.transaction("rw", db.device_keys, db.credentials, db.memberships, async () => {
    await db.device_keys.update(device.id, { bound: true });
    const prior = db.credentials.where("[device_id+membership_id]").equals([device.id, result.membership_id]);
    const previousPin = await prior.first();
    if (result.pin_hash && result.pin_salt) {
      credential.pin_hash = result.pin_hash;
      credential.pin_salt = result.pin_salt;
    } else if (previousPin?.pin_hash && previousPin.pin_salt) {
      credential.pin_hash = previousPin.pin_hash;
      credential.pin_salt = previousPin.pin_salt;
    }
    await prior.delete();
    await db.credentials.add(credential);
    await db.memberships.update(result.membership_id, {
      role: result.role, display_name: result.display_name,
      ...(device.identity_enforced_at
        ? { pin_hash: "", pin_salt: null, username: result.username, permissions: result.permissions }
        : { pin_hash: result.pin_hash, pin_salt: result.pin_salt }),
    });
  });
  return credential;
}

/** The owner's account as POST /api/auth/owner-setup answers it (auth_set_first_owner_account). */
export interface OwnerSetupInput {
  username: string;
  password: string;
  /** The PIN as auth/pinHash.ts hashes it; the PIN itself never leaves the device. */
  pinHash: string;
  pinSalt: string;
}

/**
 * Creates the owner's account from an enforced clinic's first device:
 * username, password, PIN and this device's person credential at once. On
 * success the credential (with the PIN, which stays on this device) and the
 * owner's account fields are stored, and the device no longer waits for
 * setup. Every refusal throws IdentityRequestError with the server's message.
 */
export async function setupOwnerAccount(
  db: ClintraDatabase, device: DeviceRegistration, input: OwnerSetupInput,
): Promise<{ credential: PersonCredential; username: string }> {
  const deviceKey = await identityDeviceKey(db, device);
  if (!deviceKey.bound) throw new IdentityRequestError(text.signInFirst);
  const keys = await generateIdentityKey();
  const id = crypto.randomUUID();
  const { pinHash, pinSalt } = input;
  let result: Login;
  try {
    result = await identityRequest<Login>(device, deviceKey.private_key, "/auth/owner-setup", {
      username: input.username, password: input.password, pin_hash: pinHash, pin_salt: pinSalt,
      credential_id: id, credential_public_key: keys.public_key,
    });
  } catch (problem) {
    // The server takes setup only from the device that used the clinic's
    // earliest device code; this one waits for it (or recovers) instead.
    if (problem instanceof IdentityRequestError && problem.code === "owner_setup_unavailable") {
      await db.device.update(device.id, { owner_setup: "first_device" });
    }
    throw problem;
  }
  const credential: PersonCredential = {
    id, ...keys, device_id: device.id, membership_id: result.membership_id,
    must_change_password: false, pin_hash: pinHash, pin_salt: pinSalt,
  };
  await db.transaction("rw", db.credentials, db.memberships, db.device, async () => {
    await db.credentials.where("[device_id+membership_id]").equals([device.id, result.membership_id]).delete();
    await db.credentials.add(credential);
    await db.memberships.update(result.membership_id, {
      role: result.role, display_name: result.display_name, username: result.username,
      permissions: result.permissions, pin_hash: "", pin_salt: null, rev: result.rev,
    });
    await db.device.update(device.id, { owner_setup: undefined });
  });
  return { credential, username: result.username ?? input.username };
}

export async function recoverOwner(db: ClintraDatabase, device: DeviceRegistration, input: {
  phone: string; code: string; username: string; password: string;
}): Promise<PersonCredential> {
  const key = await identityDeviceKey(db, device);
  await identityRequest(device, key.private_key, "/auth/owner-recovery", input);
  if (device.membership_id) {
    await db.credentials.where("[device_id+membership_id]").equals([device.id, device.membership_id]).delete();
  }
  return signIn(db, device, input.username, input.password);
}

export async function requestStaffIdentity<T>(
  db: ClintraDatabase, actorId: string, method: string, path: string, payload?: Record<string, unknown>,
): Promise<T> {
  const device = (await db.device.toArray()).find((row) => row.token);
  if (!device) throw new IdentityRequestError(text.signInFirst);
  const [key, person] = await Promise.all([
    db.device_keys.get(device.id), db.credentials.where("[device_id+membership_id]").equals([device.id, actorId]).first(),
  ]);
  if (!key || !person || person.must_change_password) throw new IdentityRequestError(text.signInFirst);
  return identityRequest<T>(device, key.private_key, path, payload, person, method);
}

export async function changeOwnPassword(
  db: ClintraDatabase, device: DeviceRegistration, credential: PersonCredential, currentPassword: string, newPassword: string,
): Promise<void> {
  const deviceKey = await db.device_keys.get(device.id);
  if (!deviceKey || credential.device_id !== device.id) throw new IdentityRequestError(text.signInFirst);
  await identityRequest(device, deviceKey.private_key, "/auth/password", {
    current_password: currentPassword, password: newPassword,
  }, credential);
  await db.credentials.update(credential.id, { must_change_password: false });
}
