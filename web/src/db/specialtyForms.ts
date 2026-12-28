import { GENERAL_SPECIALTY_KEY } from "../domain/specialtyTemplate";
import { validateFormData, type FormSchemaV2 } from "../domain/formSchema";
import { id } from "../domain/id";
import { VisitStatus } from "../domain/visitStatus";
import { resolveActingMembership } from "./actingMembership";
import type { ClintraDatabase } from "./database";
import { runAtomicMutations } from "./mutate";
import { AuditAction, type FormDefinition, type SpecialtyTemplate, type Visit, type VisitFormData, type VisitFormRevision } from "./types";
import { VISIT_COMPLETED_ERROR } from "./visitForm";
import { canCorrectVisit, CORRECTION_REASON_MAX_LENGTH, CORRECTION_REASON_MIN_LENGTH, CorrectionError } from "./visitCorrections";
import { getDeviceId } from "./deviceRegistration";

/** Every refusal the specialty form writer throws, as the error's message; each leaves nothing written. */
export const SpecialtyFormError = {
  VisitNotFound: "visit_not_found",
  /** The visit's practitioner fills no specialty form (their specialty is the general one). */
  NoSpecialtyForm: "specialty_form_none",
  /** Only the visit's own practitioner writes its specialty form. */
  NotPractitioner: "specialty_form_not_practitioner",
  /** The answer does not fit the definition (domain/formSchema.ts). */
  InvalidValue: "specialty_form_invalid_value",
  Completed: VISIT_COMPLETED_ERROR,
} as const;

export interface VisitSpecialtyForm {
  template: SpecialtyTemplate;
  definition: FormDefinition;
  schema: FormSchemaV2;
  /** The visit's specialty row, once its first answer is saved. */
  row: VisitFormData | undefined;
}

/**
 * The specialty form a visit shows (docs/design-phase-2-4.md, P6). A visit
 * that already has a specialty row keeps the form and the definition version
 * it was written with, whatever its practitioner fills now (a form changed
 * or archived since). A visit with none yet shows its practitioner's form,
 * unless that is the general one (then none), at the current version.
 */
export async function findVisitSpecialtyForm(db: ClintraDatabase, visit: Pick<Visit, "id" | "practitioner_id">): Promise<VisitSpecialtyForm | null> {
  const [rows, definitions, templates] = await Promise.all([
    db.visit_form_data.where("visit_id").equals(visit.id).toArray(),
    db.form_definitions.toArray(),
    db.specialty_templates.toArray(),
  ]);
  const templateOf = new Map(templates.map((template) => [template.id, template]));
  for (const row of rows) {
    const definition = definitions.find((candidate) => candidate.id === row.form_definition_id);
    const template = definition ? templateOf.get(definition.template_id) : undefined;
    if (definition && template && template.key !== GENERAL_SPECIALTY_KEY) {
      return { template, definition, schema: definition.schema as FormSchemaV2, row };
    }
  }
  const practitioner = await db.practitioners.get(visit.practitioner_id);
  const template = practitioner ? templateOf.get(practitioner.specialty_id) : undefined;
  if (!template || template.key === GENERAL_SPECIALTY_KEY || template.archived_at) {
    return null;
  }
  const definition = definitions.find((candidate) => candidate.template_id === template.id && candidate.is_current);
  return definition ? { template, definition, schema: definition.schema as FormSchemaV2, row: undefined } : null;
}

/**
 * Saves one answer of a visit's specialty form, as the general form's
 * autosave does: the row is created on the first answer (on the current
 * definition), updated after that, never a second row; refused once the
 * visit is completed (a correction changes it then) and for anyone but the
 * visit's practitioner. The whole data is checked against the definition
 * first (validateFormData); the server checks the same.
 */
