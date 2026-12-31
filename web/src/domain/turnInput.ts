import type { Schedule, Visit } from "../db/types";
import { computeRoundedMedian } from "./consultStats";
import { addDaysToClinicDay, clinicInstant, type ClinicDay } from "./time";
import { computeTurn, type TurnInput, type TurnMode, type TurnResult, type TurnVisit } from "./turn";
import { VisitStatus } from "./visitStatus";

/** The doctor's recent median at a branch is read over this many days before today. */
export const TURN_HISTORY_DAYS = 30;

export interface TurnHistory {
  median: number | null;
  count: number;
}

/** What a day's visits do not say: the mode, the delay, the session's start, the recent median and the near setting. */
export interface TurnContext {
  mode: TurnMode;
  delayMinutes: number;
  /** The session's start that day, an instant; null with no hours that day. */
  sessionStart: string | null;
  history: TurnHistory;
  nearAt: number;
}

/** "نبّهه لما يفضل قدامه": the default, until the owner sets the branch's own (turn_settings). */
export const DEFAULT_NEAR_AT = 4;

export function toTurnVisit(visit: Pick<Visit, "status" | "position" | "scheduled_at" | "arrived_at" | "started_at" | "ended_at">): TurnVisit {
  return {
    status: visit.status,
    position: visit.position,
    scheduled_at: visit.scheduled_at,
    arrived_at: visit.arrived_at,
    started_at: visit.started_at,
    ended_at: visit.ended_at,
  };
}

/**
 * The doctor's median consultation at one branch over the 30 days before
 * `today` (the API's link page reads the same), from the completed visits
 * the device holds.
 */
export function turnHistory(
  visits: readonly Pick<Visit, "status" | "visit_date" | "started_at" | "ended_at" | "practitioner_id" | "location_id">[],
  practitionerId: string,
  locationId: string,
  today: ClinicDay,
): TurnHistory {
  const from = addDaysToClinicDay(today, -TURN_HISTORY_DAYS);
  const minutes = visits
    .filter(
      (visit) =>
        visit.practitioner_id === practitionerId &&
        visit.location_id === locationId &&
        visit.status === VisitStatus.Completed &&
        visit.visit_date >= from &&
        visit.visit_date < today &&
        visit.started_at !== null &&
        visit.ended_at !== null,
    )
    .map((visit) => (new Date(visit.ended_at!).getTime() - new Date(visit.started_at!).getTime()) / 60_000);
  return { median: computeRoundedMedian(minutes), count: minutes.length };
}

/** The session's start on `day`: the day's hours (an exception already folded in), as an instant. */
export function sessionStartOf(schedule: Pick<Schedule, "start_time"> | undefined, day: ClinicDay): string | null {
  return schedule ? clinicInstant(day, schedule.start_time) : null;
}

/**
 * The turn of one visit among its doctor's visits that day at that branch,
 * as the patient's page computes it, on the device: the clinic's own data is
 * fresh by definition (synced_at null).
 */
export function turnOfVisit(
  dayVisits: readonly Visit[],
  visitId: string,
  context: TurnContext,
  now: Date,
): TurnResult | null {
  const mine = dayVisits.findIndex((visit) => visit.id === visitId);
  if (mine < 0) {
    return null;
  }
  const input: TurnInput = {
    mode: context.mode,
    now: now.toISOString(),
    delay_minutes: context.delayMinutes,
    session_start: context.sessionStart,
    history_median: context.history.median,
    history_count: context.history.count,
    visits: dayVisits.map(toTurnVisit),
    mine,
    near_at: context.nearAt,
    synced_at: null,
  };
  return computeTurn(input);
}
