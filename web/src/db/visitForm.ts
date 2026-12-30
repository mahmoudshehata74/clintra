import { GENERAL_SPECIALTY_KEY } from "../domain/specialtyTemplate";
import { id } from "../domain/id";
import { VisitStatus } from "../domain/visitStatus";
import { parseVital, type VitalField } from "../domain/vitals";
import { resolveActingMembership } from "./actingMembership";
import type { ClintraDatabase } from "./database";
import { runAtomicMutations } from "./mutate";
import { AuditAction, type FormDefinition, type SpecialtyTemplate, type VisitFormData } from "./types";

/**
 * The general form's text fields — see docs/schema.md's form_definitions/
 * visit_form_data section; exam, investigations and pregnancy joined the
 * same definition in v34 (docs/design-phase-2-4.md's P5). A row written
 * before them reads them as empty.
 */
export type VisitFormFieldKey = "complaint" | "exam" | "investigations" | "pregnancy" | "diagnosis";

/** The text fields in the order the visit shows them. */
export const VISIT_FORM_TEXT_KEYS: readonly VisitFormFieldKey[] = ["complaint", "exam", "investigations", "pregnancy", "diagnosis"];

/** "حمل": yes, no, not known; "" while unanswered. */
export const Pregnancy = { Yes: "yes", No: "no", Unknown: "unknown" } as const;
export type Pregnancy = (typeof Pregnancy)[keyof typeof Pregnancy];

export interface VisitFormFieldValues {
  complaint: string;
  /** Optional here so a value built before v34 still types; readVisitFormValues always fills it. */
  exam?: string;
  investigations?: string;
  /** A Pregnancy, or "" while unanswered. */
  pregnancy?: Pregnancy | "";
  diagnosis: string;
}

/** The form's values with nothing recorded, as read. */
export const EMPTY_VISIT_FORM_VALUES: VisitFormFieldValues = { complaint: "", exam: "", investigations: "", pregnancy: "", diagnosis: "" };

/**
 * What a new form row starts with before its first field: the two fields
 * every version of the app has written. A key added since (exam,
 * investigations, pregnancy) is written when it is first saved and reads as
 * empty until then, so a row looks the same whichever device made it.
 */
export const INITIAL_FORM_DATA: Readonly<Record<string, string>> = { complaint: "", diagnosis: "" };

export interface VisitFormSchemaField {
  key: VisitFormFieldKey | VitalField;
  label: string;
}

/** The shape written into form_definitions.schema — declarative field metadata, not consumed by the UI, which hardcodes the two fields per v1 scope. */
export interface VisitFormSchema {
  fields: readonly VisitFormSchemaField[];
}

/**
 * The "general" specialty template — the one every v1 practitioner's visit
 * form resolves to (docs/schema.md's Decisions), and the template a care
 * plan records (db/carePlans.ts).
 */
export async function findGeneralSpecialtyTemplate(db: ClintraDatabase): Promise<SpecialtyTemplate> {
  const templates = await db.specialty_templates.toArray();
  const generalTemplate = templates.find((template) => template.key === GENERAL_SPECIALTY_KEY);
  if (!generalTemplate) {
    throw new Error("general_specialty_template_not_found");
  }
  return generalTemplate;
}

/**
 * The one current form_definition for the "general" specialty template. Both
 * stub tables are tiny (a handful of rows at most in v1 — no specialty
 * templates screen exists to grow them), so this reads each whole table and
 * filters in memory rather than adding an index for a query that never scans
 * more than a few rows.
 */
export async function findGeneralFormDefinition(db: ClintraDatabase): Promise<FormDefinition> {
  const generalTemplate = await findGeneralSpecialtyTemplate(db);

  const definitions = await db.form_definitions.toArray();
  const current = definitions.find(
    (definition) => definition.template_id === generalTemplate.id && definition.is_current,
  );
  if (!current) {
    throw new Error("general_form_definition_not_found");
  }
  return current;
}

