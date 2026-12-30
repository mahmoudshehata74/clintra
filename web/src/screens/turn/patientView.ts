import { twelveHourTime } from "../../domain/messageTemplates";
import { clockTimeInCairo } from "../../domain/time";
import type { TurnResult } from "../../domain/turn";

/**
 * What the patient's page shows for a turn (screen 33), as the device draws it
 * in "شوف اللي المريض بيشوفه": the same states and words as the API's
 * App\Support\Turn\TurnPage, from the same rule. The device's own data is
 * fresh by definition, so it always reads "اتحدّثت دلوقتي".
 */
export interface PatientView {
  /** "قدامك" over the number, or a big line instead. */
  ahead: number | null;
  aheadNear: boolean;
  big: string | null;
  bigTone: "near" | "go" | "plain";
  dots: number;
  eta: string | null;
  line: string | null;
  phoneLine: string | null;
  buttons: { label: string; outline: boolean }[];
  fresh: string | null;
  /** Said after the freshness line, before the clinic's phone (only with a phone). */
  freshCall: string | null;
}

/** A late doctor is said from this many minutes of declared delay. */
const LATE_FROM_MINUTES = 15;

function eta(turn: TurnResult): string | null {
  if (turn.from === null || turn.to === null) {
    return null;
  }
  const from = twelveHourTime(clockTimeInCairo(turn.from));
  const to = twelveHourTime(clockTimeInCairo(turn.to));
  if (from === to) {
    return `دورك حوالي ${from}`;
  }
  const suffix = to.slice(-2);
  return `دورك بين ${from.endsWith(suffix) ? from.slice(0, -2) : from} و ${to}`;
}

export function patientView(turn: TurnResult, mine: { arrived: boolean; scheduledAt: string | null; onWay: boolean }, clinicName: string): PatientView {
  const lateNote = turn.late_minutes >= LATE_FROM_MINUTES ? `الدكتور متأخر حوالي ${turn.late_minutes} دقيقة. متستعجلش.` : null;
  const postpone = { label: "عايز أأجّل", outline: true };
  const moving = mine.onWay ? [] : [{ label: "أنا في الطريق", outline: false }];
  const base: PatientView = {
    ahead: null, aheadNear: false, big: null, bigTone: "plain", dots: 0, eta: null, line: null, phoneLine: null, buttons: [],
    fresh: "اتحدّثت دلوقتي", freshCall: null,
    // The queue has not moved for a while: the count stands, without a time, and the freshness line says so.
    ...(turn.quiet_minutes === null ? {} : { fresh: `آخر حركة في الدور من ${turn.quiet_minutes} دقيقة.`, freshCall: "لو قلقان اتصل: " }),
  };
  switch (turn.state) {
    case "not_started":
      if (turn.offline) {
        // Every device of the clinic off before the session: no count (it may be old) and no freshness line.
        return {
          ...base, big: turn.number !== null ? `نمرتك ${turn.number}` : mine.scheduledAt !== null ? `ميعادك ${twelveHourTime(clockTimeInCairo(mine.scheduledAt))}` : null,
          eta: turn.starts_at === null ? null : `الدكتور بيبدأ حوالي ${twelveHourTime(clockTimeInCairo(turn.starts_at))}`,
          line: lateNote ?? "متنزلش دلوقتي.", buttons: [postpone], fresh: null, freshCall: null,
        };
      }
      if (turn.quiet_minutes !== null) {
        // Past the start with nothing moving: the count, and neither a start time already gone nor "don't come yet".
        return {
          ...base, ahead: turn.ahead, dots: turn.ahead,
          line: lateNote ?? (turn.number !== null ? `نمرتك ${turn.number}.` : mine.scheduledAt !== null ? `ميعادك ${twelveHourTime(clockTimeInCairo(mine.scheduledAt))}.` : null),
          buttons: [...moving, postpone],
        };
      }
      return {
        ...base, ahead: turn.ahead, dots: turn.ahead,
        eta: turn.starts_at === null ? null : `الدكتور بيبدأ حوالي ${twelveHourTime(clockTimeInCairo(turn.starts_at))}`,
        line: lateNote ?? (turn.number !== null ? `نمرتك ${turn.number}. متنزلش دلوقتي.`
          : mine.scheduledAt !== null ? `ميعادك ${twelveHourTime(clockTimeInCairo(mine.scheduledAt))}. متنزلش دلوقتي.` : "متنزلش دلوقتي."),
        buttons: [postpone],
      };
    case "waiting":
      return { ...base, ahead: turn.ahead, dots: turn.ahead, eta: eta(turn), line: lateNote ?? "الأرقام تقريبية وبتتغيّر مع كل كشف.", buttons: [...moving, postpone] };
    case "near":
      return {
        ...base, ahead: turn.ahead, aheadNear: true, dots: turn.ahead, eta: eta(turn),
        line: mine.arrived ? "دورك قرّب." : "دورك قرّب، اتحرك دلوقتي.", buttons: mine.arrived ? [postpone] : [...moving, postpone],
      };
    case "next":
      return {
        ...base, big: "إنت اللي بعده", bigTone: "near", dots: Math.min(1, turn.ahead),
        line: mine.arrived ? "خليك جنب باب الكشف." : null, phoneLine: mine.arrived ? null : "لو لسه ماوصلتش، كلّم العيادة: ",
        buttons: [{ label: "مش هلحق", outline: true }],
      };
    case "your_turn":
      return { ...base, big: "دورك دلوقتي", bigTone: "go", line: "اتفضل ادخل للدكتور." };
    case "passed":
      return { ...base, big: "دورك عدّى", phoneLine: "تعالى دلوقتي وبلّغ الاستقبال أول ما توصل، أو اتصل: ", buttons: [postpone] };
    case "done":
      return { ...base, big: "زيارتك خلصت", bigTone: "go", line: "ألف سلامة عليك.", fresh: clinicName };
    case "stale":
      return { ...base, big: "مفيش تحديث من العيادة", phoneLine: "اتصل اطمّن على دورك: " };
    default:
      return { ...base, big: "اللينك ده خلص", fresh: null };
  }
}
