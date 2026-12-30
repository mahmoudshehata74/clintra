/**
 * The live turn (local/build TURN.md, part 1): how many are ahead of a
 * patient and about when they will be called, from the day's visits of one
 * doctor at one branch. One pure rule, the same as the API's
 * App\Support\Turn\TurnCalculator, held together by contract/turn-cases.json.
 * The patient's page, the front desk's "قرّب دورهم" list and the day screen's
 * expected time all read it, so nobody reads a different number.
 *
 * Every choice prefers saying less to saying something false: no time
 * without a median, a range rather than a guess, and no time at all when the
 * clinic has not synced for 5 minutes.
 */

export type TurnMode = "queue" | "slots";

export type TurnState =
  | "not_started"
  | "waiting"
  | "near"
  | "next"
  | "your_turn"
  | "passed"
  | "done"
  | "stale"
  | "gone";

/** One visit of the day, anonymous: no id, no name. */
export interface TurnVisit {
  status: string;
  position: number;
  scheduled_at: string | null;
  /** When they arrived: a time only. Null when not arrived, or arrived with no time (then there since the start). */
  arrived_at: string | null;
  started_at: string | null;
  ended_at: string | null;
}

export interface TurnInput {
  mode: TurnMode;
  /** An instant (ISO 8601). */
  now: string;
  /** The day's declared delay ("الدكتور متأخر"), minutes. */
  delay_minutes: number;
  /** The session's start that day, an instant; null when unknown. */
  session_start: string | null;
  /** The doctor's median consultation at that branch over the last 30 days, and how many it holds. */
  history_median: number | null;
  history_count: number;
  /** The day's visits of that doctor at that branch, in any order. */
  visits: readonly TurnVisit[];
  /** The patient's visit: an index into `visits`. */
  mine: number;
  /** "نبّهه لما يفضل قدامه": near when ahead is at most this (1 to 4). */
  near_at: number;
  /** When the clinic's devices last synced; null for a device's own preview (always fresh). */
  synced_at: string | null;
}

export interface TurnResult {
  state: TurnState;
  /** The patient's number in queue mode; null in slots mode. */
  number: number | null;
  ahead: number;
  /** The call's early and late end, instants rounded out to 5 minutes; equal when the range is 10 minutes or less. */
  from: string | null;
  to: string | null;
  /** The day's declared delay. */
  late_minutes: number;
  /** Before the doctor starts: the session's start plus the delay, rounded to 5 minutes. */
  starts_at: string | null;
  /**
   * Before the session's start (plus the delay) with nobody called, the clinic's data is stale: that does not matter
   * yet, so the state stays `not_started`, and the page shows no count and no freshness line.
   */
  offline: boolean;
  /** Minutes since the queue last moved, once that is long enough to say so (no time is given then); else null. */
  quiet_minutes: number | null;
}

const MINUTE = 60_000;
const FIVE = 5 * MINUTE;
const HOLDS_PLACE = new Set(["booked", "confirmed", "arrived"]);
const NOT_ARRIVED = new Set(["booked", "confirmed"]);
const CALLED = new Set(["in_room", "completed"]);
/** Arrived at some point: the statuses of someone who sat in the clinic waiting even with no arrival time. */
const CAME = new Set(["arrived", "in_room", "completed"]);
const GONE = new Set(["cancelled", "no_show", "rescheduled"]);
/** In slots mode, someone not arrived this long after their time no longer holds a place ahead. */
export const SLOT_GRACE_MINUTES = 15;
/** Today's median once this many consultations are done; the day screen's own gate. */
export const TODAY_MEDIAN_AFTER = 2;
/** The doctor's recent median counts only with this many consultations behind it. */
export const HISTORY_MEDIAN_AFTER = 10;
/** Freshness: from 5 minutes without a sync no time is given; from 10 the page says the clinic is not updating. */
export const NO_TIME_AFTER_MINUTES = 5;
export const STALE_AFTER_MINUTES = 10;
/** Once the session has started, a queue that has not moved for this long, and for 3 medians, gives no time. */
export const QUIET_AFTER_MINUTES = 30;
export const QUIET_AFTER_MEDIANS = 3;
/** A range this short or shorter is one time ("حوالي"). */
const ONE_TIME_WITHIN = 10 * MINUTE;

/** Parsed instants: the same few are read many times per turn and per day screen render. Cleared when it grows. */
const parsed = new Map<string, number>();
const ms = (instant: string): number => {
  let time = parsed.get(instant);
  if (time === undefined) {
    if (parsed.size >= 10_000) {
      parsed.clear();
    }
    time = new Date(instant).getTime();
    parsed.set(instant, time);
  }
  return time;
};
const iso = (time: number): string => new Date(time).toISOString().replace(".000Z", "Z");