/** The visit's row against the current general form definition, if any field has ever been saved. */
export async function findVisitFormData(
  db: ClintraDatabase,
  visitId: string,
  formDefinitionId: string,
): Promise<VisitFormData | undefined> {
  return db.visit_form_data.where("[visit_id+form_definition_id]").equals([visitId, formDefinitionId]).first();
}

/** A visit_form_data row read as the general form's two fields; a visit with no row yet reads as both empty. */
export function readVisitFormValues(row: VisitFormData | undefined): VisitFormFieldValues {
  const values = row?.data as Partial<Record<VisitFormFieldKey, string | null>> | undefined;
  const pregnancy = values?.pregnancy;
  return {
    complaint: values?.complaint ?? "",
    exam: values?.exam ?? "",
    investigations: values?.investigations ?? "",
    pregnancy: pregnancy === Pregnancy.Yes || pregnancy === Pregnancy.No || pregnancy === Pregnancy.Unknown ? pregnancy : "",
    diagnosis: values?.diagnosis ?? "",
  };
}

/** saveVisitFormField's refusal once the visit is completed: from then on the form changes only by correction. */
export const VISIT_COMPLETED_ERROR = "visit_completed";

/**
 * The autosave write behind every field's onBlur: creates the visit's
 * visit_form_data row on the first field ever saved, updates the same row on
 * every save after that — never a second row for the same visit, since the
 * natural key (visit_id + form_definition_id) is looked up before deciding
 * create vs update, exactly like every other write in db/. It saves in any
 * status before completion; once the visit is completed it refuses
 * (`visit_completed`, writing nothing), and the form changes only through a
 * correction with a reason (db/visitCorrections.ts,
 * docs/design-clinical-corrections.md). Completing a visit never reads or
 * requires this table (see db/visitCompletion.ts), and this never touches
 * visits.
 */
export function saveVisitFormField(
  db: ClintraDatabase,
  visitId: string,
  field: VisitFormFieldKey,
  value: string,
): Promise<string> {
  return saveGeneralFormValue(db, visitId, field, value);
}

/** Reception measurements share the form row but can only start at arrival. */
export async function saveVisitVital(db: ClintraDatabase, visitId: string, field: VitalField, input: string): Promise<string> {
  return saveGeneralFormValue(db, visitId, field, parseVital(field, input));
}

async function saveGeneralFormValue(db: ClintraDatabase, visitId: string, field: VisitFormFieldKey | VitalField, value: string | number | null) {
  const actor = await resolveActingMembership(db);
  // Read and write in the same transaction so quick blurs cannot each create
  // a row for the same visit or replace a field saved by the preceding blur.
  return runAtomicMutations(db, [db.visit_form_data, db.visits, db.form_definitions, db.specialty_templates], async (write) => {
    const visit = await db.visits.get(visitId);
    if (!visit) throw new Error("visit_not_found");
    if (visit.status === VisitStatus.Completed) throw new Error(VISIT_COMPLETED_ERROR);
    if (typeof value !== "string" && visit.status !== VisitStatus.Arrived && visit.status !== VisitStatus.InRoom) {
      throw new Error("visit_not_arrived");
    }

    const definition = await findGeneralFormDefinition(db);
    const existing = await findVisitFormData(db, visitId, definition.id);
    const after: VisitFormData = {
      id: existing?.id ?? id(), visit_id: visitId, form_definition_id: definition.id,
      data: { ...(existing?.data as Record<string, unknown> | undefined ?? INITIAL_FORM_DATA), [field]: value },
      rev: existing?.rev ?? 1,
    };
    return write({
      table: db.visit_form_data, entity: "visit_form_data", entityId: after.id,
      action: existing ? AuditAction.Update : AuditAction.Create,
      before: existing ?? null, after, actorMembershipId: actor.id, orgId: visit.org_id,
    });
  });
}
