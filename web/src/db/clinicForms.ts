import { draftProblem, draftSchema, type DraftProblem, type FormDraft } from "../domain/formBuilder";
import { GENERAL_SPECIALTY_KEY } from "../domain/specialtyTemplate";
import { id } from "../domain/id";
import { Role } from "../domain/role";
import { FormsServerError, storeFormRows, type FormsServer, type FormsServerFailure } from "../sync/formsServer";
import { resolveActingMembership } from "./actingMembership";
import type { ClintraDatabase } from "./database";
import { setPractitionerForm } from "./practitioners";
import type { FormDefinition, SpecialtyTemplate } from "./types";

/** A form the owner can pick or edit: system ones (never edited) and the clinic's own, archived ones left out. */
export interface ClinicFormRow {
  template: SpecialtyTemplate;
  current: FormDefinition | undefined;
  /** Every version, oldest first. */
  versions: FormDefinition[];
  isSystem: boolean;
  /** The doctors filling it now. */
  practitionerIds: string[];
}

/** The forms a clinic has, system ones first, then its own by name; "general" (no specialty form) is not listed. */
export async function listClinicForms(db: ClintraDatabase, orgId: string): Promise<ClinicFormRow[]> {
  const [templates, definitions, practitioners] = await Promise.all([
    db.specialty_templates.toArray(),
    db.form_definitions.toArray(),
    db.practitioners.toArray(),
  ]);
  return templates
    .filter((template) => template.key !== GENERAL_SPECIALTY_KEY && !template.archived_at && (template.org_id === null || template.org_id === orgId))
    .map((template) => {
      const versions = definitions.filter((definition) => definition.template_id === template.id).sort((a, b) => a.version - b.version);
      return {
        template,
        current: versions.find((definition) => definition.is_current),
        versions,
        isSystem: template.org_id === null,
        practitionerIds: practitioners.filter((row) => row.org_id === orgId && row.specialty_id === template.id).map((row) => row.id),
      };
    })
    .sort((a, b) => Number(b.isSystem) - Number(a.isSystem) || a.template.name.localeCompare(b.template.name, "ar"));
}

export type PublishResult =
  | { ok: true; template: SpecialtyTemplate; version: number }
  | { ok: false; reason: DraftProblem | "offline" | "not_owner" | FormsServerFailure };

/**
 * Publishes a draft (screen 28's "انشر الإصدار N"), online only: the server
 * writes the template and a new current version (FormsController), this
 * device stores what it answered, then each doctor picked under "بيظهر عند"
 * is given the form — an ordinary queued write (setPractitionerForm). A
 * doctor no longer picked keeps it until the owner picks another form for
 * them in الإعدادات ← الأطباء. Refused before any request: not an owner, a
 * draft that does not fit (draftProblem), no connection.
 */
export async function publishClinicForm(db: ClintraDatabase, server: FormsServer, draft: FormDraft, online: boolean): Promise<PublishResult> {
  const actor = await resolveActingMembership(db);
  if (actor.role !== Role.Owner) {
    return { ok: false, reason: "not_owner" };
  }
  const problem = draftProblem(draft);
  if (problem !== null) {
    return { ok: false, reason: problem };
  }
  if (!online) {
    return { ok: false, reason: "offline" };
  }
  let answer;
  try {
    answer = await server.publish({ template_id: draft.templateId, definition_id: id(), name: draft.name.trim(), schema: draftSchema(draft) });
  } catch (caught) {
    return { ok: false, reason: caught instanceof FormsServerError ? caught.reason : "failed" };
  }
  await storeFormRows(db, answer);
  for (const practitionerId of draft.practitionerIds) {
    await setPractitionerForm(db, practitionerId, draft.templateId);
  }
  const current = answer.form_definitions.find((definition) => definition.is_current);
  return { ok: true, template: answer.specialty_template, version: current?.version ?? 1 };
}

export type ArchiveResult = { ok: true } | { ok: false; reason: "offline" | "not_owner" | FormsServerFailure };

/** "شيل النموذج": archived on the server, online only; refused while a doctor still fills it. */
export async function archiveClinicForm(db: ClintraDatabase, server: FormsServer, templateId: string, online: boolean): Promise<ArchiveResult> {
  const actor = await resolveActingMembership(db);
  if (actor.role !== Role.Owner) {
    return { ok: false, reason: "not_owner" };
  }
  if (!online) {
    return { ok: false, reason: "offline" };
  }
  try {
    await storeFormRows(db, await server.archive(templateId));
  } catch (caught) {
    return { ok: false, reason: caught instanceof FormsServerError ? caught.reason : "failed" };
  }
  return { ok: true };
}

// ── Drafts, kept on this device only ───────────────────────────────────────

const DRAFT_PREFIX = "clintra.formDraft.";

/** A saved draft ("احفظ مسودة"), or null: this browser only, never synced; absent storage reads as none. */
export function loadFormDraft(templateId: string): FormDraft | null {
  try {
    const stored = globalThis.localStorage?.getItem(DRAFT_PREFIX + templateId);
    return stored ? (JSON.parse(stored) as FormDraft) : null;
  } catch {
    return null;
  }
}

/** Saves a draft on this device; false when the browser keeps no storage (a private window). */
export function saveFormDraft(draft: FormDraft): boolean {
  try {
    globalThis.localStorage.setItem(DRAFT_PREFIX + draft.templateId, JSON.stringify(draft));
    return true;
  } catch {
    return false;
  }
}

export function clearFormDraft(templateId: string): void {
  try {
    globalThis.localStorage?.removeItem(DRAFT_PREFIX + templateId);
  } catch {
    // Nothing kept, nothing to clear.
  }
}

/** The ids of drafts of forms not published yet (a new form's draft). */
export function newFormDraftIds(knownTemplateIds: ReadonlySet<string>): string[] {
  try {
    const storage = globalThis.localStorage;
    const ids: string[] = [];
    for (let index = 0; index < (storage?.length ?? 0); index++) {
      const key = storage.key(index);
      if (key?.startsWith(DRAFT_PREFIX) && !knownTemplateIds.has(key.slice(DRAFT_PREFIX.length))) {
        ids.push(key.slice(DRAFT_PREFIX.length));
      }
    }
    return ids;
  } catch {
    return [];
  }
}