/** The median of whole or fractional minutes, rounded to a minute; null for none. */
function median(values: readonly number[]): number | null {
  if (values.length === 0) {
    return null;
  }
  const sorted = [...values].sort((a, b) => a - b);
  const middle = Math.floor(sorted.length / 2);
  return Math.round(sorted.length % 2 === 0 ? (sorted[middle - 1] + sorted[middle]) / 2 : sorted[middle]);
}

/** The order the clinic's own screens call by: position in queue mode, the time in slots mode. */
function callOrder(mode: TurnMode, visits: readonly TurnVisit[]): number[] {
  const key = (visit: TurnVisit): number =>
    mode === "slots" && visit.scheduled_at !== null ? ms(visit.scheduled_at) : Number.NaN;
  return visits
    .map((_, index) => index)
    .sort((a, b) => {
      const [left, right] = [visits[a], visits[b]];
      if (mode === "slots") {
        const [x, y] = [key(left), key(right)];
        if (!Number.isNaN(x) && !Number.isNaN(y) && x !== y) {
          return x - y;
        }
      }
      return left.position - right.position || a - b;
    });
}

/** The median the times are counted with: today's, else the doctor's recent one, else none. */
export function turnMedian(input: Pick<TurnInput, "visits" | "history_median" | "history_count">): number | null {
  const today = input.visits
    .filter((visit) => visit.status === "completed" && visit.started_at !== null && visit.ended_at !== null)
    .map((visit) => (ms(visit.ended_at!) - ms(visit.started_at!)) / MINUTE);
  if (today.length >= TODAY_MEDIAN_AFTER) {
    return median(today);
  }
  return input.history_median !== null && input.history_count >= HISTORY_MEDIAN_AFTER ? input.history_median : null;
}

/**
 * When a visit sat in the clinic waiting: from its arrival (inclusive) until it was called, whatever the status is now.
 * A patient who waited and left, marked cancelled or missed since, was still sitting at a call made while they waited.
 * An arrived visit with no time sits since the start. Null for one that never came, and for one moved to another time
 * (rescheduled): that patient no longer waits for this turn.
 */
function waitingSpan(visit: TurnVisit): { from: number; until: number } | null {
  const arrivedAt = visit.arrived_at ?? null;
  if (visit.status === "rescheduled" || (arrivedAt === null && !CAME.has(visit.status))) {
    return null;
  }
  return {
    from: arrivedAt === null ? Number.NEGATIVE_INFINITY : ms(arrivedAt),
    until: visit.started_at === null ? Number.POSITIVE_INFINITY : ms(visit.started_at),
  };
}

/**
 * The ranks, in call order, of the visits whose turn has passed: not arrived, and someone after them was called while
 * nobody before them sat in the clinic waiting. With somebody waiting, the call was a jump (an urgent case) and says
 * nothing about the rest. In slots mode, only a call at or after their own time counts. Decided at the time of each
 * call, so a late patient walking in afterwards changes nothing.
 */
function passedRanks(input: TurnInput, order: readonly number[], now: number): Set<number> {
  const visits = order.map((index) => input.visits[index]);
  // Each visit's waiting time, read once: every call below looks through all of them.
  const waits = visits.map(waitingSpan);
  const calls = visits.flatMap((visit, rank) => {
    if (!CALLED.has(visit.status) || (input.mode === "slots" && visit.started_at === null)) {
      return [];
    }
    const time = visit.started_at === null ? now : ms(visit.started_at);
    const sitting = waits.findIndex((wait) => wait !== null && wait.from <= time && wait.until > time);
    return [{ rank, time, firstSitting: sitting < 0 ? Number.POSITIVE_INFINITY : sitting }];
  });
  const passed = new Set<number>();
  visits.forEach((visit, rank) => {
    const own = input.mode === "slots" && visit.scheduled_at !== null ? ms(visit.scheduled_at) : null;
    if (
      NOT_ARRIVED.has(visit.status) &&
      calls.some((call) => call.rank > rank && call.firstSitting >= rank && (own === null || call.time >= own))
    ) {
      passed.add(rank);
    }
  });
  return passed;
}

/**
 * Minutes since the queue last moved (the day's newest arrival, call or end; the session's start counts as one), once
 * the session has started, when that is over 30 minutes and over 3 medians; else null. The device that runs the queue
 * may be the one offline while another keeps the clinic fresh.
 */
