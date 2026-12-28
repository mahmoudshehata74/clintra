import { FieldType, type FormField } from "../../domain/formSchema";
import type { DentalChart } from "../../domain/dentalChart";
import { findingsLine } from "./dentalChartModel";
import { formatSlashDayMonth } from "../../domain/slashDate";
import { specialtyFormStrings as F } from "./strings";

/** A measure row as stored: its label, its side, its value. */
export interface MeasureValue {
  label: string;
  side: "left" | "right" | null;
  value: number | null;
}

/** One number from an earlier visit's answer: a scale's or a number's value, or one measure row's. */
export function numberIn(answer: unknown, row?: Pick<MeasureValue, "label" | "side">): number | null {
  if (row === undefined) {
    return typeof answer === "number" ? answer : null;
  }
  if (!Array.isArray(answer)) {
    return null;
  }
  const match = (answer as MeasureValue[]).find((entry) => entry.label === row.label && (entry.side ?? null) === (row.side ?? null));
  return typeof match?.value === "number" ? match.value : null;
}

/**
 * "كان 7 في أول جلسة، و5 المرة اللي فاتت · أحسن" (screen 27's `.was`): the
 * first and the previous earlier value, and which way the current one went,
 * knowing whether lower is better (pain) or higher (the rest). Null with no
 * earlier value.
 */
export function compareLine(
  earlier: readonly number[],
  current: number | null,
  lowerIsBetter: boolean,
  unitWord: string,
): { text: string; trend: "better" | "worse" | "same" | null } | null {
  if (earlier.length === 0) {
    return null;
  }
  const first = earlier[0];
  const previous = earlier[earlier.length - 1];
  const text =
    earlier.length === 1
      ? `${F.wasPrefix} ${previous}`
      : `${F.wasPrefix} ${first} ${F.atFirst} ${unitWord}، و${previous} ${F.lastTime}`;
  if (current === null) {
    return { text, trend: null };
  }
  const trend = current === previous ? "same" : (current < previous) === lowerIsBetter ? "better" : "worse";
  return { text, trend };
}

/** "من آخر زيارة 1 / 11": a dental chart started from the patient's latest one. */
export function fromLastVisit(day: string): string {
  return `${F.fromLastVisit} ${formatSlashDayMonth(day)}`;
}

/** A field's sides as the measure row reads them. */
export const SIDE_LABELS: Readonly<Record<"left" | "right", string>> = { left: F.sideLeft, right: F.sideRight };

/** What the field's unit reads after its value ("110°"), or nothing. */
export function withUnit(field: Pick<FormField, "unit">, value: number): string {
  return field.unit ? `${value}${field.unit}` : String(value);
}

/**
 * A specialty field's answer as one line of text, for the corrections
 * history: numbers with their unit, choices joined, yes/no in words, each
 * measure row "ثني الركبة يمين 110°", each charted tooth "سن 36: تسوس (…)";
 * "" for no answer.
 */
export function specialtyValueText(field: FormField, value: unknown): string {
  if (value === null || value === undefined) {
    return "";
  }
  switch (field.type) {
    case FieldType.Number:
    case FieldType.Scale:
      return typeof value === "number" ? withUnit(field, value) : "";
    case FieldType.YesNo:
      return value === true ? F.yes : value === false ? F.no : "";
    case FieldType.Multi:
      return Array.isArray(value) ? value.join("، ") : "";
    case FieldType.Measures:
      return Array.isArray(value)
        ? (value as MeasureValue[])
            .map((row) => [row.label, row.side ? SIDE_LABELS[row.side] : null, typeof row.value === "number" ? withUnit(field, row.value) : null].filter(Boolean).join(" "))
            .join("، ")
        : "";
    case FieldType.ToothChart: {
      const teeth = value as DentalChart["teeth"];
      return Object.keys(teeth)
        .sort()
        .map((tooth) => `${F.toothPrefix} ${tooth}: ${findingsLine(teeth[tooth])}`)
        .join("؛ ");
    }
    default:
      return typeof value === "string" ? value.trim() : "";
  }
}

/**
 * A visit's specialty form as one line of the profile's timeline (P8):
 * "أسنان: حشو 36" — the form's name and the first written answer (a text,
 * then a choice); null when nothing was written.
 */
export function specialtyTimelineLine(name: string, fields: readonly FormField[], data: Record<string, unknown> | null): string | null {
  if (!data) {
    return null;
  }
  const order = [FieldType.Textarea, FieldType.Text, FieldType.Choice, FieldType.Multi];
  for (const type of order) {
    for (const field of fields.filter((candidate) => candidate.type === type)) {
      const text = specialtyValueText(field, data[field.key]);
      if (text) {
        return `${name}: ${text}`;
      }
    }
  }
  return null;
}
