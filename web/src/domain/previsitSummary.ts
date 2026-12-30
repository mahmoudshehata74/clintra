import { arabicCount } from "./arabicText";
import { formatPiastresForDisplay, type Piastres } from "./money";
import { formatSlashDate, formatSlashDayMonth } from "./slashDate";
import { todayInCairo, type ClinicDay, type Instant } from "./time";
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
  /** The plan's progress as the visit's plan badge reads it ("جلسة 4 من 6"): the visit's own plan, or the doctor's ongoing one. */
  plan: string | null;
  /** What the patient still owes. */
  owed: Piastres;
  /** How an amount reads (the app's money format); the domain's plain one by default. */
  formatOwed?: (owed: Piastres) => string;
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
  // A hair of slack so exactly 3 % (60 → 61.8) is not lost to floating point.
  if (Math.abs(change) < PREVISIT_WEIGHT_KG && Math.abs(change) < before * PREVISIT_WEIGHT_SHARE - 1e-9) {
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
  // "24 / 8" this year, "24 / 8 / 2025" for a day of another year.
  const dayText = (day: ClinicDay) => (day.slice(0, 4) === input.today.slice(0, 4) ? formatSlashDayMonth(day) : formatSlashDate(day));
  const lines: PrevisitLine[] = [];
  const weight = weightLine(input);
  if (weight) lines.push(weight);
  const pressure = pressureLine(input);
  if (pressure) lines.push(pressure);

  // Added after the last completed visit ended (or on a later day when it has no end time).
  for (const attachment of input.attachments) {
    const isNew = last.endedAt !== null ? attachment.createdAt > last.endedAt : todayInCairo(new Date(attachment.createdAt)) > last.day;
    if (isNew) {
      lines.push({
        kind: "attachment",
        label: T.newAttachment,
        value: `${attachment.title ?? ""} ${dayText(attachment.takenOn)}`.trim(),
        attachmentId: attachment.id,
      });
    }
  }
  // Only what ran out since the last completed visit: older ones were the doctor's to see then.
  for (const drug of input.ranOut.filter((entry) => entry.endDay >= last.day)) {
    const ago = daysBetween(drug.endDay, input.today);
    lines.push({ kind: "ran_out", label: T.ranOut, value: ago <= 0 ? `${drug.name} ${T.today}` : `${drug.name} ${T.since} ${daysWords(ago)}` });
  }
  if (input.followUp && input.followUp.dueDate <= input.today) {
    lines.push({
      kind: "follow_up",
      label: T.followUp,
      value: input.followUp.dueDate === input.today ? T.followUpToday : `${T.followUpWas} ${dayText(input.followUp.dueDate)}`,
    });
  }
  if (input.plan) {
    lines.push({ kind: "plan", label: T.plan, value: input.plan });
  }
  if (input.owed > 0) {
    lines.push({ kind: "owed", label: T.owed, value: (input.formatOwed ?? formatPiastresForDisplay)(input.owed) });
  }
  return { heading: `${T.headingPrefix} (${dayText(last.day)})`, lines };
}
