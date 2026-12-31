import { cairoYear } from "../../domain/time";
import { parseBirthYear, type PatientGender } from "../../domain/patientDetails";
import { normalizeEgyptianPhone } from "../../domain/phone";
import { dayScreenStrings } from "./strings";

export interface NewPatientFormState {
  fullName: string;
  phone: string;
  /** "من غير رقم": when true the phone field is disabled and ignored. */
  phoneOmitted: boolean;
  /** النوع, optional. */
  gender: PatientGender | null;
  /** سنة الميلاد as typed, optional. */
  birthYear: string;
}

export type NewPatientValidation =
  | { ok: true; fullName: string; phone: string | null; gender: PatientGender | null; birthYear: number | null }
  | { ok: false; nameError: string | null; phoneError: string | null; birthYearError: string | null };

/**
 * Validates the new-patient form: the name is required (after trimming), and
 * the phone — only when "من غير رقم" is not active and something was typed —
 * must normalise cleanly; a birth year, when typed, is four digits from 1900
 * to this year. Each field reports its own problem; nothing here writes
 * anything, it only decides whether the caller may proceed to write.
 */
export function validateNewPatientForm(
  state: NewPatientFormState,
  // The Cairo calendar year, as the API checks it (a birth year is calendar, START-5), not the device's own.
  thisYear: number = cairoYear(new Date().toISOString()),
): NewPatientValidation {
  const trimmedName = state.fullName.trim();
  const nameError = trimmedName ? null : dayScreenStrings.newPatientNameRequiredError;

  let phone: string | null = null;
  let phoneError: string | null = null;
  if (!state.phoneOmitted && state.phone.trim()) {
    const result = normalizeEgyptianPhone(state.phone);
    if (result.ok) {
      phone = result.value;
    } else {
      phoneError = dayScreenStrings.newPatientPhoneInvalidError;
    }
  }

  const birthYear = parseBirthYear(state.birthYear, thisYear);
  const birthYearError = birthYear === undefined ? dayScreenStrings.newPatientBirthYearInvalidError : null;

  if (nameError || phoneError || birthYear === undefined) {
    return { ok: false, nameError, phoneError, birthYearError };
  }

  return { ok: true, fullName: trimmedName, phone, gender: state.gender, birthYear };
}

export interface NewPatientFormSeed {
  fullName: string;
  phone: string;
}

/**
 * Seeds the new-patient form from whatever the assistant already typed into
 * search: if it normalises as an Egyptian phone number, it seeds the phone
 * field; otherwise (including when it looks like neither a name nor a phone)
 * it seeds the name field, leaving the phone empty.
 */
export function seedNewPatientFormFromQuery(query: string): NewPatientFormSeed {
  const trimmed = query.trim();
  if (trimmed && normalizeEgyptianPhone(trimmed).ok) {
    return { fullName: "", phone: trimmed };
  }
  return { fullName: trimmed, phone: "" };
}
