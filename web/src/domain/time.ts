/**
 * A date, formatted "YYYY-MM-DD". Most often a clinic day (clinicDay below:
 * the clinic's day ends at 06:00 Cairo, not at midnight); sometimes a plain
 * Cairo calendar date (calendarDayInCairo), as docs/clinic-day.md says.
 */
export type ClinicDay = string;

/** A 24-hour clock time, formatted "HH:MM". */
export type ClockTime = string;

/** An instant in time, as an ISO 8601 UTC string. */
export type Instant = string;

const CAIRO_DATE_FORMATTER = new Intl.DateTimeFormat("en-CA", {
  timeZone: "Africa/Cairo",
  year: "numeric",
  month: "2-digit",
  day: "2-digit",
});

const CAIRO_TIME_FORMATTER = new Intl.DateTimeFormat("en-GB", {
  timeZone: "Africa/Cairo",
  hour: "2-digit",
  minute: "2-digit",
  hour12: false,
});

// "-u-nu-latn" keeps Arabic weekday/month names from ar-EG while forcing
// Western digits for the day number, matching the Western digits used
// elsewhere on screen (clock times, money, phone numbers).
const CAIRO_DISPLAY_DATE_FORMATTER = new Intl.DateTimeFormat("ar-EG-u-nu-latn", {
  timeZone: "Africa/Cairo",
  weekday: "long",
  day: "numeric",
  month: "long",
});

// Africa/Cairo observes DST (Egypt reinstated it in 2023: UTC+2 in winter,
// UTC+3 in summer), so its offset cannot be hardcoded — it must be read from
// the timezone database for the specific instant in question.
const CAIRO_INSTANT_FORMATTER = new Intl.DateTimeFormat("en-CA", {
  timeZone: "Africa/Cairo",
  year: "numeric",
  month: "2-digit",
  day: "2-digit",
  hour: "2-digit",
  minute: "2-digit",
  second: "2-digit",
  hour12: false,
});

function partValue(parts: Intl.DateTimeFormatPart[], type: string): string {
  return parts.find((part) => part.type === type)?.value ?? "00";
}

/** Africa/Cairo's UTC offset, in minutes, at the given instant. */
function cairoOffsetMinutes(instant: Date): number {
  const parts = CAIRO_INSTANT_FORMATTER.formatToParts(instant);
  const wallClockAsUtc = Date.UTC(
    Number(partValue(parts, "year")),
    Number(partValue(parts, "month")) - 1,
    Number(partValue(parts, "day")),
    Number(partValue(parts, "hour")),
    Number(partValue(parts, "minute")),
    Number(partValue(parts, "second")),
  );
  return (wallClockAsUtc - instant.getTime()) / 60_000;
}

/**
 * The Cairo calendar date of an instant (default: now) — midnight to
 * midnight. Only for what really is calendar: birth years, invoice and
 * prescription numbering years, printed dates, the earliest date a person may
 * pick, the platform's monthly figures. A clinic's "today" is clinicDay.
 */
export function calendarDayInCairo(now: Date | Instant = new Date()): ClinicDay {
  const parts = CAIRO_DATE_FORMATTER.formatToParts(typeof now === "string" ? new Date(now) : now);
  return `${partValue(parts, "year")}-${partValue(parts, "month")}-${partValue(parts, "day")}`;
}

/**
 * The hour, on the Cairo wall clock, at which a clinic day ends and the next
 * begins (START-5): an evening clinic working until 01:00 is still on its
 * evening's day. Held with the API (App\Support\ClinicDay, SQL clinic_day())
 * by contract/clinic-day-cases.json.
 */
export const CLINIC_DAY_ENDS_AT: ClockTime = "06:00";
const CLINIC_DAY_ENDS_AT_MINUTES = 6 * 60;
const MINUTES_PER_DAY = 24 * 60;

/**
 * The clinic day an instant (default: now) belongs to: its Cairo calendar
 * date, or the date before when the Cairo clock reads 00:00 to 05:59. On the
 * wall clock, not "6 hours earlier": on the night the clocks change, 06:00
 * still starts the day.
 */
export function clinicDay(now: Date | Instant = new Date()): ClinicDay {
  const instant = typeof now === "string" ? new Date(now) : now;
  const parts = CAIRO_INSTANT_FORMATTER.formatToParts(instant);
  const day = `${partValue(parts, "year")}-${partValue(parts, "month")}-${partValue(parts, "day")}`;
  // Intl may write midnight as "24" with hour12: false.
  const hour = Number(partValue(parts, "hour")) % 24;
  return hour < CLINIC_DAY_ENDS_AT_MINUTES / 60 ? addDaysToClinicDay(day, -1) : day;
}

