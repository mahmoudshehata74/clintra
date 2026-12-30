import { arabicCount } from "../../domain/arabicText";
import { isBookable, ProposalStatus, type Proposal } from "../../domain/bookAllPlanner";
import { generateSlotTimes } from "../../domain/schedule";
import { scheduleOnDate } from "../../domain/scheduleExceptions";
import { formatSlashDayMonth } from "../../domain/slashDate";
import { weekdayOf, type ClinicDay, type ClockTime } from "../../domain/time";
import type { Schedule, ScheduleException } from "../../db/types";
import { bookAllStrings as B } from "./strings";

/** A row's `.tag`: its tone and words. */
export interface BookAllTag {
  tone: "ok" | "warn" | "bad";
  text: string;
}

/** "5:30" style: the app's 24-hour clock without a leading zero ("17:30", "9:00"). */
function shortClock(time: ClockTime): string {
  return time.replace(/^0/, "");
}

/** `.ses b`: "التلات 29 / 12 · 17:30", or the weekday and day alone on a queue or closed day. */
export function proposalWhen(proposal: Pick<Proposal, "day" | "time">): string {
  if (proposal.day === null) {
    return "";
  }
  const day = `${B.weekdays[weekdayOf(proposal.day)]} ${formatSlashDayMonth(proposal.day)}`;
  return proposal.time === null ? day : `${day} · ${shortClock(proposal.time)}`;
}

/**
 * The row's tag: "فاضي" (or "في الطابور"), the asked time moved ("17:30
 * محجوز، ده أقرب ميعاد", or off the grid), the closure's reason, a full day,
 * nothing within the horizon, or left out by the doctor.
 */
export function proposalTag(proposal: Proposal, slotTimes: readonly ClockTime[], leftOut: boolean): BookAllTag {
  if (leftOut) {
    return { tone: "bad", text: B.leftOut };
  }
  switch (proposal.status) {
    case ProposalStatus.Free:
      return { tone: "ok", text: proposal.time === null ? B.inQueue : B.free };
    case ProposalStatus.Moved: {
      const asked = proposal.requestedTime!;
      const why = slotTimes.includes(asked) ? B.takenSuffix : B.offGridSuffix;
      return { tone: "warn", text: `${shortClock(asked)} ${why}` };
    }
    case ProposalStatus.Closed:
      return { tone: "bad", text: proposal.reason ?? B.closedNoReason };
    case ProposalStatus.Full:
      return { tone: "bad", text: B.full };
    default:
      return { tone: "bad", text: B.beyond };
  }
}

/** The slot times the plan's branch has on a day (empty on a closed or queue day). */
export function slotTimesOn(
  schedules: readonly Schedule[],
  exceptions: readonly ScheduleException[],
  practitionerId: string,
  locationId: string,
  day: ClinicDay | null,
): ClockTime[] {
  if (day === null) {
    return [];
  }
  const schedule = scheduleOnDate(schedules.filter((row) => row.location_id === locationId), exceptions, practitionerId, day);
  return schedule ? generateSlotTimes(schedule) : [];
}

/** The proposals "احجز N جلسات" books: bookable and not left out. */
export function chosenProposals(proposals: readonly Proposal[], leftOut: ReadonlySet<string>): Proposal[] {
  return proposals.filter((proposal) => isBookable(proposal) && !leftOut.has(proposal.itemId));
}

/** "احجز 4 جلسات" */
export function bookButtonLabel(count: number): string {
  const { numeral, words } = arabicCount(count, { one: B.sessionOne, two: B.sessionTwo, few: B.sessionFew, many: B.sessionMany });
  return `${B.bookPrefix} ${numeral === null ? words : `${numeral} ${words}`}`;
}