function quietMinutes(input: TurnInput, now: number, started: boolean, startsAt: number | null, medianMinutes: number | null): number | null {
  if (!started && (startsAt === null || now < startsAt)) {
    return null;
  }
  let last = startsAt ?? Number.NEGATIVE_INFINITY;
  for (const visit of input.visits) {
    for (const instant of [visit.arrived_at ?? null, visit.started_at, visit.ended_at]) {
      if (instant !== null) {
        last = Math.max(last, ms(instant));
      }
    }
  }
  const minutes = (now - last) / MINUTE;
  const threshold = Math.max(QUIET_AFTER_MINUTES, medianMinutes === null ? 0 : QUIET_AFTER_MEDIANS * medianMinutes);
  return Number.isFinite(minutes) && minutes > threshold ? Math.floor(minutes) : null;
}

export function computeTurn(input: TurnInput): TurnResult {
  const now = ms(input.now);
  const visits = input.visits;
  const mine = visits[input.mine] as TurnVisit | undefined;
  const number = input.mode === "queue" && mine ? mine.position : null;
  const late = Math.max(0, input.delay_minutes);
  const result = (state: TurnState, extra: Partial<TurnResult> = {}): TurnResult => ({
    state, number, ahead: 0, from: null, to: null, late_minutes: late, starts_at: null, offline: false, quiet_minutes: null, ...extra,
  });

  if (!mine || GONE.has(mine.status)) {
    return result("gone");
  }
  if (mine.status === "completed") {
    return result("done");
  }
  if (mine.status === "in_room") {
    return result("your_turn");
  }
  const syncAge = input.synced_at === null ? 0 : (now - ms(input.synced_at)) / MINUTE;
  // The doctor has started once any visit of the day was called, even one cancelled in the room since.
  const started = visits.some((visit) => visit.started_at !== null);
  const startsAt = input.session_start === null ? null : ms(input.session_start) + late * MINUTE;
  // Before the start with nobody called the clinic's devices are often off: staleness does not matter yet.
  const offline = syncAge > STALE_AFTER_MINUTES;
  if (offline && (started || (startsAt !== null && now >= startsAt))) {
    return result("stale");
  }

  const order = callOrder(input.mode, visits);
  const myRank = order.indexOf(input.mine);
  const passed = passedRanks(input, order, now);
  const before = order.slice(0, myRank).map((index) => visits[index]);
  const inRoom = visits.filter((visit, index) => index !== input.mine && visit.status === "in_room");
  const lapsed = (visit: TurnVisit): boolean =>
    input.mode === "slots" &&
    NOT_ARRIVED.has(visit.status) &&
    visit.scheduled_at !== null &&
    now > ms(visit.scheduled_at) + SLOT_GRACE_MINUTES * MINUTE;
  // Someone whose turn passed is not ahead of anybody, until they arrive.
  const waitingBefore = before.filter((visit, rank) => HOLDS_PLACE.has(visit.status) && !lapsed(visit) && !passed.has(rank));
  const ahead = inRoom.length + waitingBefore.length;

  if (passed.has(myRank)) {
    return result("passed", { ahead });
  }

  const base = started || startsAt === null ? now : Math.max(now, startsAt);

  let from: number | null = null;
  let to: number | null = null;
  const medianMinutes = turnMedian(input);
  const quiet = offline ? null : quietMinutes(input, now, started, startsAt, medianMinutes);
  if (medianMinutes !== null && syncAge <= NO_TIME_AFTER_MINUTES && quiet === null) {
    const each = medianMinutes * MINUTE;
    const room = inRoom.reduce((sum, visit) => {
      const elapsed = visit.started_at === null ? 0 : now - ms(visit.started_at);
      return sum + Math.max(each - elapsed, each / 4);
    }, 0);
    const arrived = waitingBefore.filter((visit) => visit.status === "arrived").length;
    let early = base + room + arrived * each;
    let lateEnd = base + room + waitingBefore.length * each;
    if (input.mode === "slots" && mine.scheduled_at !== null) {
      early = Math.max(early, ms(mine.scheduled_at));
      lateEnd = Math.max(lateEnd, ms(mine.scheduled_at));
    }
    from = Math.floor(early / FIVE) * FIVE;
    to = Math.ceil(lateEnd / FIVE) * FIVE;
    if (to - from <= ONE_TIME_WITHIN) {
      from = to = Math.round((from + to) / 2 / FIVE) * FIVE;
    }
  }
  const times = { ahead, from: from === null ? null : iso(from), to: to === null ? null : iso(to), offline, quiet_minutes: quiet };

  if (!started) {
    return result("not_started", { ...times, starts_at: startsAt === null ? null : iso(Math.round(startsAt / FIVE) * FIVE) });
  }
  if (waitingBefore.length === 0) {
    return result("next", times);
  }
  return result(ahead <= input.near_at ? "near" : "waiting", times);
}
