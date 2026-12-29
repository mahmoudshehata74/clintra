import { beforeEach, describe, expect, it } from "vitest";
import { setActiveMembershipId } from "../auth/session";
import { ClintraDatabase } from "./database";
import { setPatientDetails } from "./patientDetails";
import { seedDatabase } from "./seed";

let db: ClintraDatabase;

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-patient-details-test-${crypto.randomUUID()}`);
  await seedDatabase(db);
  const [membership] = await db.memberships.toArray();
  setActiveMembershipId(membership.id);
});

describe("setPatientDetails", () => {
  it("records the sex and birth year through one audited, synced write, and nothing when unchanged", async () => {
    const [patient] = await db.patients.toArray();
    const opsBefore = await db.sync_ops.count();

    expect(await setPatientDetails(db, patient.id, { gender: "male", birthYear: 1979 })).not.toBeNull();
    expect(await db.patients.get(patient.id)).toMatchObject({ gender: "male", birth_year: 1979, full_name: patient.full_name });
    expect(await db.sync_ops.count()).toBe(opsBefore + 1);

    expect(await setPatientDetails(db, patient.id, { gender: "male", birthYear: 1979 })).toBeNull();
    expect(await db.sync_ops.count()).toBe(opsBefore + 1);

    await setPatientDetails(db, patient.id, { gender: null, birthYear: null });
    expect(await db.patients.get(patient.id)).toMatchObject({ gender: null, birth_year: null });
  });
});
