/**
 * A drug line's duration as a number (docs/design-phase-2-4.md, P3): what
 * the doctor types or picks stays the printed text, and this reads the
 * number of days from it for the "run out" check (P8). Only the common forms
 * are read — a number and a unit in Arabic or English ("7 أيام", "10 days"),
 * a unit alone or in the dual ("شهر", "أسبوعين") — a month counting as 30
 * days; "مستمر" is ongoing. Anything else, or a number outside 1 to 730
 * days, reads as no number.
 */

export interface RxDuration {
  /** 1 to 730, or null. */
  days: number | null;
  /** "مستمر": no end, so no days. */
  ongoing: boolean;
}

/** The longest duration a drug line holds as a number (prescription_items.duration_days). */
export const MAX_DURATION_DAYS = 730;

const NONE: RxDuration = { days: null, ongoing: false };

const ONGOING_WORDS = new Set(["مستمر", "مستمرة", "ongoing", "continuous"]);

/** Each unit's words, in Arabic and English, and its days. */
const UNITS: readonly { words: readonly string[]; days: number }[] = [
  { words: ["يوم", "أيام", "ايام", "day", "days"], days: 1 },
  { words: ["أسبوع", "اسبوع", "أسابيع", "اسابيع", "week", "weeks"], days: 7 },
  { words: ["شهر", "شهور", "أشهر", "اشهر", "month", "months"], days: 30 },
];

/** A unit alone means one of it; its dual, two. */
const SINGLE_WORDS: Readonly<Record<string, number>> = {
  يوم: 1,
  يومين: 2,
  أسبوع: 7,
  اسبوع: 7,
  أسبوعين: 14,
  اسبوعين: 14,
  شهر: 30,
  شهرين: 60,
};

const ARABIC_INDIC_ZERO = 0x0660;

function normalise(text: string): string {
  return text
    .trim()
    .toLowerCase()
    .replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - ARABIC_INDIC_ZERO))
    .replace(/^لمدة\s+/, "")
    .replace(/\s+/g, " ");
}

function bounded(days: number): RxDuration {
  return days >= 1 && days <= MAX_DURATION_DAYS ? { days, ongoing: false } : NONE;
}

export function parseRxDuration(text: string | null | undefined): RxDuration {
  const value = normalise(text ?? "");
  if (value === "") {
    return NONE;
  }
  if (ONGOING_WORDS.has(value)) {
    return { days: null, ongoing: true };
  }
  const single = SINGLE_WORDS[value];
  if (single !== undefined) {
    return bounded(single);
  }
  const match = /^(\d{1,4}) (\S+)$/.exec(value);
  if (!match) {
    return NONE;
  }
  const unit = UNITS.find((candidate) => candidate.words.includes(match[2]));
  return unit ? bounded(Number(match[1]) * unit.days) : NONE;
}

/** The design's duration chips (screen 24): each fills the text, and so the number. */
export const DURATION_CHIPS: readonly ({ label: string } & RxDuration)[] = [
  { label: "3 أيام", days: 3, ongoing: false },
  { label: "5 أيام", days: 5, ongoing: false },
  { label: "أسبوع", days: 7, ongoing: false },
  { label: "أسبوعين", days: 14, ongoing: false },
  { label: "شهر", days: 30, ongoing: false },
  { label: "مستمر", days: null, ongoing: true },
];

/** The chip the field's text is, or null when the doctor typed something else. */
export function durationChipOf(text: string): string | null {
  const value = text.trim();
  return DURATION_CHIPS.find((chip) => chip.label === value)?.label ?? null;
}
