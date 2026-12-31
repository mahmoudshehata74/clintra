import { calendarDayInCairo, clinicDay, clockTimeInCairo, isAfterMidnight, type ClinicDay, type Instant } from "./time";

// Long Arabic dates written the way the prototype writes them — no comma
// after the weekday ("الاثنين 7 سبتمبر", "الثلاثاء 8 سبتمبر 2026"), Latin
// digits. Built from the formatter's parts: its own pattern puts "،" after
// the weekday.
const LONG_DATE_FORMATTER = new Intl.DateTimeFormat("ar-EG-u-nu-latn", {
  timeZone: "Africa/Cairo",
  weekday: "long",
  day: "numeric",
  month: "long",
  year: "numeric",
});

interface LongDateParts {
  weekday: string;
  day: string;
  month: string;
  year: string;
}

function longDateParts(day: ClinicDay): LongDateParts {
  const [year, month, date] = day.split("-").map(Number);
  // Noon UTC: never across a date boundary in Africa/Cairo.
  const parts = LONG_DATE_FORMATTER.formatToParts(new Date(Date.UTC(year, month - 1, date, 12)));
  const value = (type: Intl.DateTimeFormatPartTypes) => parts.find((part) => part.type === type)?.value ?? "";
  return { weekday: value("weekday"), day: value("day"), month: value("month"), year: value("year") };
}

/** "7 سبتمبر" */
export function formatDayMonthName(day: ClinicDay): string {
  const parts = longDateParts(day);
  return `${parts.day} ${parts.month}`;
}

/** "الاثنين 7 سبتمبر" */
export function formatWeekdayDayMonth(day: ClinicDay): string {
  const parts = longDateParts(day);
  return `${parts.weekday} ${parts.day} ${parts.month}`;
}

/** "الثلاثاء 8 سبتمبر 2026" */
export function formatWeekdayFullDate(day: ClinicDay): string {
  const parts = longDateParts(day);
  return `${parts.weekday} ${parts.day} ${parts.month} ${parts.year}`;
}

/**
 * For 00:30 on Friday: "الجمعة 12:30 بعد نص الليل (ليلة الخميس على الجمعة)".
 * The night names both weekdays. Null outside 00:00 to 05:59.
 * App\Support\CairoText::afterMidnight writes the same.
 */
export function afterMidnightText(instant: Instant): string | null {
  const time = afterMidnightTime(instant);
  return time === null ? null : `${longDateParts(calendarDayInCairo(instant)).weekday} ${time}`;
}

/** The time part of afterMidnightText, or null outside 00:00 to 05:59. */
export function afterMidnightTime(instant: Instant): string | null {
  const time = clockTimeInCairo(instant);
  if (!isAfterMidnight(time)) {
    return null;
  }
  const [hour, minute] = time.split(":").map(Number);
  const clinicWeekday = longDateParts(clinicDay(instant)).weekday;
  const calendarWeekday = longDateParts(calendarDayInCairo(instant)).weekday;
  return `${hour === 0 ? 12 : hour}:${String(minute).padStart(2, "0")} بعد نص الليل (ليلة ${clinicWeekday} على ${calendarWeekday})`;
}
