import {
  FollowUpCloseReason,
  FollowUpStatus,
  type FollowUp,
  type Message,
  type Visit,
} from "../db/types";
import { arabicCount } from "./arabicText";
import { addDaysToClinicDay, calendarDayInCairo, type ClinicDay, type Instant } from "./time";
import { occupiesSlot, VisitStatus } from "./visitStatus";

/**
 * Follow-ups (docs/design-phase-2-4.md, P1): what a visit's "متابعة بعد"
 * chips mean, and what is derived from the patient's later visits. Pure.
 */

/** The chips under the visit form: أسبوع، أسبوعين، شهر، تاريخ تاني، من غير متابعة. */
export const FollowUpChoice = {
  Week: "week",
  TwoWeeks: "two_weeks",
  Month: "month",
  Date: "date",
  None: "none",
} as const;

export type FollowUpChoice = (typeof FollowUpChoice)[keyof typeof FollowUpChoice];

/** The days each preset chip adds to the visit's day; a month is 30 days. */
export const FOLLOW_UP_PRESET_DAYS: Readonly<Record<"week" | "two_weeks" | "month", number>> = {
  week: 7,
  two_weeks: 14,
  month: 30,
};

/** The latest a follow-up may be due, in days after its visit (the server's limit too). */
export const FOLLOW_UP_MAX_DAYS = 730;

/** "من غير متابعة" is a closed row, as is one the front desk closed; this is what a choice writes. */
export type FollowUpTarget = { kind: "due"; dueDate: ClinicDay } | { kind: "none" };

function daysBetween(from: ClinicDay, to: ClinicDay): number {
  const utc = (day: ClinicDay) => {
    const [year, month, date] = day.split("-").map(Number);
    return Date.UTC(year, month - 1, date);
  };
  return Math.round((utc(to) - utc(from)) / 86_400_000);
}

/** Whether `day` is a real YYYY-MM-DD calendar day. */
export function isClinicDay(day: string): boolean {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(day)) {
    return false;
  }
  const [year, month, date] = day.split("-").map(Number);
  const parsed = new Date(Date.UTC(year, month - 1, date));
  return parsed.getUTCFullYear() === year && parsed.getUTCMonth() === month - 1 && parsed.getUTCDate() === date;
}

/** A due date the server accepts: after the visit's day, at most FOLLOW_UP_MAX_DAYS after it. */
export function isValidFollowUpDate(visitDate: ClinicDay, dueDate: ClinicDay): boolean {
  if (!isClinicDay(dueDate)) {
    return false;
  }
  const days = daysBetween(visitDate, dueDate);
  return days >= 1 && days <= FOLLOW_UP_MAX_DAYS;
}

/** The day a preset chip resolves to, from the visit's day (Cairo calendar days). */
export function presetDueDate(visitDate: ClinicDay, choice: "week" | "two_weeks" | "month"): ClinicDay {
  return addDaysToClinicDay(visitDate, FOLLOW_UP_PRESET_DAYS[choice]);
}

/**
 * Which chip a stored follow-up shows pressed: none without a row; "من غير
 * متابعة" for one closed as not needed; a preset when its due date is
 * exactly that preset from the visit; otherwise "تاريخ تاني". One the front
 * desk closed (refused, unreachable) shows none: it is closed, and the
 * visit says why in words.
 */
export function followUpChoiceOf(followUp: Pick<FollowUp, "status" | "closed_reason" | "due_date"> | undefined, visitDate: ClinicDay): FollowUpChoice | null {
  if (!followUp) {
    return null;
  }
  if (followUp.status === FollowUpStatus.Closed) {
    return followUp.closed_reason === FollowUpCloseReason.NotNeeded ? FollowUpChoice.None : null;
  }
  for (const preset of [FollowUpChoice.Week, FollowUpChoice.TwoWeeks, FollowUpChoice.Month] as const) {
    if (presetDueDate(visitDate, preset) === followUp.due_date) {
      return preset;
    }
  }
  return FollowUpChoice.Date;
}

/**
 * Whether a follow-up still belongs to its visit: the visit holds its slot
 * (not cancelled, missed or moved away) and is still the same patient's. A
 * freed visit row is reused for the next booking in its slot (db/visitBooking.ts),
 * so a follow-up of a cancelled visit can end up linked to another patient's.
 */
export function followUpStands(followUp: Pick<FollowUp, "patient_id">, origin: Pick<Visit, "patient_id" | "status">): boolean {
  return origin.patient_id === followUp.patient_id && occupiesSlot(origin.status);
}

