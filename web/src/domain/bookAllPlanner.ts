import type { Schedule, ScheduleException, Visit } from "../db/types";
import { generateSlotTimes } from "./schedule";
import { closureOn, scheduleOnDate } from "./scheduleExceptions";
import { effectiveScheduleMode, ScheduleMode } from "./scheduleMode";
import { addDaysToClinicDay, clinicMinutes, clockTimeInCairo, compareClinicTimes, weekdayOf, type ClinicDay, type ClockTime } from "./time";
import { occupiesSlot } from "./visitStatus";

/**
 * "احجز كل الجلسات" (screen 25, docs/design-phase-2-4.md's P4): one proposed
 * day per suggested session of a care plan. Pure: the sheet reads the rows
 * and books what the doctor keeps.
 */

/** Proposals reach at most this many days past the start day. */
export const BOOK_ALL_HORIZON_DAYS = 180;
/** At most this many sessions are proposed at once. */
export const BOOK_ALL_MAX_SESSIONS = 40;

export interface PlannerSession {
  itemId: string;
  sequence: number;
  serviceId: string;
  /** Days after the previous session this one may come (care_plan_items.min_gap_days). */
  minGapDays: number;
}

export interface PlannerInput {
  /** The plan's suggested sessions, in sequence order. */
  sessions: readonly PlannerSession[];
  /** The day of the last session before them that is booked or done, if any: the first one's gap counts from it. */
  previousDay: ClinicDay | null;
  /** The chosen weekdays, 0 = Sunday to 6 = Saturday (weekdayOf). */
  weekdays: ReadonlySet<number>;
  /** The wanted time on slots days; null takes each day's first slot. */
  time: ClockTime | null;
  startDay: ClinicDay;
  practitionerId: string;
  /** The plan's branch: where the sessions are booked. */
  locationId: string;
  /** The practitioner's schedule rows at every branch. */
  schedules: readonly Schedule[];
  exceptions: readonly ScheduleException[];
  /** The practitioner's visits at every branch, over the days proposed. */
  visits: readonly Visit[];
  /** The Cairo day and time now: a slot already past today is not offered. */
  now?: { day: ClinicDay; time: ClockTime };
}

export const ProposalStatus = {
  /** The wanted time is free (or a queue day has room). */
  Free: "free",
  /** The wanted time is taken or off the grid: the nearest free slot that day. */
  Moved: "moved",
  /** The doctor does not work that day (a closure or no hours there). */
  Closed: "closed",
  /** No free slot, or the queue is full, that day. */
  Full: "full",
  /** No chosen weekday inside the horizon. */
  Beyond: "beyond",
} as const;

export type ProposalStatus = (typeof ProposalStatus)[keyof typeof ProposalStatus];

export interface Proposal {
  itemId: string;
  sequence: number;
  serviceId: string;
  day: ClinicDay | null;
  /** The slot booked; null on a queue day and when nothing is proposed. */
  time: ClockTime | null;
  status: ProposalStatus;
  /** The time asked for, when the proposal moved from it. */
  requestedTime: ClockTime | null;
  /** A closure's own reason ("إجازة للدكتور"), when the doctor gave one. */
  reason: string | null;
  /** How the day books: slots or the queue; null when nothing is proposed. */
  mode: ScheduleMode | null;
}

/** Whether a proposal can be booked as it stands. */
export function isBookable(proposal: Pick<Proposal, "status">): boolean {
  return proposal.status === ProposalStatus.Free || proposal.status === ProposalStatus.Moved;
}

/** Minutes on the clinic day's clock, so a 00:30 slot is after 23:30 (domain/time.ts). */
const minutesOf = clinicMinutes;

/** The first chosen weekday on or after `day`, or null when none is chosen. */
function nextChosenDay(day: ClinicDay, weekdays: ReadonlySet<number>): ClinicDay | null {
  if (weekdays.size === 0) {
    return null;
  }
  let candidate = day;
  while (!weekdays.has(weekdayOf(candidate))) {
    candidate = addDaysToClinicDay(candidate, 1);
  }
  return candidate;
}

/** Already proposed, so not proposed twice: day → slot times taken, and queue places used. */
export interface TakenByProposals {
  slots: Map<ClinicDay, Set<ClockTime>>;
  queue: Map<ClinicDay, number>;
}

export function emptyTaken(): TakenByProposals {
  return { slots: new Map(), queue: new Map() };
}

function remember(taken: TakenByProposals, proposal: Proposal): void {
  if (!isBookable(proposal) || proposal.day === null) {
    return;
  }
  if (proposal.time === null) {
    taken.queue.set(proposal.day, (taken.queue.get(proposal.day) ?? 0) + 1);
  } else {
    taken.slots.set(proposal.day, new Set([...(taken.slots.get(proposal.day) ?? []), proposal.time]));
  }
}

/**
 * One session on one day, as "غيّر" asks too: closed or not, and on a slots
 * day the wanted time if it is free, else the nearest free slot (a tie goes
 * to the later one), else full. A slot is taken by a visit of the doctor
 * that holds its place at any branch within that slot's length, or by an
 * earlier proposal; a queue day is full at its capacity.
 */