export async function saveSpecialtyFormValue(db: ClintraDatabase, visitId: string, key: string, value: unknown): Promise<string> {
  const actor = await resolveActingMembership(db);
  return runAtomicMutations(
    db,
    [db.visit_form_data, db.visits, db.form_definitions, db.specialty_templates, db.practitioners],
    async (write) => {
      const visit = await db.visits.get(visitId);
      if (!visit) {
        throw new Error(SpecialtyFormError.VisitNotFound);
      }
      if (visit.status === VisitStatus.Completed) {
        throw new Error(SpecialtyFormError.Completed);
      }
      if (actor.practitioner_id === null || actor.practitioner_id !== visit.practitioner_id) {
        throw new Error(SpecialtyFormError.NotPractitioner);
      }
      const form = await findVisitSpecialtyForm(db, visit);
      if (!form) {
        throw new Error(SpecialtyFormError.NoSpecialtyForm);
      }
      const data = { ...((form.row?.data as Record<string, unknown> | undefined) ?? {}), [key]: value };
      if (validateFormData(form.schema, data) !== null) {
        throw new Error(SpecialtyFormError.InvalidValue);
      }
      const after: VisitFormData = {
        id: form.row?.id ?? id(),
        visit_id: visit.id,
        form_definition_id: form.definition.id,
        data,
        rev: form.row?.rev ?? 1,
      };
      return write({
        table: db.visit_form_data,
        entity: "visit_form_data",
        entityId: after.id,
        action: form.row ? AuditAction.Update : AuditAction.Create,
        before: form.row ?? null,
        after,
        actorMembershipId: actor.id,
        orgId: visit.org_id,
      });
    },
  );
}

/**
 * Every field's earlier answers at once, oldest first: what the visit's
 * compare lines and the dental chart's start read (earlierAnswers, for all
 * keys in one pass).
 */
export async function earlierFormAnswers(
  db: ClintraDatabase,
  patientId: string,
  templateId: string,
  beforeDay: string,
  /** The visit being shown: another visit of the same day, completed, counts as earlier. */
  visitId?: string,
): Promise<Record<string, { day: string; value: unknown }[]>> {
  const definitionIds = new Set((await db.form_definitions.toArray()).filter((definition) => definition.template_id === templateId).map((definition) => definition.id));
  const visits = (await db.visits.where("[patient_id+status]").equals([patientId, VisitStatus.Completed]).toArray()).filter(
    (visit) => visit.visit_date < beforeDay || (visitId !== undefined && visit.visit_date === beforeDay && visit.id !== visitId),
  );
  const answers: Record<string, { day: string; value: unknown }[]> = {};
  if (visits.length === 0) {
    return answers;
  }
  const dayOf = new Map(visits.map((visit) => [visit.id, visit.visit_date]));
  // By day, then by when the visit ended, so the latest of one day is the previous.
  const orderOf = new Map(visits.map((visit) => [visit.id, `${visit.visit_date}|${visit.ended_at ?? ""}`]));
  const rows = (await db.visit_form_data.where("visit_id").anyOf([...dayOf.keys()]).toArray())
    .filter((row) => definitionIds.has(row.form_definition_id))
    .sort((a, b) => orderOf.get(a.visit_id)!.localeCompare(orderOf.get(b.visit_id)!));
  for (const row of rows) {
    for (const [key, value] of Object.entries((row.data as Record<string, unknown> | null) ?? {})) {
      if (value !== null) {
        (answers[key] ??= []).push({ day: dayOf.get(row.visit_id)!, value });
      }
    }
  }
  return answers;
}

/**
 * Corrects a completed visit's specialty form row, with a reason — the same
 * correction the general row has (db/visitCorrections.ts), on the second
 * row: one sync group of the revision (the row as it stands, the corrected
 * data, the reason) and the row's update. The corrected data is checked
 * against the row's definition first. Refuses, writing nothing: a visit not
 * completed or with no specialty row, someone neither its doctor nor an
 * owner, a reason of fewer than 3 or more than 500 characters, data that
 * does not fit, or no change.
 */
