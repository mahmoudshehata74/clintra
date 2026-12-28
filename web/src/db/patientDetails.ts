import type { PatientGender } from "../domain/patientDetails";
import { resolveActingMembership } from "./actingMembership";
import type { ClintraDatabase } from "./database";
import { runAtomicMutations } from "./mutate";
import { AuditAction } from "./types";

/**
 * Records a patient's sex and birth year from the profile (both optional,
 * null for unknown), through the ordinary audited, synced write. They are
 * what the visit asks pregnancy by (domain/clinicalProfile.ts) and what the
 * profile's age line reads. Null when nothing changed.
 */
export async function setPatientDetails(
  db: ClintraDatabase,
  patientId: string,
  details: { gender: PatientGender | null; birthYear: number | null },
): Promise<string | null> {
  const actor = await resolveActingMembership(db);
  return runAtomicMutations(db, [db.patients], async (write) => {
    const before = await db.patients.get(patientId);
    if (!before) {
      throw new Error("patient_not_found");
    }
    if (before.gender === details.gender && before.birth_year === details.birthYear) {
      return null;
    }
    return write({
      table: db.patients,
      entity: "patients",
      entityId: patientId,
      action: AuditAction.Update,
      before,
      after: { ...before, gender: details.gender, birth_year: details.birthYear },
      actorMembershipId: actor.id,
      orgId: before.org_id,
    });
  });
}
