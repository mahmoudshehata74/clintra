import type { PreparedFile } from "../attachments/prepare";
import { id } from "../domain/id";
import { calendarDayInCairo, type ClinicDay } from "../domain/time";
import { Role } from "../domain/role";
import { resolveActingMembership } from "./actingMembership";
import type { ClintraDatabase } from "./database";
import { mutate } from "./mutate";
import { AuditAction, type Attachment, type AttachmentBlob, type AttachmentKind } from "./types";

/** Every refusal the attachment writer throws, as the error's message; each leaves nothing written. */
export const AttachmentError = {
  PatientNotFound: "attachment_patient_not_found",
  NotFound: "attachment_not_found",
  /** The title is empty or longer than 120 characters once trimmed. */
  Title: "attachment_title",
  /** The date is not a day, or is after today. */
  TakenOn: "attachment_taken_on",
  /** Only who added it, or an owner, changes or removes it. */
  NotAllowed: "attachment_not_allowed",
  Removed: "attachment_removed",
} as const;

export const ATTACHMENT_TITLE_MAX = 120;

export interface NewAttachment {
  patientId: string;
  visitId: string | null;
  locationId: string;
  kind: AttachmentKind;
  title: string;
  takenOn: ClinicDay;
}

function checkFields(title: string, takenOn: string, now: Date): string {
  const trimmed = title.trim();
  if (trimmed.length < 1 || trimmed.length > ATTACHMENT_TITLE_MAX) {
    throw new Error(AttachmentError.Title);
  }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(takenOn) || takenOn > calendarDayInCairo(now)) {
    throw new Error(AttachmentError.TakenOn);
  }
  return trimmed;
}

/** This device's rows for one file: "waiting" until uploaded (sync/attachmentUploader.ts), the only copy till then. */
function blobRows(attachmentId: string, prepared: PreparedFile, now: string): AttachmentBlob[] {
  const parts: [AttachmentBlob["part"], Blob | null][] = [["file", prepared.file], ["thumb", prepared.thumb]];
  return parts.flatMap(([part, blob]) =>
    blob ? [{ id: `${attachmentId}:${part}`, attachment_id: attachmentId, part, blob, size: blob.size, state: "waiting" as const, refusal: null, used_at: now }] : [],
  );
}

/**
 * Adds a patient's file (docs/design-phase-2-4.md, P7; screen 29), offline
 * too: in one transaction the metadata row (audited and queued like any
 * synced write) and this device's copy of the bytes, waiting to upload once
 * the row is accepted. The file is prepared first (attachments/prepare.ts),
 * outside the transaction. Anyone who sees the patient may add one, the
 * front desk too.
 */
export async function addAttachment(db: ClintraDatabase, input: NewAttachment, prepared: PreparedFile, now: Date = new Date()): Promise<Attachment> {
  const title = checkFields(input.title, input.takenOn, now);
  const actor = await resolveActingMembership(db);
  return db.transaction("rw", [db.patients, db.attachments, db.attachment_blobs, db.audit_log, db.sync_ops], async () => {
    const patient = await db.patients.get(input.patientId);
    if (!patient) {
      throw new Error(AttachmentError.PatientNotFound);
    }
    const at = now.toISOString();
    const row: Attachment = {
      id: id(),
      org_id: patient.org_id,
      location_id: input.locationId,
      patient_id: patient.id,
      visit_id: input.visitId,
      kind: input.kind,
      title,
      taken_on: input.takenOn,
      mime: prepared.mime,
      size_bytes: prepared.size,
      sha256: prepared.sha256,
      width: prepared.width,
      height: prepared.height,
      has_thumb: prepared.thumb !== null,
      created_by: actor.id,
      created_at: at,
      removed_at: null,
      removed_by: null,
      rev: 1,
    };
    await mutate(db, {
      table: db.attachments,
      entity: "attachments",
      entityId: row.id,
      action: AuditAction.Create,
      before: null,
      after: row,
      actorMembershipId: actor.id,
      orgId: patient.org_id,
    });
    await db.attachment_blobs.bulkPut(blobRows(row.id, prepared, at));
    return row;
  });
}

/** Who may change or remove an attachment: who added it, or an owner (the server holds the same in an enforced clinic). */
export function canChangeAttachment(actor: { id: string; role: string }, attachment: Pick<Attachment, "created_by">): boolean {
  return actor.role === Role.Owner || actor.id === attachment.created_by;
}

/** Changes the title, kind or date; nothing else of an attachment ever changes. No change writes nothing (null). */
export async function editAttachment(
  db: ClintraDatabase,
  attachmentId: string,
  fields: { kind: AttachmentKind; title: string; takenOn: ClinicDay },
  now: Date = new Date(),
): Promise<string | null> {
  const title = checkFields(fields.title, fields.takenOn, now);
  const actor = await resolveActingMembership(db);
  return db.transaction("rw", [db.attachments, db.audit_log, db.sync_ops], async () => {
    const before = await db.attachments.get(attachmentId);
    if (!before) {
      throw new Error(AttachmentError.NotFound);
    }
    if (before.removed_at) {
      throw new Error(AttachmentError.Removed);
    }
    if (!canChangeAttachment(actor, before)) {
      throw new Error(AttachmentError.NotAllowed);
    }
    if (before.title === title && before.kind === fields.kind && before.taken_on === fields.takenOn) {
      return null;
    }
    return mutate(db, {
      table: db.attachments,
      entity: "attachments",
      entityId: attachmentId,
      action: AuditAction.Update,
      before,
      after: { ...before, title, kind: fields.kind, taken_on: fields.takenOn },
      actorMembershipId: actor.id,
      orgId: before.org_id,
    });
  });
}

/** "شيل": the row is marked removed (never deleted) and leaves every list; its bytes stay on the server. */
export async function removeAttachment(db: ClintraDatabase, attachmentId: string, now: Date = new Date()): Promise<string> {
  const actor = await resolveActingMembership(db);
  return db.transaction("rw", [db.attachments, db.audit_log, db.sync_ops], async () => {
    const before = await db.attachments.get(attachmentId);
    if (!before) {
      throw new Error(AttachmentError.NotFound);
    }
    if (before.removed_at) {
      throw new Error(AttachmentError.Removed);
    }
    if (!canChangeAttachment(actor, before)) {
      throw new Error(AttachmentError.NotAllowed);
    }
    return mutate(db, {
      table: db.attachments,
      entity: "attachments",
      entityId: attachmentId,
      action: AuditAction.Update,
      before,
      after: { ...before, removed_at: now.toISOString(), removed_by: actor.id },
      actorMembershipId: actor.id,
      orgId: before.org_id,
    });
  });
}
