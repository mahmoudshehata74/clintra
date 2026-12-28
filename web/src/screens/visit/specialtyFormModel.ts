import type { FormField } from "../../domain/formSchema";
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

/** The badge in a field's label for a session count: "جلسة 5 من 12". */
export function sessionBadge(done: number, total: number): string {
  return `${F.session} ${done} ${F.of} ${total}`;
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
