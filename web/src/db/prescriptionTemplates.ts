import { id } from "../domain/id";
import { resolveActingMembership } from "./actingMembership";
import type { ClintraDatabase } from "./database";
import { mutate } from "./mutate";
import { itemValuesOf } from "./prescriptions";
import { AuditAction, type Membership, type PrescriptionTemplate, type PrescriptionTemplateItem } from "./types";

/** Every refusal the saved-list writers throw, as the error's message; each leaves nothing written. */
export const TemplateError = {
  /** Only a practitioner keeps saved lists, and only their own. */
  NotOwner: "template_not_owner",
  NameRequired: "template_name_required",
  NameTooLong: "template_name_too_long",
  /** Another active list of the same practitioner has this name (trimmed, case-blind). */
  NameTaken: "template_name_taken",
  /** A list holds 1 to 20 drugs. */
  Empty: "template_empty",
  TooManyItems: "template_too_many_items",
  /** A drug line's text over 500 characters (the server's own bound). */
  LineTooLong: "template_line_too_long",
  NotFound: "template_not_found",
} as const;

/** A saved list's limits; the server holds the same (SyncableTables). */
export const TEMPLATE_NAME_MAX_LENGTH = 80;
export const TEMPLATE_MAX_ITEMS = 20;
export const TEMPLATE_LINE_MAX_LENGTH = 500;

const LINE_FIELDS = ["name", "form", "instructions", "duration", "note"] as const;

function practitionerOf(actor: Membership): string {
  if (actor.practitioner_id === null) {
    throw new Error(TemplateError.NotOwner);
  }
  return actor.practitioner_id;
}

function checkedName(name: string): string {
  const trimmed = name.trim();
  if (trimmed === "") {
    throw new Error(TemplateError.NameRequired);
  }
  if (trimmed.length > TEMPLATE_NAME_MAX_LENGTH) {
    throw new Error(TemplateError.NameTooLong);
  }
  return trimmed;
}

function checkedItems(items: readonly PrescriptionTemplateItem[]): PrescriptionTemplateItem[] {
  if (items.length === 0) {
    throw new Error(TemplateError.Empty);
  }
  if (items.length > TEMPLATE_MAX_ITEMS) {
    throw new Error(TemplateError.TooManyItems);
  }
  if (items.some((item) => LINE_FIELDS.some((field) => (item[field] ?? "").length > TEMPLATE_LINE_MAX_LENGTH))) {
    throw new Error(TemplateError.LineTooLong);
  }
  return items.map((item) => itemValuesOf(item));
}

/** Two lists' lines field by field: a pulled list's lines can hold the same fields in another order. */
function sameLines(a: readonly PrescriptionTemplateItem[], b: readonly PrescriptionTemplateItem[]): boolean {
  const fields = [...LINE_FIELDS, "duration_days", "is_ongoing"] as const;
  return a.length === b.length && a.every((line, index) => fields.every((field) => (line[field] ?? null) === (b[index][field] ?? null)));
}

/** A list's name as the server compares it: trimmed and case-blind (prescription_templates_active_name_unique). */
function nameKey(name: string): string {
  return name.trim().toLowerCase();
}

async function assertNameFree(db: ClintraDatabase, practitionerId: string, name: string, exceptId: string | null): Promise<void> {
  const key = nameKey(name);
  const taken = (await db.prescription_templates.where("practitioner_id").equals(practitionerId).toArray()).some(
    (template) => template.id !== exceptId && template.archived_at === null && nameKey(template.name) === key,
  );
  if (taken) {
    throw new Error(TemplateError.NameTaken);
  }
}

/**
 * The signed-in practitioner's active saved lists, by name. Anyone else
 * (the front desk, an owner who is not a doctor) has none.
 */
export async function listOwnTemplates(db: ClintraDatabase, practitionerId: string | null): Promise<PrescriptionTemplate[]> {
  if (practitionerId === null) {
    return [];
  }
  return (await db.prescription_templates.where("practitioner_id").equals(practitionerId).toArray())
    .filter((template) => template.archived_at === null)
    .sort((a, b) => a.name.localeCompare(b.name, "ar"));
}

/**
 * "احفظ دي" (docs/design-phase-2-4.md, P3): saves a visit's drug lines as a
 * new list of the signed-in practitioner, under a name no other active list
 * of theirs has. 1 to 20 drugs; the server holds the same rules.
 */
export async function saveTemplate(
  db: ClintraDatabase,
  name: string,
  items: readonly PrescriptionTemplateItem[],
): Promise<PrescriptionTemplate> {
  const actor = await resolveActingMembership(db);
  const practitionerId = practitionerOf(actor);
  const trimmed = checkedName(name);
  const lines = checkedItems(items);

  return db.transaction("rw", db.prescription_templates, db.audit_log, db.sync_ops, async () => {
    await assertNameFree(db, practitionerId, trimmed, null);
    const template: PrescriptionTemplate = {
      id: id(),
      org_id: actor.org_id,
      practitioner_id: practitionerId,
      name: trimmed,
      items: lines,
      archived_at: null,
      created_by: actor.id,
      created_at: new Date().toISOString(),
      rev: 1,
    };
    await mutate(db, {
      table: db.prescription_templates,
      entity: "prescription_templates",
      entityId: template.id,
      action: AuditAction.Create,
      before: null,
      after: template,
      actorMembershipId: actor.id,
      orgId: actor.org_id,
    });
    return template;
  });
}

async function loadOwn(db: ClintraDatabase, templateId: string, actor: Membership): Promise<PrescriptionTemplate> {
  const template = await db.prescription_templates.get(templateId);
  if (!template || template.archived_at !== null) {
    throw new Error(TemplateError.NotFound);
  }
  if (template.practitioner_id !== practitionerOf(actor)) {
    throw new Error(TemplateError.NotOwner);
  }
  return template;
}

/**
 * "عدّل": renames a list and replaces its lines (a line removed in the
 * sheet). Writes nothing when both are unchanged.
 */
export async function updateTemplate(
  db: ClintraDatabase,
  templateId: string,
  change: { name: string; items: readonly PrescriptionTemplateItem[] },
): Promise<PrescriptionTemplate> {
  const actor = await resolveActingMembership(db);
  const trimmed = checkedName(change.name);
  const lines = checkedItems(change.items);

  return db.transaction("rw", db.prescription_templates, db.audit_log, db.sync_ops, async () => {
    const before = await loadOwn(db, templateId, actor);
    await assertNameFree(db, before.practitioner_id, trimmed, before.id);
    if (before.name === trimmed && sameLines(before.items, lines)) {
      return before;
    }
    const after: PrescriptionTemplate = { ...before, name: trimmed, items: lines };
    await mutate(db, {
      table: db.prescription_templates,
      entity: "prescription_templates",
      entityId: before.id,
      action: AuditAction.Update,
      before,
      after,
      actorMembershipId: actor.id,
      orgId: before.org_id,
    });
    return after;
  });
}

/** "امسحها": archives a list. It leaves the doctor's lists; the row stays, as the server keeps every one. */
export async function archiveTemplate(db: ClintraDatabase, templateId: string): Promise<void> {
  const actor = await resolveActingMembership(db);

  await db.transaction("rw", db.prescription_templates, db.audit_log, db.sync_ops, async () => {
    const before = await loadOwn(db, templateId, actor);
    await mutate(db, {
      table: db.prescription_templates,
      entity: "prescription_templates",
      entityId: before.id,
      action: AuditAction.Update,
      before,
      after: { ...before, archived_at: new Date().toISOString() },
      actorMembershipId: actor.id,
      orgId: before.org_id,
    });
  });
}
