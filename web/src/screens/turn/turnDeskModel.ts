import type { Patient, Visit, VisitResponseKind } from "../../db/types";
import { normalizeEgyptianPhone } from "../../domain/phone";
import { clockTimeInCairo, type ClockTime } from "../../domain/time";
import { turnOfVisit, type TurnContext } from "../../domain/turnInput";
import type { TurnResult } from "../../domain/turn";
import { VisitStatus } from "../../domain/visitStatus";

/** The front desk's lists (TURN.md, part 3; screen 34). */

/** "قرّب دورهم ولسه ماوصلوش" shows at most this many, nearest first. */
export const NEAR_LIST_LIMIT = 5;

/** The late doctor's list is offered from this delay on, and again each time it grows by as much. */
export const LATE_STEP_MINUTES = 15;

const NOT_ARRIVED = new Set<string>([VisitStatus.Booked, VisitStatus.Confirmed]);

export interface TurnDeskRow {
  visit: Visit;
  name: string;
  female: boolean;
  /** A mobile WhatsApp can reach. */
  hasPhone: boolean;
  turn: TurnResult;
  /** "HH:MM" of the turn's early and late end; null without a time. */
  from: ClockTime | null;
  to: ClockTime | null;
  /** "أنا في الطريق" from the patient's page. */
  onWay: boolean;
  /** When the row's message was opened (the template's latest for this visit that counts), or null. */
  sentAt: string | null;
}

export interface TurnDeskSources {
  /** The doctor's visits that day at the branch. */
  dayVisits: readonly Visit[];
  context: TurnContext;
  now: Date;
  patientsById: ReadonlyMap<string, Pick<Patient, "full_name" | "phone" | "gender">>;
  responseByVisitId: ReadonlyMap<string, VisitResponseKind>;
  /** Today's messages of the turn's templates, by visit: when each was opened. */
  sentByVisitId: ReadonlyMap<string, { turn_near?: string; doctor_late?: string }>;
}

function row(sources: TurnDeskSources, visit: Visit, turn: TurnResult, sentAt: string | null): TurnDeskRow {
  const patient = sources.patientsById.get(visit.patient_id);
  const phone = patient?.phone ? normalizeEgyptianPhone(patient.phone) : null;
  return {
    visit,
    name: patient?.full_name ?? "",
    female: patient?.gender === "female",
    hasPhone: phone?.ok === true && /^\+201/.test(phone.value),
    turn,
    from: turn.from === null ? null : clockTimeInCairo(turn.from),
    to: turn.to === null ? null : clockTimeInCairo(turn.to),
    onWay: sources.responseByVisitId.get(visit.id) === "on_way",
    sentAt,
  };
}

/**
 * Who is close and not here yet: not arrived, ahead at most the branch's
 * setting, nearest first, at most 5, once the doctor has started (before
 * that, the patient's page says when the doctor starts). A turn already
 * passed or gone is not close.
 */
export function buildNearList(sources: TurnDeskSources): TurnDeskRow[] {
  return sources.dayVisits
    .filter((visit) => NOT_ARRIVED.has(visit.status))
    .flatMap((visit) => {
      const turn = turnOfVisit(sources.dayVisits, visit.id, sources.context, sources.now);
      if (!turn || !["waiting", "near", "next"].includes(turn.state) || turn.ahead > sources.context.nearAt) {
        return [];
      }
      return [row(sources, visit, turn, sources.sentByVisitId.get(visit.id)?.turn_near ?? null)];
    })
    .sort((a, b) => a.turn.ahead - b.turn.ahead || a.visit.position - b.visit.position || (a.visit.scheduled_at ?? "").localeCompare(b.visit.scheduled_at ?? ""))
    .slice(0, NEAR_LIST_LIMIT);
}

export interface LateRow extends TurnDeskRow {
  /** The time the turn read without the delay ("كان 7:20"); null without one, or when the delay changes nothing. */
  wasFrom: ClockTime | null;
}

/**
 * The doctor is late: from a delay of 15 minutes, everyone not arrived with
 * their new time, in the order they are called. A row reads sent when its
 * message was opened after the delay last reached its 15-minute step
 * (`stepReachedAt`): a delay grown by 15 more offers every row again.
 */
export function buildLateList(sources: TurnDeskSources, stepReachedAt: string | null): LateRow[] {
  if (sources.context.delayMinutes < LATE_STEP_MINUTES) {
    return [];
  }
  const onTime = { ...sources.context, delayMinutes: 0 };
  return sources.dayVisits
    .filter((visit) => NOT_ARRIVED.has(visit.status))
    .flatMap((visit) => {
      const turn = turnOfVisit(sources.dayVisits, visit.id, sources.context, sources.now);
      if (!turn || ["passed", "gone", "stale", "done", "your_turn"].includes(turn.state)) {
        return [];
      }
      const before = turnOfVisit(sources.dayVisits, visit.id, onTime, sources.now);
      const sent = sources.sentByVisitId.get(visit.id)?.doctor_late ?? null;
      const counts = sent !== null && (stepReachedAt === null || sent >= stepReachedAt);
      const base = row(sources, visit, turn, counts ? sent : null);
      const wasFrom = before?.from ? clockTimeInCairo(before.from) : null;
      return [{ ...base, wasFrom: wasFrom !== null && wasFrom !== base.from ? wasFrom : null }];
    })
    .sort((a, b) => a.turn.ahead - b.turn.ahead || a.visit.position - b.visit.position);
}

/**
 * When the delay last reached its current 15-minute step, from the day
 * state's audit rows (oldest first, each with its delay before and after);
 * null when it was set before any row this device holds.
 */
export function lateStepReachedAt(changes: readonly { at: string; before: number; after: number }[], delayMinutes: number): string | null {
  const step = Math.floor(delayMinutes / LATE_STEP_MINUTES);
  let reached: string | null = null;
  for (const change of changes) {
    const from = Math.floor(change.before / LATE_STEP_MINUTES);
    const to = Math.floor(change.after / LATE_STEP_MINUTES);
    if (to > from && to <= step) {
      reached = change.at;
    }
  }
  return reached;
}
