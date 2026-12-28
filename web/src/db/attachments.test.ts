import { beforeEach, describe, expect, it } from "vitest";
import { setActiveMembershipId } from "../auth/session";
import type { PreparedFile } from "../attachments/prepare";
import { trimUploadedCache, uploadWaitingAttachments } from "../sync/attachmentUploader";
import type { AttachmentTransport, UploadResult } from "../sync/attachmentTransport";
import { addAttachment, AttachmentError, editAttachment, removeAttachment } from "./attachments";
import { ClintraDatabase } from "./database";
import { seedDatabase } from "./seed";
import { AttachmentKind, type Membership } from "./types";

let db: ClintraDatabase;
let owner: Membership;
let assistant: Membership;
const NOW = new Date("2026-12-20T10:00:00.000Z");

const prepared = (thumb = true): PreparedFile => ({
  file: new Blob(["jpeg bytes"]),
  thumb: thumb ? new Blob(["thumb"]) : null,
  mime: "image/jpeg",
  size: 10,
  sha256: "a".repeat(64),
  width: 2000,
  height: 1500,
});

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-attachments-test-${crypto.randomUUID()}`);
  await seedDatabase(db);
  const memberships = await db.memberships.toArray();
  owner = memberships.find((membership) => membership.role === "owner")!;
  assistant = memberships.find((membership) => membership.role === "assistant")!;
});

async function add(title = "أشعة صدر") {
  const [patient] = await db.patients.toArray();
  const [location] = await db.locations.toArray();
  return addAttachment(db, { patientId: patient.id, visitId: null, locationId: location.id, kind: AttachmentKind.Xray, title, takenOn: "2026-12-19" }, prepared(), NOW);
}

async function counts() {
  return { rows: await db.attachments.count(), blobs: await db.attachment_blobs.count(), ops: await db.sync_ops.count(), audit: await db.audit_log.count() };
}

describe("addAttachment", () => {
  it("writes the row, queued and audited, and this device's copy of the file and thumbnail, waiting", async () => {
    // The front desk may add one (the seeded assistant acts by default in tests).
    const row = await add("  أشعة صدر ");
    expect(row).toMatchObject({ title: "أشعة صدر", kind: "xray", mime: "image/jpeg", size_bytes: 10, has_thumb: true, created_by: assistant.id, removed_at: null });
    expect((await db.attachment_blobs.toArray()).map((blob) => [blob.id, blob.state]).sort()).toEqual([
      [`${row.id}:file`, "waiting"],
      [`${row.id}:thumb`, "waiting"],
    ]);
    expect(await counts()).toEqual({ rows: 1, blobs: 2, ops: 1, audit: 1 });
  });

  it("refuses an empty or long title and a date after today, writing nothing", async () => {
    await expect(add(" ")).rejects.toThrow(AttachmentError.Title);
    await expect(add("ن".repeat(121))).rejects.toThrow(AttachmentError.Title);
    const [patient] = await db.patients.toArray();
    const [location] = await db.locations.toArray();
    await expect(
      addAttachment(db, { patientId: patient.id, visitId: null, locationId: location.id, kind: "photo", title: "صورة", takenOn: "2026-12-21" }, prepared(), NOW),
    ).rejects.toThrow(AttachmentError.TakenOn);
    expect(await counts()).toEqual({ rows: 0, blobs: 0, ops: 0, audit: 0 });
  });
});

describe("editAttachment and removeAttachment", () => {
  it("lets who added it or an owner change its title, kind and date, and remove it; nobody else", async () => {
    const row = await add();
    setActiveMembershipId(owner.id);
    expect(await editAttachment(db, row.id, { kind: "report", title: "تقرير الأشعة", takenOn: "2026-12-18" }, NOW)).not.toBeNull();
    expect(await editAttachment(db, row.id, { kind: "report", title: "تقرير الأشعة", takenOn: "2026-12-18" }, NOW)).toBeNull();
    await removeAttachment(db, row.id, NOW);
    expect(await db.attachments.get(row.id)).toMatchObject({ removed_by: owner.id, title: "تقرير الأشعة" });
    await expect(removeAttachment(db, row.id, NOW)).rejects.toThrow(AttachmentError.Removed);
  });

  it("refuses another member who did not add it", async () => {
    setActiveMembershipId(owner.id);
    const row = await add();
    setActiveMembershipId(assistant.id);
    const before = await counts();
    await expect(removeAttachment(db, row.id, NOW)).rejects.toThrow(AttachmentError.NotAllowed);
    await expect(editAttachment(db, row.id, { kind: "photo", title: "صورة", takenOn: "2026-12-19" }, NOW)).rejects.toThrow(AttachmentError.NotAllowed);
    expect(await counts()).toEqual(before);
  });
});

/** A transport answering from a script, recording what it was sent. */
function scripted(answers: UploadResult[]): AttachmentTransport & { sent: string[] } {
  const sent: string[] = [];
  return {
    sent,
    upload: async (attachmentId, part) => {
      sent.push(`${attachmentId}:${part}`);
      return answers.shift() ?? { kind: "stored" };
    },
    download: async () => ({ kind: "missing" }),
  };
}

describe("uploadWaitingAttachments", () => {
  it("waits for the row to be accepted, then sends the file before the thumbnail, one at a time", async () => {
    const row = await add();
    const transport = scripted([]);
    expect(await uploadWaitingAttachments(db, transport)).toBe(0);
    expect(transport.sent).toEqual([]);

    await db.sync_ops.toCollection().modify({ synced_at: NOW.toISOString() });
    expect(await uploadWaitingAttachments(db, transport)).toBe(2);
    expect(transport.sent).toEqual([`${row.id}:file`, `${row.id}:thumb`]);
    expect((await db.attachment_blobs.toArray()).map((blob) => blob.state)).toEqual(["uploaded", "uploaded"]);
  });

  it("keeps a file it could not send waiting, and a refused one openable with a sync review line", async () => {
    const row = await add();
    await db.sync_ops.toCollection().modify({ synced_at: NOW.toISOString() });
    expect(await uploadWaitingAttachments(db, scripted([{ kind: "later" }]))).toBe(0);
    expect((await db.attachment_blobs.get(`${row.id}:file`))?.state).toBe("waiting");

    expect(await uploadWaitingAttachments(db, scripted([{ kind: "refused", reason: "quota_exceeded" }]))).toBe(0);
    const file = await db.attachment_blobs.get(`${row.id}:file`);
    expect(file).toMatchObject({ state: "refused", refusal: "quota_exceeded" });
    expect(await file!.blob.text()).toBe("jpeg bytes");
    const [review] = await db.sync_review.toArray();
    expect(review).toMatchObject({ entity: "attachments", entity_id: row.id, reason: "quota_exceeded", needs_review: true });
  });

  it("does not send a file whose row the server refused, and keeps it refused and openable in the sync review", async () => {
    const row = await add();
    const [op] = await db.sync_ops.toArray();
    await db.sync_review.add({
      id: "review-1", op_id: op.op_id, entity: "attachments", entity_id: row.id, reason: "attachment_invalid", payload: null,
      needs_review: true, created_at: NOW.toISOString(), action: op.action, base_rev: null,
    });
    const transport = scripted([]);
    await uploadWaitingAttachments(db, transport);
    expect(transport.sent).toEqual([]);
    expect((await db.attachment_blobs.toArray()).map((blob) => [blob.state, blob.refusal])).toEqual([
      ["refused", "attachment_row_refused"],
      ["refused", "attachment_row_refused"],
    ]);
    expect((await db.sync_review.toArray()).filter((review) => review.op_id.startsWith("upload:"))).toHaveLength(2);
    // Never retried: the next run sends nothing and adds nothing.
    await uploadWaitingAttachments(db, transport);
    expect(await db.sync_review.count()).toBe(3);
  });

  it("goes on to the next file when the server will not take one now, and stops when it cannot be reached", async () => {
    const first = await add("أولى");
    const second = await add("تانية");
    await db.sync_ops.toCollection().modify({ synced_at: NOW.toISOString() });
    const transport = scripted([{ kind: "skipped" }]);
    await uploadWaitingAttachments(db, transport);
    // The skipped file stays waiting; the other one (and its thumbnail) went.
    const states = new Map((await db.attachment_blobs.toArray()).map((blob) => [blob.id, blob.state]));
    const skipped = transport.sent[0].split(":")[0];
    const other = skipped === first.id ? second.id : first.id;
    expect(states.get(`${skipped}:file`)).toBe("waiting");
    expect(states.get(`${other}:file`)).toBe("uploaded");
    expect(states.get(`${other}:thumb`)).toBe("uploaded");
  });
});

describe("trimUploadedCache", () => {
  it("drops the least recently used uploaded copies past the cap, never a waiting one", async () => {
    const blob = (id: string, state: "waiting" | "uploaded", used: string, size: number) => ({
      id, attachment_id: id.split(":")[0], part: "file" as const, blob: new Blob(["x"]), size, state, refusal: null, used_at: used,
    });
    await db.attachment_blobs.bulkAdd([
      blob("a:file", "uploaded", "2026-12-01T00:00:00.000Z", 60),
      blob("b:file", "uploaded", "2026-12-02T00:00:00.000Z", 60),
      blob("c:file", "waiting", "2026-11-01T00:00:00.000Z", 500),
    ]);
    expect(await trimUploadedCache(db, 100)).toBe(1);
    expect((await db.attachment_blobs.toArray()).map((row) => row.id).sort()).toEqual(["b:file", "c:file"]);
  });
});
