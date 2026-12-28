import { getActiveMembershipId } from "./session";
import { identityClock } from "./identityClient";
import { requestProof } from "./proof";
import type { ClintraDatabase } from "../db/database";

/** The proofs a request to the API carries from this device: none before its key is bound. */
export type ProofHeaders = (url: string, body: Uint8Array | string, method: string) => Promise<Record<string, string>>;

/**
 * The device's proof over a request and, once someone is signed in with a
 * credential on this device, the person's (auth/proof.ts): what the server's
 * `device.proof` and `person:enforced` middleware check.
 */
export function deviceProofHeaders(db: ClintraDatabase, deviceId: string, baseUrl: string): ProofHeaders {
  return async (url, body, method) => {
    const key = await db.device_keys.get(deviceId);
    if (!key?.bound) return {};
    const membership = getActiveMembershipId();
    const person = membership ? await db.credentials.where("[device_id+membership_id]").equals([deviceId, membership]).first() : undefined;
    const time = await identityClock(baseUrl);
    const proofs: Record<string, string> = { "X-Clintra-Device-Proof": await requestProof(key.private_key, method, url, body, time) };
    if (person && !person.must_change_password) {
      proofs["X-Clintra-Person-Proof"] = await requestProof(person.private_key, method, url, body, time, person.id);
    }
    return proofs;
  };
}
