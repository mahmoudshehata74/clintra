import Dexie, { type ObservabilitySet } from "dexie";
import { normalizeArabicText } from "../domain/arabicText";
import { isArchived } from "../domain/patientArchive";
import { normalizeEgyptianPhone } from "../domain/phone";
import { VisitStatus } from "../domain/visitStatus";
import type { ClintraDatabase } from "./database";
import type { ClinicDay, Patient } from "./types";

const MAX_RESULTS = 8;

interface SearchEntry {
  patient: Patient;
  name: string;
}

/**
 * Every patient with its normalised name, read once per database and kept
 * until a write to patients (any tab: Dexie's storagemutated event) or a
 * different row count. Reading 5,000 patients is the slow part of a cold
 * search on current Chrome (IndexedDB reads about five times slower in
 * Chromium 161 than in 153), and it was repeated whenever Dexie's own query
 * cache had been emptied by an unrelated write or sync pull.
 */
const snapshots = new Map<ClintraDatabase, Promise<SearchEntry[]>>();
let listening = false;

function forgetChangedPatients(parts: ObservabilitySet): void {
  for (const db of snapshots.keys()) {
    const prefix = `idb://${db.name}/patients/`;
    if (Object.keys(parts).some((part) => part.startsWith(prefix))) snapshots.delete(db);
  }
}

async function patientIndex(db: ClintraDatabase): Promise<SearchEntry[]> {
  if (!listening) {
    Dexie.on("storagemutated", forgetChangedPatients);
    listening = true;
  }
  // Also what makes a live query that searches observe the patients table.
  const count = await db.patients.count();
  const cached = snapshots.get(db);
  if (cached) {
    const entries = await cached;
    if (entries.length === count) return entries;
    snapshots.delete(db);
  }
  const read = db.patients
    .toArray()
    .then((patients) => patients.map((patient) => ({ patient, name: normalizeArabicText(patient.full_name) })));
  snapshots.set(db, read);
  read.catch(() => snapshots.delete(db));
  return read;
}

/** Reads the search snapshot ahead of the first keystroke (the booking sheet and patients screen open). */
export function warmPatientSearch(db: ClintraDatabase): void {
  patientIndex(db).catch(() => undefined);
}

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

  const entries = await patientIndex(db);
  const matches = entries
    .filter(({ patient }) => includeArchived || !isArchived(patient))
    .map(({ patient, name }) => {
      const nameIndex = name.indexOf(normalizedQuery);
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
