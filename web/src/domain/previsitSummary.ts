import { arabicCount } from "./arabicText";
import { formatPiastresForDisplay, type Piastres } from "./money";
import { formatSlashDayMonth } from "./slashDate";
import type { ClinicDay, Instant } from "./time";
import type { VisitVitals } from "./vitals";

/**
 * "اللي اتغيّر من آخر زيارة" (docs/design-phase-2-4.md, P8; screen 23's
 * `.pre`): what changed since the patient's last completed visit, gathered
 * from the record only — it states facts and never suggests. Each line is
 * left out when it has nothing to say; a first visit shows nothing. Pure:
 * the caller reads the rows and the day.
 */

export const PREVISIT_WEIGHT_KG = 2;
export const PREVISIT_WEIGHT_SHARE = 0.03;
export const PREVISIT_PRESSURE_MMHG = 15;

export interface PrevisitInput {
  today: ClinicDay;
  /** The patient's completed visits before this one, oldest first, each with its vitals. */
  earlier: readonly { day: ClinicDay; endedAt: Instant | null; vitals: VisitVitals }[];
  /** This visit's vitals so far (the front desk records them on arrival). */
  current: VisitVitals;
  /** The patient's attachments that are not removed. */
  attachments: readonly { id: string; title: string | null; takenOn: ClinicDay; createdAt: Instant }[];
  /** Drugs that ran out (domain/rxRunOut.ts): each with the last day it covered. */
  ranOut: readonly { name: string; endDay: ClinicDay }[];
  /** The patient's open follow-up, if any. */
  followUp: { dueDate: ClinicDay } | null;
  /** The active care plan's sessions: done of planned. */
  plan: { done: number; total: number } | null;
  /** What the patient still owes. */
  owed: Piastres;
}

export type PrevisitLine =
  | { kind: "weight"; label: string; value: string }
  | { kind: "pressure"; label: string; value: string }
  | { kind: "attachment"; label: string; value: string; attachmentId: string }
  | { kind: "ran_out"; label: string; value: string }
  | { kind: "follow_up"; label: string; value: string }
  | { kind: "plan"; label: string; value: string }
  | { kind: "owed"; label: string; value: string };

export interface PrevisitSummary {
  /** "اللي اتغيّر من آخر زيارة (24 / 8)". */
  heading: string;
  lines: PrevisitLine[];
}

export const previsitStrings = {
  headingPrefix: "اللي اتغيّر من آخر زيارة",
  weightUp: "الوزن زاد",
  weightDown: "الوزن نقص",
  kilo: "كيلو",
  pressureUp: "الضغط زاد",
  pressureDown: "الضغط قل",
  pressureChanged: "الضغط اتغيّر",
  newAttachment: "مرفق جديد:",
  ranOut: "دوا خلص:",
  since: "من",
  today: "النهارده",
  followUp: "المتابعة:",
  followUpWas: "كانت المفروض",
  followUpToday: "النهارده",
  plan: "الخطة:",
  session: "جلسة",
  of: "من",
  owed: "متبقي:",
  openAttachment: "افتحه",
  dayOne: "يوم",
  dayTwo: "يومين",
  dayFew: "أيام",
  dayMany: "يوم",
} as const;
const T = previsitStrings;

function daysBetween(from: ClinicDay, to: ClinicDay): number {
  return Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86_400_000);
}

/** "3 أيام" / "يومين" / "يوم". */
function daysWords(days: number): string {
  const { numeral, words } = arabicCount(days, { one: T.dayOne, two: T.dayTwo, few: T.dayFew, many: T.dayMany });
  return numeral === null ? words : `${numeral} ${words}`;
}

/** A weight in kilos as read: at most one decimal, none when whole. */
function kilos(value: number): string {
  return String(Math.round(value * 10) / 10);
}

function weightLine(input: PrevisitInput): PrevisitLine | null {
  const now = input.current.weight;
  const before = [...input.earlier].reverse().find((visit) => visit.vitals.weight !== null)?.vitals.weight ?? null;
  if (now === null || before === null) {
    return null;
  }
  const change = now - before;
  if (Math.abs(change) < PREVISIT_WEIGHT_KG && Math.abs(change) < before * PREVISIT_WEIGHT_SHARE) {
    return null;
  }
  return {
    kind: "weight",
    label: `${change > 0 ? T.weightUp : T.weightDown} ${kilos(Math.abs(change))} ${T.kilo}`,
    value: `${kilos(before)} ← ${kilos(now)}`,
  };
}

function pressureLine(input: PrevisitInput): PrevisitLine | null {
  const { systolic, diastolic } = input.current;
  const before = [...input.earlier].reverse().find((visit) => visit.vitals.systolic !== null && visit.vitals.diastolic !== null)?.vitals;
  if (systolic === null || diastolic === null || !before || before.systolic === null || before.diastolic === null) {
    return null;
  }
  const upper = systolic - before.systolic;
  const lower = diastolic - before.diastolic;
  if (Math.abs(upper) < PREVISIT_PRESSURE_MMHG && Math.abs(lower) < PREVISIT_PRESSURE_MMHG) {
    return null;
  }
  const label = upper >= 0 && lower >= 0 ? T.pressureUp : upper <= 0 && lower <= 0 ? T.pressureDown : T.pressureChanged;
  return { kind: "pressure", label, value: `${before.systolic}/${before.diastolic} ← ${systolic}/${diastolic}` };
}

export function buildPrevisitSummary(input: PrevisitInput): PrevisitSummary | null {
  const last = input.earlier.at(-1);
  if (!last) {
    return null;
  }
  const lines: PrevisitLine[] = [];
  const weight = weightLine(input);
  if (weight) lines.push(weight);
  const pressure = pressureLine(input);
  if (pressure) lines.push(pressure);

  // Added after the last completed visit ended (or on a later day when it has no end time).
  for (const attachment of input.attachments) {
    const isNew = last.endedAt !== null ? attachment.createdAt > last.endedAt : attachment.createdAt.slice(0, 10) > last.day;
    if (isNew) {
      lines.push({
        kind: "attachment",
        label: T.newAttachment,
        value: `${attachment.title ?? ""} ${formatSlashDayMonth(attachment.takenOn)}`.trim(),
        attachmentId: attachment.id,
      });
    }
  }
  for (const drug of input.ranOut) {
    const ago = daysBetween(drug.endDay, input.today);
    lines.push({ kind: "ran_out", label: T.ranOut, value: ago <= 0 ? `${drug.name} ${T.today}` : `${drug.name} ${T.since} ${daysWords(ago)}` });
  }
  if (input.followUp && input.followUp.dueDate <= input.today) {
    lines.push({
      kind: "follow_up",
      label: T.followUp,
      value: input.followUp.dueDate === input.today ? T.followUpToday : `${T.followUpWas} ${formatSlashDayMonth(input.followUp.dueDate)}`,
    });
  }
  if (input.plan && input.plan.total > 0) {
    lines.push({ kind: "plan", label: T.plan, value: `${T.session} ${Math.min(input.plan.done + 1, input.plan.total)} ${T.of} ${input.plan.total}` });
  }
  if (input.owed > 0) {
    lines.push({ kind: "owed", label: T.owed, value: formatPiastresForDisplay(input.owed) });
  }
  return { heading: `${T.headingPrefix} (${formatSlashDayMonth(last.day)})`, lines };
}