export async function correctSpecialtyForm(
  db: ClintraDatabase,
  visitId: string,
  data: Record<string, unknown>,
  reason: string,
): Promise<VisitFormRevision> {
  const actor = await resolveActingMembership(db);
  const visit = await db.visits.get(visitId);
  if (!visit) {
    throw new Error(CorrectionError.VisitNotFound);
  }
  if (visit.status !== VisitStatus.Completed) {
    throw new Error(CorrectionError.NotCompleted);
  }
  if (!canCorrectVisit(actor, visit)) {
    throw new Error(CorrectionError.NotAllowed);
  }
  const trimmedReason = reason.trim();
  if (trimmedReason.length < CORRECTION_REASON_MIN_LENGTH) {
    throw new Error(CorrectionError.ReasonRequired);
  }
  if (trimmedReason.length > CORRECTION_REASON_MAX_LENGTH) {
    throw new Error(CorrectionError.ReasonTooLong);
  }
  return runAtomicMutations(
    db,
    [db.visits, db.visit_form_data, db.visit_form_revisions, db.form_definitions, db.specialty_templates, db.practitioners],
    async (write) => {
      const form = await findVisitSpecialtyForm(db, visit);
      if (!form?.row) {
        throw new Error(SpecialtyFormError.NoSpecialtyForm);
      }
      if (validateFormData(form.schema, data) !== null) {
        throw new Error(SpecialtyFormError.InvalidValue);
      }
      if (JSON.stringify(form.row.data) === JSON.stringify(data)) {
        throw new Error(CorrectionError.Unchanged);
      }
      const groupId = id();
      const earlier = await db.visit_form_revisions.where("visit_form_data_id").equals(form.row.id).toArray();
      const revision: VisitFormRevision = {
        id: id(),
        org_id: visit.org_id,
        visit_id: visit.id,
        visit_form_data_id: form.row.id,
        revision_no: earlier.reduce((last, row) => Math.max(last, row.revision_no), 0) + 1,
        replaced_rev: form.row.rev,
        previous_data: form.row.data,
        new_data: data,
        reason: trimmedReason,
        corrected_by: actor.id,
        corrected_at: new Date().toISOString(),
        device_id: getDeviceId(),
        rev: 1,
      };
      await write({
        table: db.visit_form_revisions,
        entity: "visit_form_revisions",
        entityId: revision.id,
        action: AuditAction.Create,
        before: null,
        after: revision,
        actorMembershipId: actor.id,
        orgId: visit.org_id,
        groupId,
      });
      await write({
        table: db.visit_form_data,
        entity: "visit_form_data",
        entityId: form.row.id,
        action: AuditAction.Update,
        before: form.row,
        after: { ...form.row, data },
        actorMembershipId: actor.id,
        orgId: visit.org_id,
        groupId,
      });
      return revision;
    },
  );
}

/**
 * The patient's earlier answers to one field of a template's form, oldest
 * first (by visit day): what "compare" shows as the first and the previous
 * value. Only visits before `beforeDay`.
 */
export async function earlierAnswers(
  db: ClintraDatabase,
  patientId: string,
  templateId: string,
  key: string,
  beforeDay: string,
): Promise<{ day: string; value: unknown }[]> {
  const definitionIds = new Set((await db.form_definitions.toArray()).filter((definition) => definition.template_id === templateId).map((definition) => definition.id));
  const visits = (await db.visits.where("[patient_id+status]").equals([patientId, VisitStatus.Completed]).toArray()).filter(
    (visit) => visit.visit_date < beforeDay,
  );
  if (visits.length === 0) {
    return [];
  }
  const rows = await db.visit_form_data.where("visit_id").anyOf(visits.map((visit) => visit.id)).toArray();
  const dayOf = new Map(visits.map((visit) => [visit.id, visit.visit_date]));
  return rows
    .filter((row) => definitionIds.has(row.form_definition_id))
    .map((row) => ({ day: dayOf.get(row.visit_id)!, value: (row.data as Record<string, unknown> | null)?.[key] ?? null }))
    .filter((answer) => answer.value !== null)
    .sort((a, b) => a.day.localeCompare(b.day));
}
