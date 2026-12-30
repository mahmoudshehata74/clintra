import {
  cleanList,
  PROFILE_MAX_ALLERGIES,
  PROFILE_MAX_CONDITIONS,
  PROFILE_MAX_MEDICATIONS,
  PROFILE_TEXT_MAX_LENGTH,
} from "../domain/clinicalProfile";
import { id } from "../domain/id";
import { resolveActingMembership } from "./actingMembership";
import type { ClintraDatabase } from "./database";
import { mutate } from "./mutate";
import { AuditAction, type PatientClinicalProfile, type ProfileMedication, type ReviewConsent } from "./types";

/** Every refusal saveClinicalProfile throws, as the error's message; each leaves nothing written. */
export const ClinicalProfileError = {
  PatientNotFound: "patient_not_found",
  /** Only a practitioner writes a clinical profile; the front desk neither reads nor writes it. */
  NotPractitioner: "clinical_profile_not_practitioner",
  /** "مفيش حساسية معروفة" with an allergy listed. */
  AllergiesConflict: "clinical_profile_allergies_conflict",
  TooMany: "clinical_profile_too_many",
  TooLong: "clinical_profile_too_long",
  /** The profile changed (another device's pull) after the editor opened on it. */
  Stale: "clinical_profile_stale",
} as const;

export interface ClinicalProfileInput {
  allergies: readonly string[];
  noKnownAllergies: boolean;
  chronicConditions: readonly string[];
  medications: readonly ProfileMedication[];
}

function cleanMedications(medications: readonly ProfileMedication[]): ProfileMedication[] {
  const seen = new Set<string>();
  const kept: ProfileMedication[] = [];
  for (const medication of medications) {
    const name = medication.name.trim();
    const dose = medication.dose?.trim() ?? "";
    const key = name.toLowerCase();
    if (name !== "" && !seen.has(key)) {
      seen.add(key);
      kept.push({ name, dose: dose === "" ? null : dose });
    }
  }
  return kept;
}

/**
 * Saves a patient's clinical profile (docs/design-phase-2-4.md, P5): creates
 * it on the first save, updates the same row after that, never deletes it.
 * Lists are cleaned (trimmed, empties left out, a repeat kept once) and held
 * to the server's bounds; "مفيش حساسية معروفة" and a listed allergy exclude
 * each other. Only a practitioner writes it — any practitioner of the clinic
 * who sees the patient. Writes nothing when the profile is unchanged.
 */
export async function saveClinicalProfile(
  db: ClintraDatabase,
  patientId: string,
  input: ClinicalProfileInput,
  /** The profile's rev when the editor opened on it, or null when there was none: a different one now refuses (Stale). */
  openedRev?: number | null,
): Promise<PatientClinicalProfile> {
  const actor = await resolveActingMembership(db);
  if (actor.practitioner_id === null) {
    throw new Error(ClinicalProfileError.NotPractitioner);
  }
  const allergies = cleanList(input.allergies);
  const conditions = cleanList(input.chronicConditions);
  const medications = cleanMedications(input.medications);
  if (input.noKnownAllergies && allergies.length > 0) {
    throw new Error(ClinicalProfileError.AllergiesConflict);
  }
  if (allergies.length > PROFILE_MAX_ALLERGIES || conditions.length > PROFILE_MAX_CONDITIONS || medications.length > PROFILE_MAX_MEDICATIONS) {
    throw new Error(ClinicalProfileError.TooMany);
  }
  const texts = [...allergies, ...conditions, ...medications.flatMap((medication) => [medication.name, medication.dose ?? ""])];
  if (texts.some((text) => text.length > PROFILE_TEXT_MAX_LENGTH)) {
    throw new Error(ClinicalProfileError.TooLong);
  }

  return db.transaction("rw", db.patients, db.patient_clinical_profiles, db.audit_log, db.sync_ops, async () => {
    const patient = await db.patients.get(patientId);
    if (!patient) {
      throw new Error(ClinicalProfileError.PatientNotFound);
    }
    const before = await db.patient_clinical_profiles.where("patient_id").equals(patientId).first();
    if (openedRev !== undefined && (before?.rev ?? null) !== openedRev) {
      throw new Error(ClinicalProfileError.Stale);
    }
    const fields = {
      allergies,
      no_known_allergies: input.noKnownAllergies,
      chronic_conditions: conditions,
      current_medications: medications,
    };
    if (before && JSON.stringify([before.allergies, before.no_known_allergies, before.chronic_conditions, before.current_medications])
      === JSON.stringify([fields.allergies, fields.no_known_allergies, fields.chronic_conditions, fields.current_medications])) {
      return before;
    }
    const after: PatientClinicalProfile = before
      ? { ...before, ...fields, updated_by: actor.id, updated_at: new Date().toISOString() }
      : { id: id(), org_id: patient.org_id, patient_id: patientId, ...fields, updated_by: actor.id, updated_at: new Date().toISOString(), rev: 1 };
    await mutate(db, {
      table: db.patient_clinical_profiles,
      entity: "patient_clinical_profiles",
      entityId: after.id,
      action: before ? AuditAction.Update : AuditAction.Create,
      before: before ?? null,
      after,
      actorMembershipId: actor.id,
      orgId: patient.org_id,
    });
    return after;
  });
}

/**
 * Records the patient's answer to the visit review (AI.md, "Flow" 2): "yes"
 * or "no" by the signed-in doctor, now — on the profile, created empty if
 * there is none, written like the rest of that row (synced, audited). The
 * same answer again writes nothing.
 */
export async function saveReviewConsent(db: ClintraDatabase, patientId: string, consent: ReviewConsent): Promise<PatientClinicalProfile> {
  const actor = await resolveActingMembership(db);
  if (actor.practitioner_id === null) {
    throw new Error(ClinicalProfileError.NotPractitioner);
  }
  return db.transaction("rw", db.patients, db.patient_clinical_profiles, db.audit_log, db.sync_ops, async () => {
    const patient = await db.patients.get(patientId);
    if (!patient) {
      throw new Error(ClinicalProfileError.PatientNotFound);
    }
    const before = await db.patient_clinical_profiles.where("patient_id").equals(patientId).first();
    if (before?.review_consent === consent) {
      return before;
    }
    const now = new Date().toISOString();
    const consentFields = { review_consent: consent, review_consent_by: actor.id, review_consent_at: now };
    const after: PatientClinicalProfile = before
      ? { ...before, ...consentFields, updated_by: actor.id, updated_at: now }
      : {
          id: id(), org_id: patient.org_id, patient_id: patientId, allergies: [], no_known_allergies: false, chronic_conditions: [],
          current_medications: [], ...consentFields, updated_by: actor.id, updated_at: now, rev: 1,
        };
    await mutate(db, {
      table: db.patient_clinical_profiles,
      entity: "patient_clinical_profiles",
      entityId: after.id,
      action: before ? AuditAction.Update : AuditAction.Create,
      before: before ?? null,
      after,
      actorMembershipId: actor.id,
      orgId: patient.org_id,
    });
    return after;
  });
}
