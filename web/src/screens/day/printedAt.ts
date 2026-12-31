import { formatDayMonthName } from "../../domain/displayDate";
import { calendarDayInCairo, clockTimeInCairo, type Instant } from "../../domain/time";
import { dayScreenStrings } from "./strings";

/** A printed page's `.print-foot` time: "طُبعت 7 سبتمبر 18:15" (the app's 24-hour clock). */
export function formatPrintedAt(instant: Instant): string {
  return `${dayScreenStrings.printedAtPrefix} ${formatDayMonthName(calendarDayInCairo(instant))} ${clockTimeInCairo(instant)}`;
}