/** Where a follow-up stands against the patient's later visits: never stored. */
export type FollowUpProgress = { kind: "done"; visit: Visit } | { kind: "booked"; visit: Visit } | { kind: "waiting" };

/**
 * Derived, never stored: a follow-up is *done* once the same patient has a
 * later completed visit with the same practitioner, and *booked* while such
 * a later visit still holds its slot. A cancelled, missed or moved one holds
 * nothing, so the follow-up is waiting again. "Later" is a later day than
 * the visit that asked for it. The earliest such visit is the one named.
 */
export function followUpProgress(
  followUp: Pick<FollowUp, "patient_id" | "practitioner_id">,
  originDate: ClinicDay,
  patientVisits: readonly Visit[],
): FollowUpProgress {
  const later = patientVisits
    .filter(
      (visit) =>
        visit.patient_id === followUp.patient_id &&
        visit.practitioner_id === followUp.practitioner_id &&
        visit.visit_date > originDate &&
        occupiesSlot(visit.status),
    )
    .sort((a, b) => a.visit_date.localeCompare(b.visit_date) || a.id.localeCompare(b.id));
  const done = later.find((visit) => visit.status === VisitStatus.Completed);
  if (done) {
    return { kind: "done", visit: done };
  }
  return later.length > 0 ? { kind: "booked", visit: later[0] } : { kind: "waiting" };
}

/** Days from `day` to `today`: positive when `day` has passed. */
export function daysSince(day: ClinicDay, today: ClinicDay): number {
  return daysBetween(day, today);
}

/** "مقترح النهارده" suggests a follow-up's reminder from this many days before it is due… */
export const FOLLOW_UP_REMIND_BEFORE_DAYS = 2;
/** …to this many days after. */
export const FOLLOW_UP_REMIND_AFTER_DAYS = 14;

/** The template a follow-up's reminder is written from (domain/messageTemplates.ts). */
export const FOLLOW_UP_TEMPLATE_KEY = "followup_due";

type ReminderMessage = Pick<Message, "visit_id" | "template_key" | "attempted_at">;

/** When a follow-up reminder was last opened for the visit that asked for the follow-up, or null. */
export function lastFollowUpReminder(messages: readonly ReminderMessage[], visitId: string): Instant | null {
  let last: Instant | null = null;
  for (const message of messages) {
    if (message.visit_id === visitId && message.template_key === FOLLOW_UP_TEMPLATE_KEY && (last === null || message.attempted_at > last)) {
      last = message.attempted_at;
    }
  }
  return last;
}

/**
 * Whether the patient was already reminded for this due date: a follow-up
 * reminder opened for the visit on or after the day the reminder window of
 * that date opened (two days before it). A reminder for an earlier due date
 * the doctor has since moved does not count.
 */
export function isRemindedForDue(messages: readonly ReminderMessage[], visitId: string, dueDate: ClinicDay): boolean {
  const windowOpens = addDaysToClinicDay(dueDate, -FOLLOW_UP_REMIND_BEFORE_DAYS);
  return messages.some(
    (message) =>
      message.visit_id === visitId &&
      message.template_key === FOLLOW_UP_TEMPLATE_KEY &&
      calendarDayInCairo(message.attempted_at) >= windowOpens,
  );
}

/** Whether today is inside a due date's reminder window: from two days before to fourteen after. */
export function isInReminderWindow(dueDate: ClinicDay, today: ClinicDay): boolean {
  const late = daysSince(dueDate, today);
  return late >= -FOLLOW_UP_REMIND_BEFORE_DAYS && late <= FOLLOW_UP_REMIND_AFTER_DAYS;
}

/**
 * A due date as said against today: "النهارده", "بكرة", "بعد يومين",
 * "بعد 5 أيام", "امبارح", "من يومين", "من 6 أيام", "من 12 يوم". The singular
 * and dual carry no numeral, as spoken (domain/arabicText.ts's arabicCount).
 */
export function dueDayPhrase(dueDate: ClinicDay, today: ClinicDay): string {
  const late = daysSince(dueDate, today);
  if (late === 0) {
    return "النهارده";
  }
  if (late === -1) {
    return "بكرة";
  }
  return late > 0 ? daysAgoPhrase(late) : `بعد ${dayCount(-late)}`;
}

function dayCount(days: number): string {
  const { numeral, words } = arabicCount(days, { one: "يوم", two: "يومين", few: "أيام", many: "يوم" });
  return numeral === null ? words : `${numeral} ${words}`;
}

/** How long ago, in days: "امبارح", "من يومين", "من 6 أيام", "من 21 يوم". */
export function daysAgoPhrase(days: number): string {
  return days === 1 ? "امبارح" : `من ${dayCount(days)}`;
}
