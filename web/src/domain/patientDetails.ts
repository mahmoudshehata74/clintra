/** A patient's recorded sex (patients.gender): unknown is null. */
export const PatientGender = {
  Male: "male",
  Female: "female",
} as const;
export type PatientGender = (typeof PatientGender)[keyof typeof PatientGender];

const EARLIEST_BIRTH_YEAR = 1900;

/**
 * A typed birth year: empty is unknown (null); otherwise four digits, Latin
 * or Arabic-Indic, from 1900 to this year. Undefined when it is not one.
 */
export function parseBirthYear(text: string, thisYear: number): number | null | undefined {
  const trimmed = text.trim().replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x0660));
  if (trimmed === "") {
    return null;
  }
  if (!/^\d{4}$/.test(trimmed)) {
    return undefined;
  }
  const year = Number(trimmed);
  return year >= EARLIEST_BIRTH_YEAR && year <= thisYear ? year : undefined;
}
