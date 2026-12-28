import type { ClintraDatabase } from "../db/database";
import { AuditAction, type AttachmentBlob } from "../db/types";
import { id } from "../domain/id";
import { resolveAttachmentTransport, type AttachmentTransport } from "./attachmentTransport";

/** A sync review line for an upload the server refused carries this before its blob id (not an op id). */
export const UPLOAD_REVIEW_PREFIX = "upload:";

/** Whether a sync review line is an upload refusal: its file is still on this device, to open. */
export function isUploadReview(review: { op_id: string }): boolean {
  return review.op_id.startsWith(UPLOAD_REVIEW_PREFIX);
}

/** Uploaded copies kept on this device: a cache, dropped oldest-used first past this. Waiting ones never count or go. */
export const UPLOADED_CACHE_BYTES = 200 * 1024 * 1024;

type Readiness = "ready" | "pending" | "refused";

/**
 * Whether an attachment's metadata row is on the server: its create op was
 * accepted (pushed, and no sync review holds it). A file waits until then,
 * since the server takes bytes only for a row it holds.
 */
async function metadataReadiness(db: ClintraDatabase, attachmentId: string): Promise<Readiness> {
  // A refused create, whether its op is still queued or was since dropped from the review ("خليها كده" / "شيلها").
  const reviews = await db.sync_review.filter((review) => review.entity === "attachments" && review.entity_id === attachmentId
    && review.action === AuditAction.Create && !isUploadReview(review)).count();
  if (reviews > 0 || !(await db.attachments.get(attachmentId))) {
    return "refused";
  }
  const ops = await db.sync_ops.filter((op) => op.entity === "attachments" && op.entity_id === attachmentId && op.action === AuditAction.Create).toArray();
  const create = ops[0];
  if (!create) {
    return "ready";
  }
  if ((await db.sync_review.where("op_id").equals(create.op_id).count()) > 0) {
    return "refused";
  }
  return create.synced_at === null ? "pending" : "ready";
}

/** Files first, then thumbnails, oldest first: a thumbnail goes up only after its file. */
function uploadOrder(a: AttachmentBlob, b: AttachmentBlob): number {
  return (a.part === b.part ? 0 : a.part === "file" ? -1 : 1) || a.used_at.localeCompare(b.used_at);
}

/**
 * Uploads what waits on this device, one file at a time
 * (docs/design-phase-2-4.md, P7). A stored one becomes a cached copy; a
 * refused one keeps its bytes, openable, and goes to the sync review with
 * the server's reason; one the server could not be reached for stays
 * waiting and the run stops until the next. Nothing waiting is ever
 * dropped. Returns how many went up.
 */
export async function uploadWaitingAttachments(db: ClintraDatabase, transport: AttachmentTransport, now: () => Date = () => new Date()): Promise<number> {
  const waiting = (await db.attachment_blobs.where("state").equals("waiting").toArray()).sort(uploadOrder);
  let uploaded = 0;
  for (const blob of waiting) {
    const readiness = await metadataReadiness(db, blob.attachment_id);
    if (readiness === "refused") {
      // The server will never hold this row: the file stays, refused and openable from the sync review.
      await refuse(db, blob, "attachment_row_refused", now().toISOString());
      continue;
    }
    if (readiness !== "ready") {
      continue;
    }
    // A thumbnail only after its file is on the server (no copy left here: uploaded and since dropped from the cache).
    const fileState = (await db.attachment_blobs.get(`${blob.attachment_id}:file`))?.state ?? "uploaded";
    if (blob.part === "thumb" && fileState !== "uploaded") {
      continue;
    }
    const result = await transport.upload(blob.attachment_id, blob.part, blob.blob);
    if (result.kind === "later") {
      break;
    }
    if (result.kind === "skipped") {
      continue;
    }
    const at = now().toISOString();
    if (result.kind === "stored") {
      await db.attachment_blobs.update(blob.id, { state: "uploaded", used_at: at });
      uploaded++;
      continue;
    }
    await refuse(db, blob, result.reason, at);
  }
  await trimUploadedCache(db);
  return uploaded;
}

/** Marks a file refused for good (never dropped, never retried) and puts it in the sync review, openable. */
async function refuse(db: ClintraDatabase, blob: AttachmentBlob, reason: string, at: string): Promise<void> {
  await db.transaction("rw", db.attachment_blobs, db.sync_review, db.attachments, async () => {
    await db.attachment_blobs.update(blob.id, { state: "refused", refusal: reason });
    const attachment = await db.attachments.get(blob.attachment_id);
    await db.sync_review.add({
      id: id(),
      // Not an op: the upload of a file, named by its blob.
      op_id: `${UPLOAD_REVIEW_PREFIX}${blob.id}`,
      entity: "attachments",
      entity_id: blob.attachment_id,
      reason,
      payload: { title: attachment?.title ?? null, part: blob.part, created_by: attachment?.created_by ?? null },
      needs_review: true,
      created_at: at,
      action: AuditAction.Create,
      base_rev: null,
    });
  });
}

/** Drops uploaded copies, least recently used first, until they fit the cache; never a waiting or refused one. */
export async function trimUploadedCache(db: ClintraDatabase, capBytes: number = UPLOADED_CACHE_BYTES): Promise<number> {
  const uploaded = (await db.attachment_blobs.where("state").equals("uploaded").toArray()).sort((a, b) => a.used_at.localeCompare(b.used_at));
  let total = uploaded.reduce((sum, blob) => sum + blob.size, 0);
  const drop: string[] = [];
  for (const blob of uploaded) {
    if (total <= capBytes) {
      break;
    }
    drop.push(blob.id);
    total -= blob.size;
  }
  await db.attachment_blobs.bulkDelete(drop);
  return drop.length;
}

/**
 * Keeps uploading while the app runs: now, every 15 seconds, and whenever
 * the connection comes back — one run at a time. Asks the browser to keep
 * this device's storage (a waiting file is the only copy). Returns a stop.
 */
export function startAttachmentUploads(db: ClintraDatabase): () => void {
  let running = false;
  let stopped = false;
  async function run() {
    if (running || stopped) {
      return;
    }
    running = true;
    try {
      await uploadWaitingAttachments(db, await resolveAttachmentTransport(db));
    } catch {
      // Tried again on the next tick: nothing is lost while it waits.
    } finally {
      running = false;
    }
  }
  void navigator.storage?.persist?.().catch(() => false);
  void run();
  const interval = setInterval(() => void run(), 15_000);
  const onOnline = () => void run();
  window.addEventListener("online", onOnline);
  return () => {
    stopped = true;
    clearInterval(interval);
    window.removeEventListener("online", onOnline);
  };
}
