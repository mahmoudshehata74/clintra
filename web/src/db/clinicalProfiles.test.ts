import { beforeEach, describe, expect, it } from "vitest";
import { setActiveMembershipId } from "../auth/session";
import { describeAuditVerb } from "../domain/auditVerb";
import { ClinicalProfileError, saveClinicalProfile, saveReviewConsent, type ClinicalProfileInput } from "./clinicalProfiles";
import { ClintraDatabase } from "./database";
import { seedDatabase } from "./seed";
import type { Membership, Patient } from "./types";

let db: ClintraDatabase;
let doctor: Membership;
let desk: Membership;
let patient: Patient;

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-clinical-profiles-test-${crypto.randomUUID()}`);
  await seedDatabase(db);
  const memberships = await db.memberships.toArray();
  doctor = memberships.find((membership) => membership.practitioner_id !== null)!;
  desk = memberships.find((membership) => membership.practitioner_id === null)!;
  [patient] = await db.patients.toArray();
  setActiveMembershipId(doctor.id);
});

const INPUT: ClinicalProfileInput = {
  allergies: [" بنسلين ", ""],
  noKnownAllergies: false,
  chronicConditions: ["ضغط", "ضغط"],
  medications: [{ name: " Amlodipine 5mg ", dose: " " }],
};

const counts = async () => [await db.patient_clinical_profiles.count(), await db.audit_log.count(), await db.sync_ops.count()];

async function writesNothing(write: () => Promise<unknown>, error: string) {
  const before = await counts();
  await expect(write()).rejects.toThrow(error);
  expect(await counts()).toEqual(before);
}

describe("saveClinicalProfile", () => {
  it("creates the profile cleaned, then updates the same row, each audited without its content and queued", async () => {
    const created = await saveClinicalProfile(db, patient.id, INPUT);
    expect(created).toMatchObject({
      patient_id: patient.id, allergies: ["بنسلين"], no_known_allergies: false, chronic_conditions: ["ضغط"],
      current_medications: [{ name: "Amlodipine 5mg", dose: null }], updated_by: doctor.id,
    });
    const updated = await saveClinicalProfile(db, patient.id, { ...INPUT, allergies: [], noKnownAllergies: true });
    expect(updated).toMatchObject({ id: created.id, allergies: [], no_known_allergies: true });
    expect(await db.patient_clinical_profiles.count()).toBe(1);

    const audit = (await db.audit_log.toArray()).filter((row) => row.entity === "patient_clinical_profiles").sort((a, b) => a.seq - b.seq);
    expect(audit.map((row) => describeAuditVerb(row))).toEqual(["سجّل البيانات الطبية", "عدّل البيانات الطبية"]);
    expect((await db.sync_ops.toArray()).filter((op) => op.entity === "patient_clinical_profiles")).toHaveLength(2);
  });

  it("refuses an editor opened on an older profile, or on none when one has arrived since, writing nothing", async () => {
    const created = await saveClinicalProfile(db, patient.id, INPUT, null);
    await writesNothing(() => saveClinicalProfile(db, patient.id, { ...INPUT, allergies: [] }, null), ClinicalProfileError.Stale);
    await saveClinicalProfile(db, patient.id, { ...INPUT, chronicConditions: ["سكر"] }, created.rev);
    const stored = (await db.patient_clinical_profiles.get(created.id))!;
    await db.patient_clinical_profiles.update(created.id, { rev: stored.rev + 1 });
    await writesNothing(() => saveClinicalProfile(db, patient.id, { ...INPUT, allergies: [] }, stored.rev), ClinicalProfileError.Stale);
  });

  it("writes nothing for an unchanged profile", async () => {
    await saveClinicalProfile(db, patient.id, INPUT);
    const before = await counts();
    await saveClinicalProfile(db, patient.id, INPUT);
    expect(await counts()).toEqual(before);
  });

  it("refuses no known allergies with one listed, the server's bounds, a missing patient and the front desk, writing nothing", async () => {
    await writesNothing(() => saveClinicalProfile(db, patient.id, { ...INPUT, noKnownAllergies: true }), ClinicalProfileError.AllergiesConflict);
    await writesNothing(
      () => saveClinicalProfile(db, patient.id, { ...INPUT, allergies: Array.from({ length: 21 }, (_, index) => `حساسية ${index}`) }),
      ClinicalProfileError.TooMany,
    );
    await writesNothing(() => saveClinicalProfile(db, patient.id, { ...INPUT, chronicConditions: ["ض".repeat(201)] }), ClinicalProfileError.TooLong);
    await writesNothing(() => saveClinicalProfile(db, "no-such-patient", INPUT), ClinicalProfileError.PatientNotFound);
    setActiveMembershipId(desk.id);
    await writesNothing(() => saveClinicalProfile(db, patient.id, INPUT), ClinicalProfileError.NotPractitioner);
  });
});

describe("saveReviewConsent", () => {
  it("records the patient's answer by the signed-in doctor, on the profile it creates or keeps, audited and queued", async () => {
    const created = await saveReviewConsent(db, patient.id, "yes");
    expect(created).toMatchObject({ patient_id: patient.id, allergies: [], no_known_allergies: false, review_consent: "yes", review_consent_by: doctor.id });
    expect(Number.isNaN(Date.parse(created.review_consent_at ?? ""))).toBe(false);
    await saveClinicalProfile(db, patient.id, INPUT);
    const changed = await saveReviewConsent(db, patient.id, "no");
    expect(changed).toMatchObject({ id: created.id, review_consent: "no", allergies: ["بنسلين"] });
    const ops = (await db.sync_ops.toArray()).filter((op) => op.entity === "patient_clinical_profiles").sort((a, b) => a.created_at.localeCompare(b.created_at));
    expect(ops).toHaveLength(3);
    expect(ops.at(-1)?.payload).toMatchObject({ review_consent: "no", review_consent_by: doctor.id });
    // The same answer again writes nothing.
    await saveReviewConsent(db, patient.id, "no");
    expect((await db.sync_ops.toArray()).filter((op) => op.entity === "patient_clinical_profiles")).toHaveLength(3);
  });

  it("is the doctor's to record: the front desk writes nothing", async () => {
    setActiveMembershipId(desk.id);
    await writesNothing(() => saveReviewConsent(db, patient.id, "yes"), ClinicalProfileError.NotPractitioner);
  });
});
