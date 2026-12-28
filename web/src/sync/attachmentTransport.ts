import { getApiBaseUrl } from "../config/apiBaseUrl";
import { getActiveMembershipId } from "../auth/session";
import { identityClock } from "../auth/identityClient";
import { requestProof } from "../auth/proof";
import type { ClintraDatabase } from "../db/database";

export type AttachmentPart = "file" | "thumb";

/**
 * What an upload came to: stored (the same bytes again count as stored),
 * refused for good with the server's reason (kept for the sync review),
 * or not reached (try again later; nothing is dropped).
 */
export type UploadResult =
  | { kind: "stored" }
  | { kind: "refused"; reason: string }
  /** The server was not reached: nothing else will go either, so the run stops. */
  | { kind: "later" }
  /** The server answered but not for this file now (not found for whoever is signed in, a rate limit): the next ones still go. */
  | { kind: "skipped" };

export type DownloadResult = { kind: "found"; blob: Blob } | { kind: "denied" } | { kind: "missing" } | { kind: "later" };

/** An attachment's bytes up and down (PUT/GET /api/attachments/{id}/{file|thumb}, AttachmentFileController). */
export interface AttachmentTransport {
  upload(attachmentId: string, part: AttachmentPart, blob: Blob): Promise<UploadResult>;
  download(attachmentId: string, part: AttachmentPart): Promise<DownloadResult>;
}

type ProofHeaders = (url: string, body: Uint8Array | string, method: string) => Promise<Record<string, string>>;

/** The server's refusals an upload never recovers from; anything else waits and tries again. */
const FINAL_REFUSALS = new Set(["attachment_size", "attachment_hash", "attachment_type", "attachment_exists", "attachment_removed", "quota_exceeded"]);

export class HttpAttachmentTransport implements AttachmentTransport {
  private readonly token: string;
  private readonly baseUrl: string;
  private readonly fetchImpl: typeof fetch;
  private readonly proofs?: ProofHeaders;

  // The default calls the global fetch as a plain function (staffServer.ts says why).
  constructor(token: string, baseUrl: string = getApiBaseUrl(), fetchImpl: typeof fetch = (input, init) => fetch(input, init), proofs?: ProofHeaders) {
    this.token = token;
    this.baseUrl = baseUrl;
    this.fetchImpl = fetchImpl;
    this.proofs = proofs;
  }

  private url(attachmentId: string, part: AttachmentPart): string {
    return `${this.baseUrl}/attachments/${encodeURIComponent(attachmentId)}/${part}`;
  }

  async upload(attachmentId: string, part: AttachmentPart, blob: Blob): Promise<UploadResult> {
    const url = this.url(attachmentId, part);
    let response: Response;
    try {
      const body = new Uint8Array(await blob.arrayBuffer());
      response = await this.fetchImpl(url, {
        method: "PUT",
        body,
        headers: { Authorization: `Bearer ${this.token}`, Accept: "application/json", "Content-Type": "application/octet-stream", ...(await this.proofs?.(url, body, "PUT")) },
      });
    } catch {
      return { kind: "later" };
    }
    if (response.ok) {
      return { kind: "stored" };
    }
    // The refusal's code only: the message is shown from the device's own words.
    const error = await response.json().then((json: { error?: unknown }) => (typeof json.error === "string" ? json.error : ""), () => "");
    if (FINAL_REFUSALS.has(error)) {
      return { kind: "refused", reason: error };
    }
    return response.status >= 500 ? { kind: "later" } : { kind: "skipped" };
  }

  async download(attachmentId: string, part: AttachmentPart): Promise<DownloadResult> {
    const url = this.url(attachmentId, part);
    let response: Response;
    try {
      response = await this.fetchImpl(url, { headers: { Authorization: `Bearer ${this.token}`, ...(await this.proofs?.(url, "", "GET")) } });
    } catch {
      return { kind: "later" };
    }
    if (response.ok) {
      return { kind: "found", blob: await response.blob() };
    }
    return response.status === 403 ? { kind: "denied" } : response.status === 404 ? { kind: "missing" } : { kind: "later" };
  }
}

/**
 * The demo clinic's attachment server (no device token: ?demo=1 and the e2e
 * runs): the bytes kept in this page's memory, refused like the server
 * refuses a different file under the same id.
 */
export class MemoryAttachmentTransport implements AttachmentTransport {
  private readonly stored = new Map<string, Blob>();

  async upload(attachmentId: string, part: AttachmentPart, blob: Blob): Promise<UploadResult> {
    const key = `${attachmentId}:${part}`;
    const before = this.stored.get(key);
    if (before && before.size !== blob.size) {
      return { kind: "refused", reason: "attachment_exists" };
    }
    this.stored.set(key, blob);
    return { kind: "stored" };
  }

  async download(attachmentId: string, part: AttachmentPart): Promise<DownloadResult> {
    const blob = this.stored.get(`${attachmentId}:${part}`);
    return blob ? { kind: "found", blob } : { kind: "missing" };
  }
}

const memory = new MemoryAttachmentTransport();

/** The attachment transport for this device: the real endpoints once it holds a token, the page's memory otherwise. */
export async function resolveAttachmentTransport(db: ClintraDatabase): Promise<AttachmentTransport> {
  const device = (await db.device.toArray()).find((row) => row.token !== null);
  if (!device?.token) {
    return memory;
  }
  const baseUrl = getApiBaseUrl();
  return new HttpAttachmentTransport(device.token, baseUrl, undefined, async (url, body, method) => {
    const key = await db.device_keys.get(device.id);
    if (!key?.bound) return {};
    const membership = getActiveMembershipId();
    const person = membership ? await db.credentials.where("[device_id+membership_id]").equals([device.id, membership]).first() : undefined;
    const time = await identityClock(baseUrl);
    const proofs: Record<string, string> = { "X-Clintra-Device-Proof": await requestProof(key.private_key, method, url, body, time) };
    if (person && !person.must_change_password) {
      proofs["X-Clintra-Person-Proof"] = await requestProof(person.private_key, method, url, body, time, person.id);
    }
    return proofs;
  });
}