/** Minutes after the clinic day's start (06:00) of a clock time: 06:00 is 0, 23:30 is 1050, 00:30 is 1110. */
export function clinicMinutes(time: ClockTime): number {
  const [hour, minute] = time.split(":").map(Number);
  return (hour * 60 + minute - CLINIC_DAY_ENDS_AT_MINUTES + MINUTES_PER_DAY) % MINUTES_PER_DAY;
}

/** The clock time some minutes after the clinic day's start: the inverse of clinicMinutes (1440 is 06:00 again). */
export function clockTimeOfClinicMinutes(minutes: number): ClockTime {
  const wall = (minutes + CLINIC_DAY_ENDS_AT_MINUTES) % MINUTES_PER_DAY;
  return `${String(Math.floor(wall / 60)).padStart(2, "0")}:${String(wall % 60).padStart(2, "0")}`;
}

/** Orders clock times as a clinic day runs: 06:00 first, 23:30 before 00:30, 05:59 last. */
export function compareClinicTimes(a: ClockTime, b: ClockTime): number {
  return clinicMinutes(a) - clinicMinutes(b);
}

/** Whether a clock time is after midnight on the clinic day: 00:00 to 05:59, the next calendar morning. */
export function isAfterMidnight(time: ClockTime): boolean {
  return clinicMinutes(time) >= MINUTES_PER_DAY - CLINIC_DAY_ENDS_AT_MINUTES;
}

/**
 * A session's start and end as minutes after its clinic day's start, or null
 * when the hours are refused. An end before the start means the next
 * morning, up to 06:00 (which is 1440); an end equal to the start is refused,
 * and so is a session that would run past 06:00.
 */
export function sessionMinutes(start: ClockTime, end: ClockTime): { start: number; end: number } | null {
  if (clinicMinutes(start) === clinicMinutes(end)) {
    return null;
  }
  const from = clinicMinutes(start);
  const to = clinicMinutes(end) === 0 ? MINUTES_PER_DAY : clinicMinutes(end);
  return to > from ? { start: from, end: to } : null;
}

/** Whether two sessions of one clinic day overlap (touching is not overlapping). A refused session overlaps nothing. */
export function sessionsOverlap(
  a: { start_time: ClockTime; end_time: ClockTime },
  b: { start_time: ClockTime; end_time: ClockTime },
): boolean {
  const first = sessionMinutes(a.start_time, a.end_time);
  const second = sessionMinutes(b.start_time, b.end_time);
  return first !== null && second !== null && first.start < second.end && second.start < first.end;
}

/**
 * The real instant of a clock time on a clinic day: 00:00 to 05:59 are on
 * the next calendar date. A visit's scheduled_at is this instant.
 */
export function clinicInstant(day: ClinicDay, time: ClockTime): Instant {
  return cairoInstant(isAfterMidnight(time) ? addDaysToClinicDay(day, 1) : day, time);
}

/** The instant a session ends on a clinic day: an end of 06:00 is the next morning's. */
export function sessionEndInstant(day: ClinicDay, end: ClockTime): Instant {
  return clinicMinutes(end) === 0 ? clinicDayEnd(day) : clinicInstant(day, end);
}

/** The first instant of a clinic day (its 06:00). */
export function clinicDayStart(day: ClinicDay): Instant {
  return cairoInstant(day, CLINIC_DAY_ENDS_AT);
}

/** The first instant after a clinic day (the next day's 06:00). */
export function clinicDayEnd(day: ClinicDay): Instant {
  return cairoInstant(addDaysToClinicDay(day, 1), CLINIC_DAY_ENDS_AT);
}

/**
 * The calendar year an instant falls on in Africa/Cairo — not UTC, so an
 * instant shortly after midnight UTC on January 1st that is still December
 * 31st in Cairo (or the reverse, near the other end of the day) lands in the
 * correct local year. Used to bucket invoice numbering per calendar year.
 */
export function cairoYear(instant: Instant): number {
  return Number(calendarDayInCairo(instant).slice(0, 4));
}

