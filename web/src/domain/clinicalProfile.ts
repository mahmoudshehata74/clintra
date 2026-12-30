import type { Patient } from "../db/types";
import type { ClinicDay } from "./time";

/** "حمل" is asked from this age to this one, both included (docs/design-phase-2-4.md's P5). */
export const PREGNANCY_MIN_AGE = 12;
export const PREGNANCY_MAX_AGE = 55;

/**
 * Whether the visit asks "حمل": the patient is recorded female, and aged 12
 * to 55 (by birth year, as the app counts ages) or of unknown age. Anyone
 * else — a man, a patient whose sex is not recorded, a child, an older
 * woman — is not asked.
 */
export function asksPregnancy(patient: Pick<Patient, "gender" | "birth_year"> | undefined, today: ClinicDay): boolean {
  if (patient?.gender !== "female") {
    return false;
  }
  if (patient.birth_year === null) {
    return true;
  }
  const age = Number(today.slice(0, 4)) - patient.birth_year;
  return age >= PREGNANCY_MIN_AGE && age <= PREGNANCY_MAX_AGE;
}

/** A clinical profile's limits; the server holds the same (SyncableTables). */
export const PROFILE_MAX_ALLERGIES = 20;
export const PROFILE_MAX_CONDITIONS = 20;
export const PROFILE_MAX_MEDICATIONS = 30;
export const PROFILE_TEXT_MAX_LENGTH = 200;

/** A list as stored: each entry trimmed, empty ones left out, a repeat (case-blind) kept once. */
export function cleanList(entries: readonly string[]): string[] {
  const seen = new Set<string>();
  const kept: string[] = [];
  for (const entry of entries) {
    const trimmed = entry.trim();
    const key = trimmed.toLowerCase();
    if (trimmed !== "" && !seen.has(key)) {
      seen.add(key);
      kept.push(trimmed);
    }
  }
  return kept;
}

/** The strip under the patient's header, and above the drug form (screen 23's `.clin`). */
export type ClinicalStripState =
  /** No profile, or one that never recorded allergies: "مش متسجّل حساسية". */
  | "unrecorded"
  /** "مفيش حساسية معروفة". */
  | "none_known"
  /** Allergies recorded: the strip is red. */
  | "allergies";

export interface ClinicalStrip {
  state: ClinicalStripState;
  allergies: string[];
  conditions: string[];
  medications: { name: string; dose: string | null }[];
}

/**
 * What the strip shows for a profile, or for none: "never recorded" is not
 * "no known allergies" — a patient with no profile, or one saved with no
 * allergy and without ticking "مفيش حساسية معروفة", reads as unrecorded.
 */
export function clinicalStrip(
  profile: { allergies: readonly string[]; no_known_allergies: boolean; chronic_conditions: readonly string[]; current_medications: readonly { name: string; dose: string | null }[] } | undefined,
): ClinicalStrip {
  if (!profile) {
    return { state: "unrecorded", allergies: [], conditions: [], medications: [] };
  }
  const state: ClinicalStripState = profile.allergies.length > 0 ? "allergies" : profile.no_known_allergies ? "none_known" : "unrecorded";
  return {
    state,
    allergies: [...profile.allergies],
    conditions: [...profile.chronic_conditions],
    medications: profile.current_medications.map((medication) => ({ name: medication.name, dose: medication.dose })),
  };
}
