import { CorrectionError } from "../../db/visitCorrections";
import type { VisitFormRevision } from "../../db/types";
import { formatSlashDate } from "../../domain/slashDate";
import { calendarDayInCairo, clockTimeInCairo } from "../../domain/time";
import { visitCorrectionStrings as T, visitWorkspaceStrings as W } from "./strings";
import { VITAL_CONFIG, VITAL_FIELDS } from "../../domain/vitals";
import { FieldType, type FormSchemaV2 } from "../../domain/formSchema";
import { specialtyValueText } from "./specialtyFormModel";

// Pure derivations behind corrections after completion
// (docs/design-clinical-corrections.md section 3.3): the history sheet's
// entries, the chip's count and the writer's refusals as Arabic lines. None
// reads the database or the clock on its own.

/** One field a correction changed: its label and its text before and after ("—" for none). */
export interface CorrectionChange {
  label: string;
  before: string;
  after: string;
}

/** One entry of "سجل التعديلات". */
export interface CorrectionHistoryEntry {
  id: string;
  /** "20 / 11 / 2026 · 14:05", Cairo time. */
  when: string;
  /** "عدّلها {name}". */
  by: string;
  /** "السبب: {reason}". */
  reason: string;
  /** Each field that changed, complaint first. */
  changes: CorrectionChange[];
}

const FIELDS = [
  { key: "complaint", label: T.fieldComplaint },
  { key: "exam", label: W.examLabel },
  { key: "investigations", label: W.investigationsLabel },
  { key: "pregnancy", label: W.pregnancyLabel },
  { key: "diagnosis", label: T.fieldDiagnosis },
  ...VITAL_FIELDS.map((key) => ({ key, label: VITAL_CONFIG[key].label })),
] as const;

/** "حمل"'s stored answers as the visit reads them. */
export const PREGNANCY_LABELS: Readonly<Record<string, string>> = { yes: W.pregnancyYes, no: W.pregnancyNo, unknown: W.pregnancyUnknown };

/** A stored form's field as text: missing or null (the server's pushed "") reads as ""; a pregnancy answer reads in words. */
function fieldText(data: unknown, key: string): string {
  const value = ((data ?? {}) as Record<string, unknown>)[key];
  if (key === "pregnancy") {
    return typeof value === "string" ? (PREGNANCY_LABELS[value] ?? "") : "";
  }
  return typeof value === "string" ? value.trim() : typeof value === "number" ? String(value) : "";
}

/**
 * "سجل التعديلات": every revision of the visit's form, newest first (by
 * revision number, then time), each with when, who and why, and the fields
 * it changed with their text before and after. `names` maps a membership id
 * to the staff member's name.
 */
export function buildCorrectionHistory(
  revisions: readonly VisitFormRevision[],
  names: ReadonlyMap<string, string>,
  /** A revision of a specialty form row (P6): its definition, whose labels and values it is read with. */
  specialtySchemas: ReadonlyMap<string, FormSchemaV2> = new Map(),
): CorrectionHistoryEntry[] {
  return [...revisions]
    .sort((a, b) => b.revision_no - a.revision_no || b.corrected_at.localeCompare(a.corrected_at))
    .map((revision) => ({
      id: revision.id,
      when: `${formatSlashDate(calendarDayInCairo(revision.corrected_at))} · ${clockTimeInCairo(revision.corrected_at)}`,
      by: `${T.correctedByPrefix} ${names.get(revision.corrected_by) ?? T.unknownStaff}`,
      reason: `${T.reasonPrefix} ${revision.reason}`,
      changes: specialtySchemas.has(revision.id)
        ? specialtySchemas.get(revision.id)!.fields.filter((field) => field.type !== FieldType.Heading).flatMap((field) => {
            const before = specialtyValueText(field, ((revision.previous_data ?? {}) as Record<string, unknown>)[field.key]);
            const after = specialtyValueText(field, ((revision.new_data ?? {}) as Record<string, unknown>)[field.key]);
            return before === after ? [] : [{ label: field.label, before: before || T.emptyValue, after: after || T.emptyValue }];
          })
        : FIELDS.flatMap(({ key, label }) => {
            const before = fieldText(revision.previous_data, key);
            const after = fieldText(revision.new_data, key);
            return before === after ? [] : [{ label, before: before || T.emptyValue, after: after || T.emptyValue }];
          }),
    }));
}

/** "سجل التعديلات (2)". */
export function correctionHistoryLabel(count: number): string {
  return `${T.historyAction} (${count})`;
}

/** A thrown correctVisitForm error as the visible Arabic line. */
export function correctionErrorMessage(error: unknown): string {
  const code = error instanceof Error ? error.message : "";
  switch (code) {
    case CorrectionError.NotAllowed:
      return T.errorNotAllowed;
    case CorrectionError.ReasonRequired:
      return T.errorReasonRequired;
    case CorrectionError.ReasonTooLong:
      return T.errorReasonTooLong;
    case CorrectionError.Unchanged:
      return T.errorUnchanged;
    default:
      return T.errorFailed;
  }
}
