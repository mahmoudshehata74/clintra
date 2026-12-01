import { Role } from "../domain/role";
import { resolveActingMembership } from "./actingMembership";
import type { ClintraDatabase } from "./database";
import { StaffServerError, type StaffServer } from "../sync/staffServer";

export type LinkResult =
  | { ok: true; changed: boolean }
  | { ok: false; reason: "offline" | "not_owner" | "not_found" | "doctor_taken" | "failed" };

/** An online owner action. The server owns the edit, audit and ledger row. */
export async function linkMemberPractitioner(
  db: ClintraDatabase, server: StaffServer, membershipId: string,
  practitionerId: string | null, isOnline: boolean,
): Promise<LinkResult> {
  if (!isOnline) return { ok: false, reason: "offline" };
  const actor = await resolveActingMembership(db);
  if (actor.role !== Role.Owner) return { ok: false, reason: "not_owner" };
  const target = await db.memberships.get(membershipId);
  if (!target || target.org_id !== actor.org_id) return { ok: false, reason: "not_found" };
  if (practitionerId) {
    const doctor = await db.practitioners.get(practitionerId);
    if (!doctor || doctor.org_id !== actor.org_id || !doctor.is_active) return { ok: false, reason: "not_found" };
  }
  try {
    const result = await server.setMemberPractitioner(membershipId, practitionerId);
    if (result.changed) {
      await db.memberships.update(membershipId, { practitioner_id: result.practitioner_id, rev: result.rev });
    }
    return { ok: true, changed: result.changed };
  } catch (error) {
    if (error instanceof StaffServerError) {
      return { ok: false, reason: error.reason === "doctor_taken" ? "doctor_taken"
        : error.reason === "not_allowed" ? "not_found" : "failed" };
    }
    return { ok: false, reason: "failed" };
  }
}
