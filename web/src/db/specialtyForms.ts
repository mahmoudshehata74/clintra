import { GENERAL_SPECIALTY_KEY } from "../domain/specialtyTemplate";
import { validateFormData, type FormSchemaV2 } from "../domain/formSchema";
import { id } from "../domain/id";
import { VisitStatus } from "../domain/visitStatus";
import { resolveActingMembership } from "./actingMembership";
import type { ClintraDatabase } from "./database";
import { runAtomicMutations } from "./mutate";
import { AuditAction, type FormDefinition, type SpecialtyTemplate, type Visit, type VisitFormData } from "./types";
import { VISIT_COMPLETED_ERROR } from "./visitForm";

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
 * The specialty form a visit shows (docs/design-phase-2-4.md, P6): its
 * practitioner's specialty template, unless that is the general one (then
 * none). A visit that already has a row keeps the definition version it was
 * written with; one with none yet uses the template's current version.
 */
export async function findVisitSpecialtyForm(db: ClintraDatabase, visit: Pick<Visit, "id" | "practitioner_id">): Promise<VisitSpecialtyForm | null> {
  const practitioner = await db.practitioners.get(visit.practitioner_id);
  const template = practitioner ? await db.specialty_templates.get(practitioner.specialty_id) : undefined;
  if (!template || template.key === GENERAL_SPECIALTY_KEY) {
    return null;
  }
  const definitions = (await db.form_definitions.toArray()).filter((definition) => definition.template_id === template.id);
  const rows = await db.visit_form_data.where("visit_id").equals(visit.id).toArray();
  const row = rows.find((candidate) => definitions.some((definition) => definition.id === candidate.form_definition_id));
  const definition = row ? definitions.find((candidate) => candidate.id === row.form_definition_id) : definitions.find((candidate) => candidate.is_current);
  if (!definition) {
    return null;
  }
  return { template, definition, schema: definition.schema as FormSchemaV2, row };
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
