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
}

const MINUTE = 60_000;
const FIVE = 5 * MINUTE;
const HOLDS_PLACE = new Set(["booked", "confirmed", "arrived"]);
const NOT_ARRIVED = new Set(["booked", "confirmed"]);
const CALLED = new Set(["in_room", "completed"]);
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
/** A range this short or shorter is one time ("حوالي"). */
const ONE_TIME_WITHIN = 10 * MINUTE;

const ms = (instant: string): number => new Date(instant).getTime();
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

export function computeTurn(input: TurnInput): TurnResult {
  const now = ms(input.now);
  const visits = input.visits;
  const mine = visits[input.mine] as TurnVisit | undefined;
  const number = input.mode === "queue" && mine ? mine.position : null;
  const late = Math.max(0, input.delay_minutes);
  const result = (state: TurnState, extra: Partial<TurnResult> = {}): TurnResult => ({
    state, number, ahead: 0, from: null, to: null, late_minutes: late, starts_at: null, ...extra,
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
  if (syncAge > STALE_AFTER_MINUTES) {
    return result("stale");
  }

  const order = callOrder(input.mode, visits);
  const myRank = order.indexOf(input.mine);
  const before = order.slice(0, myRank).map((index) => visits[index]);
  const after = order.slice(myRank + 1).map((index) => visits[index]);
  const inRoom = visits.filter((visit, index) => index !== input.mine && visit.status === "in_room");
  const lapsed = (visit: TurnVisit): boolean =>
    input.mode === "slots" &&
    NOT_ARRIVED.has(visit.status) &&
    visit.scheduled_at !== null &&
    now > ms(visit.scheduled_at) + SLOT_GRACE_MINUTES * MINUTE;
  const waitingBefore = before.filter((visit) => HOLDS_PLACE.has(visit.status) && !lapsed(visit));
  const ahead = inRoom.length + waitingBefore.length;

  // Someone after them was called while they had not arrived (in slots mode, called at or after their own time:
  // a later patient taken early is not a turn passed).
  const passed =
    NOT_ARRIVED.has(mine.status) &&
    after.some(
      (visit) =>
        CALLED.has(visit.status) &&
        (input.mode === "queue" ||
          mine.scheduled_at === null ||
          (visit.started_at !== null && ms(visit.started_at) >= ms(mine.scheduled_at))),
    );
  if (passed) {
    return result("passed", { ahead });
  }

  // The doctor has started once any visit of the day was called, even one cancelled in the room since.
  const started = visits.some((visit) => visit.started_at !== null);
  const startsAt = input.session_start === null ? null : ms(input.session_start) + late * MINUTE;
  const base = started || startsAt === null ? now : Math.max(now, startsAt);

  let from: number | null = null;
  let to: number | null = null;
  const medianMinutes = turnMedian(input);
  if (medianMinutes !== null && syncAge <= NO_TIME_AFTER_MINUTES) {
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
  const times = { ahead, from: from === null ? null : iso(from), to: to === null ? null : iso(to) };

  if (!started) {
    return result("not_started", { ...times, starts_at: startsAt === null ? null : iso(Math.round(startsAt / FIVE) * FIVE) });
  }
  if (waitingBefore.length === 0) {
    return result("next", times);
  }
  return result(ahead <= input.near_at ? "near" : "waiting", times);
}