export function proposeOnDay(
  input: Pick<PlannerInput, "practitionerId" | "locationId" | "schedules" | "exceptions" | "visits" | "now">,
  session: PlannerSession,
  day: ClinicDay,
  time: ClockTime | null,
  taken: TakenByProposals,
): Proposal {
  const base = { itemId: session.itemId, sequence: session.sequence, serviceId: session.serviceId, day, requestedTime: null, reason: null };
  const rows = input.schedules.filter((row) => row.location_id === input.locationId);
  const schedule = scheduleOnDate(rows, input.exceptions, input.practitionerId, day);
  if (!schedule) {
    const closure = closureOn(input.exceptions, input.practitionerId, day);
    return { ...base, time: null, status: ProposalStatus.Closed, reason: closure?.reason ?? null, mode: null };
  }
  const holding = input.visits.filter(
    (visit) => visit.practitioner_id === input.practitionerId && visit.visit_date === day && occupiesSlot(visit.status),
  );

  if (effectiveScheduleMode(schedule, day) === ScheduleMode.Queue) {
    const used = holding.filter((visit) => visit.location_id === input.locationId).length + (taken.queue.get(day) ?? 0);
    const full = schedule.max_capacity !== null && used >= schedule.max_capacity;
    return { ...base, time: null, status: full ? ProposalStatus.Full : ProposalStatus.Free, mode: ScheduleMode.Queue };
  }

  const times = generateSlotTimes(schedule);
  const length = schedule.slot_minutes ?? 0;
  const busy = new Set(taken.slots.get(day) ?? []);
  const held = holding.filter((visit) => visit.scheduled_at !== null).map((visit) => minutesOf(clockTimeInCairo(visit.scheduled_at!)));
  const past = (slot: ClockTime) => input.now !== undefined && day === input.now.day && compareClinicTimes(slot, input.now.time) <= 0;
  const isFree = (slot: ClockTime) =>
    !past(slot) && !busy.has(slot) && !held.some((start) => Math.abs(start - minutesOf(slot)) < length);
  const wanted = time ?? times[0] ?? null;
  if (wanted !== null && times.includes(wanted) && isFree(wanted)) {
    return { ...base, time: wanted, status: ProposalStatus.Free, mode: ScheduleMode.Slots };
  }
  const free = times.filter(isFree);
  if (free.length === 0 || wanted === null) {
    return { ...base, time: null, status: ProposalStatus.Full, mode: ScheduleMode.Slots };
  }
  const target = minutesOf(wanted);
  const nearest = free.reduce((best, slot) => {
    const distance = Math.abs(minutesOf(slot) - target);
    const bestDistance = Math.abs(minutesOf(best) - target);
    return distance < bestDistance || (distance === bestDistance && compareClinicTimes(slot, best) > 0) ? slot : best;
  });
  return { ...base, time: nearest, status: ProposalStatus.Moved, requestedTime: wanted, mode: ScheduleMode.Slots };
}

/**
 * The proposals, one per session in order (at most 40): each on the first
 * chosen weekday on or after both the start day and the previous proposed
 * session's day plus its gap. A closed or full day is shown with its
 * reason and books nothing; the next session then starts from the next
 * chosen weekday after it. A session with no chosen weekday within 180 days
 * of the start is "beyond".
 */
export function planBookAll(input: PlannerInput): Proposal[] {
  const horizon = addDaysToClinicDay(input.startDay, BOOK_ALL_HORIZON_DAYS);
  const taken = emptyTaken();
  const proposals: Proposal[] = [];
  let lastDay = input.previousDay;
  let floor = input.startDay;
  for (const session of input.sessions.slice(0, BOOK_ALL_MAX_SESSIONS)) {
    const afterGap = lastDay === null ? floor : addDaysToClinicDay(lastDay, session.minGapDays);
    const earliest = afterGap > floor ? afterGap : floor;
    const day = nextChosenDay(earliest, input.weekdays);
    if (day === null || day > horizon) {
      proposals.push({
        itemId: session.itemId, sequence: session.sequence, serviceId: session.serviceId, day: null, time: null,
        status: ProposalStatus.Beyond, requestedTime: null, reason: null, mode: null,
      });
      continue;
    }
    const proposal = proposeOnDay(input, session, day, input.time, taken);
    proposals.push(proposal);
    if (isBookable(proposal)) {
      remember(taken, proposal);
      lastDay = day;
      floor = day;
    } else {
      floor = addDaysToClinicDay(day, 1);
    }
  }
  return proposals;
}

/** A row's day and time set by hand ("غيّر"). */
export interface ProposalChange {
  day: ClinicDay;
  time: ClockTime | null;
}

/**
 * The proposals with the rows changed by hand ("غيّر") placed again, in
 * session order, each against every other row's slot and queue place —
 * the unchanged ones and the changed ones before it — so no two rows hold
 * one slot and a queue day keeps its capacity. A changed day past the
 * horizon is "beyond".
 */
export function applyChanges(
  planned: readonly Proposal[],
  changes: ReadonlyMap<string, ProposalChange>,
  input: Pick<PlannerInput, "practitionerId" | "locationId" | "schedules" | "exceptions" | "visits" | "startDay" | "sessions" | "now">,
): Proposal[] {
  const horizon = addDaysToClinicDay(input.startDay, BOOK_ALL_HORIZON_DAYS);
  const taken = emptyTaken();
  for (const row of planned) {
    if (!changes.has(row.itemId)) {
      remember(taken, row);
    }
  }
  return planned.map((row) => {
    const change = changes.get(row.itemId);
    if (!change) {
      return row;
    }
    const session = input.sessions.find((candidate) => candidate.itemId === row.itemId)!;
    if (change.day > horizon) {
      return { ...row, day: null, time: null, status: ProposalStatus.Beyond, requestedTime: null, reason: null, mode: null };
    }
    const placed = proposeOnDay(input, session, change.day, change.time, taken);
    remember(taken, placed);
    return placed;
  });
}