/** Whether a "YYYY-MM-DD" string names a real date (no 2026-02-30). Calendar math only. */
export function isValidDay(value: string): value is ClinicDay {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
    return false;
  }
  const [year, month, date] = value.split("-").map(Number);
  const parsed = new Date(Date.UTC(year, month - 1, date));
  return parsed.getUTCFullYear() === year && parsed.getUTCMonth() === month - 1 && parsed.getUTCDate() === date;
}

/** The weekday (0 = Sunday .. 6 = Saturday) of a clinic day. Calendar math only, no timezone conversion needed. */
export function weekdayOf(day: ClinicDay): number {
  const [year, month, date] = day.split("-").map(Number);
  return new Date(Date.UTC(year, month - 1, date)).getUTCDay();
}

/**
 * The most recent clinic day on or before `day` that falls on `targetWeekday`
 * (0 = Sunday .. 6 = Saturday). Deterministic given its inputs — used to pin
 * seed data to a fixed weekday regardless of which day the seed happens to
 * run on. Calendar math only, no timezone conversion needed.
 */
export function mostRecentWeekdayOnOrBefore(day: ClinicDay, targetWeekday: number): ClinicDay {
  const [year, month, date] = day.split("-").map(Number);
  const result = new Date(Date.UTC(year, month - 1, date));
  const daysBack = (result.getUTCDay() - targetWeekday + 7) % 7;
  result.setUTCDate(result.getUTCDate() - daysBack);
  const resultYear = result.getUTCFullYear();
  const resultMonth = String(result.getUTCMonth() + 1).padStart(2, "0");
  const resultDate = String(result.getUTCDate()).padStart(2, "0");
  return `${resultYear}-${resultMonth}-${resultDate}`;
}

/** The clinic day `days` calendar days after the given one (days may be negative). Calendar math only, no timezone conversion needed. */
export function addDaysToClinicDay(day: ClinicDay, days: number): ClinicDay {
  const [year, month, date] = day.split("-").map(Number);
  const result = new Date(Date.UTC(year, month - 1, date + days));
  const resultYear = result.getUTCFullYear();
  const resultMonth = String(result.getUTCMonth() + 1).padStart(2, "0");
  const resultDate = String(result.getUTCDate()).padStart(2, "0");
  return `${resultYear}-${resultMonth}-${resultDate}`;
}

/** The Africa/Cairo clock time ("HH:MM") an instant falls on. */
export function clockTimeInCairo(instant: Instant): ClockTime {
  const parts = CAIRO_TIME_FORMATTER.formatToParts(new Date(instant));
  return `${partValue(parts, "hour")}:${partValue(parts, "minute")}`;
}

/**
 * The UTC instant of a Cairo calendar date and wall-clock time. On the clock
 * changes, a time that does not exist (spring, 00:00 to 00:59) reads as the
 * hour after, and one that happens twice (autumn, 23:00 to 23:59) as the
 * second, as PHP and Postgres read them. A clinic day's time is clinicInstant.
 */
export function cairoInstant(day: ClinicDay, time: ClockTime): Instant {
  const naiveUtc = new Date(`${day}T${time}:00Z`);
  // The offset at the naive instant can be the wrong side of a change made
  // within the offset's own hours; the offset at the first guess is not.
  const guess = naiveUtc.getTime() - cairoOffsetMinutes(naiveUtc) * 60_000;
  const offsetMinutes = cairoOffsetMinutes(new Date(guess));
  return new Date(naiveUtc.getTime() - offsetMinutes * 60_000).toISOString();
}

function cairoDisplayDateParts(day: ClinicDay): Intl.DateTimeFormatPart[] {
  const [year, month, date] = day.split("-").map(Number);
  return CAIRO_DISPLAY_DATE_FORMATTER.formatToParts(new Date(Date.UTC(year, month - 1, date, 12)));
}

/** A clinic day formatted the way an Egyptian clinic assistant reads a date: Arabic weekday, day number, Arabic month. */
export function formatCairoDisplayDate(day: ClinicDay): string {
  return cairoDisplayDateParts(day)
    .map((part) => part.value)
    .join("");
}

/**
 * The same display date, split into parts so the caller can isolate the
 * numeric day part (a Latin digit run) from the surrounding Arabic weekday
 * and month names, instead of forcing the whole string left-to-right.
 */
export function formatCairoDisplayDateParts(day: ClinicDay): readonly Intl.DateTimeFormatPart[] {
  return cairoDisplayDateParts(day);
}
