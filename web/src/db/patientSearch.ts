import { normalizeArabicText } from "../domain/arabicText";
import { isArchived } from "../domain/patientArchive";
import { normalizeEgyptianPhone } from "../domain/phone";
import { VisitStatus } from "../domain/visitStatus";
import type { ClintraDatabase } from "./database";
import type { ClinicDay, Patient } from "./types";

const MAX_RESULTS = 8;

export interface PatientSearchResult {
  patient: Patient;
  /** The most recent completed visit's date, or null if the patient has never completed one. */
  lastVisitDate: ClinicDay | null;
}

/**
 * Searches patients by full_name (substring, tashkeel- and case-insensitive)
 * and, separately, by phone number normalised the same way the number was
 * stored. An empty query returns no results — this never lists every
 * patient. Name matches are ranked by how early the query appears in the
 * name; phone matches follow. Capped to MAX_RESULTS. An archived patient
 * (db/patientArchive.ts) is left out unless `includeArchived` — the
 * patients screen's "إظهار المؤرشفين"; the booking sheet never asks for them.
 */
export async function searchPatients(
  db: ClintraDatabase,
  rawQuery: string,
  { includeArchived = false }: { includeArchived?: boolean } = {},
): Promise<PatientSearchResult[]> {
  const trimmed = rawQuery.trim();
  if (!trimmed) {
    return [];
  }

  const normalizedQuery = normalizeArabicText(trimmed);
  const phoneQuery = normalizeEgyptianPhone(trimmed);

  const patients = await db.patients.toArray();
  const matches = patients
    .filter((patient) => includeArchived || !isArchived(patient))
    .map((patient) => {
      const nameIndex = normalizeArabicText(patient.full_name).indexOf(normalizedQuery);
      const phoneMatches = phoneQuery.ok && patient.phone === phoneQuery.value;
      return { patient, nameIndex, phoneMatches };
    })
    .filter(({ nameIndex, phoneMatches }) => nameIndex >= 0 || phoneMatches)
    .sort((a, b) => {
      const rankA = a.nameIndex >= 0 ? a.nameIndex : Number.MAX_SAFE_INTEGER;
      const rankB = b.nameIndex >= 0 ? b.nameIndex : Number.MAX_SAFE_INTEGER;
      return rankA - rankB;
    })
    .slice(0, MAX_RESULTS)
    .map(({ patient }) => patient);

  if (matches.length === 0) {
    return [];
  }

  // Only the matches' completed visits, through the [patient_id+status]
  // index: reading every visit cost most of a search on a busy clinic.
  const completed = await db.visits
    .where("[patient_id+status]")
    .anyOf(matches.map((patient) => [patient.id, VisitStatus.Completed]))
    .toArray();
  const lastCompletedByPatient = new Map<string, ClinicDay>();
  for (const visit of completed) {
    const existing = lastCompletedByPatient.get(visit.patient_id);
    if (!existing || visit.visit_date > existing) {
      lastCompletedByPatient.set(visit.patient_id, visit.visit_date);
    }
  }

  return matches.map((patient) => ({
    patient,
    lastVisitDate: lastCompletedByPatient.get(patient.id) ?? null,
  }));
}
