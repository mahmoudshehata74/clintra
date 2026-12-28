import { beforeEach, describe, expect, it } from "vitest";
import { clearActiveSession, setActiveMembershipId } from "../auth/session";
import { id } from "../domain/id";
import { VisitSource } from "../domain/visitSource";
import { VisitStatus } from "../domain/visitStatus";
import { CONTRACT_SPECIALTY_TEMPLATES, ensureContractReferenceData } from "./contractReferenceData";
import { ClintraDatabase } from "./database";
import { seedDatabase } from "./seed";
import { correctSpecialtyForm, earlierAnswers, earlierFormAnswers, findVisitSpecialtyForm, saveSpecialtyFormValue, SpecialtyFormError } from "./specialtyForms";
import { CorrectionError } from "./visitCorrections";
import { AuditAction, type Membership, type Visit } from "./types";
import { findGeneralFormDefinition, saveVisitFormField } from "./visitForm";

let db: ClintraDatabase;
let doctor: Membership;

const templateId = (key: string) => CONTRACT_SPECIALTY_TEMPLATES.find((template) => template.key === key)!.id;

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-specialty-forms-test-${crypto.randomUUID()}`);
  await seedDatabase(db);
  await ensureContractReferenceData(db);
  doctor = (await db.memberships.toArray()).find((membership) => membership.practitioner_id !== null)!;
  setActiveMembershipId(doctor.id);
});

async function useSpecialty(key: string): Promise<void> {
  await db.practitioners.update(doctor.practitioner_id!, { specialty_id: templateId(key) });
}

/** A visit written directly (bypassing mutate()), for the doctor's own practitioner. */
async function makeVisit(day = "2026-09-07", status: VisitStatus = VisitStatus.InRoom, overrides: Partial<Visit> = {}): Promise<Visit> {
  const practitioner = (await db.practitioners.get(doctor.practitioner_id!))!;
  const [location] = await db.locations.toArray();
  const [patient] = await db.patients.toArray();
  const visit: Visit = {
    id: id(),
    org_id: practitioner.org_id,
    location_id: location.id,
    practitioner_id: practitioner.id,
    patient_id: patient.id,
    service_id: null,
    care_plan_item_id: null,
    visit_date: day,
    position: 900 + (await db.visits.count()),
    scheduled_at: null,
    status,
    is_overbooked: false,
    source: VisitSource.Phone,
    arrived_at: null,
    started_at: null,
    ended_at: null,
    cancel_reason: null,
    rescheduled_from: null,
    created_by: doctor.id,
    created_at: `${day}T06:00:00.000Z`,
    note: null,
    rev: 1,
    ...overrides,
  };
  await db.visits.add(visit);
  return visit;
}

async function writeCounts() {
  return { ops: await db.sync_ops.count(), audit: await db.audit_log.count(), rows: await db.visit_form_data.count() };
}

describe("findVisitSpecialtyForm", () => {
  it("shows none for a doctor on the general form", async () => {
    const visit = await makeVisit();
    expect(await findVisitSpecialtyForm(db, visit)).toBeNull();
  });

  it("uses the template's current definition until the visit has a row, then the row's own version", async () => {
    await useSpecialty("dental");
    const visit = await makeVisit();
    const form = await findVisitSpecialtyForm(db, visit);
    expect(form?.template.key).toBe("dental");
    expect(form?.definition.is_current).toBe(true);
    expect(form?.row).toBeUndefined();

    await saveSpecialtyFormValue(db, visit.id, "procedure", "حشو كومبوزيت 36");
    // A newer version published later does not move a visit already written.
    const newer = { ...form!.definition, id: id(), version: 2 };
    await db.form_definitions.update(form!.definition.id, { is_current: false });
    await db.form_definitions.add(newer);
    expect((await findVisitSpecialtyForm(db, visit))?.definition.id).toBe(form!.definition.id);
    expect((await findVisitSpecialtyForm(db, await makeVisit("2026-09-08")))?.definition.id).toBe(newer.id);
  });
});

describe("saveSpecialtyFormValue", () => {
  it("creates the visit's second form row on the first answer and updates that same row after, beside the general one", async () => {
    await useSpecialty("dental");
    const visit = await makeVisit();
    await saveVisitFormField(db, visit.id, "complaint", "ألم في الضرس");
    const chart = { "36": [{ finding: "caries", surfaces: ["O", "M"] }] };
    await saveSpecialtyFormValue(db, visit.id, "teeth", chart);
    await saveSpecialtyFormValue(db, visit.id, "next_step", "متابعة 14");

    const rows = await db.visit_form_data.where("visit_id").equals(visit.id).toArray();
    const general = await findGeneralFormDefinition(db);
    expect(rows).toHaveLength(2);
    const specialty = rows.find((row) => row.form_definition_id !== general.id)!;
    expect(specialty.data).toEqual({ teeth: chart, next_step: "متابعة 14" });
    const ops = (await db.sync_ops.toArray()).filter((op) => op.entity_id === specialty.id).map((op) => op.action).sort();
    expect(ops).toEqual([AuditAction.Create, AuditAction.Update].sort());
  });

  it("refuses an answer that does not fit the definition, writing nothing", async () => {
    await useSpecialty("physiotherapy");
    const visit = await makeVisit();
    const before = await writeCounts();
    await expect(saveSpecialtyFormValue(db, visit.id, "pain", 11)).rejects.toThrow(SpecialtyFormError.InvalidValue);
    await expect(saveSpecialtyFormValue(db, visit.id, "done", ["رقص"])).rejects.toThrow(SpecialtyFormError.InvalidValue);
    await expect(saveSpecialtyFormValue(db, visit.id, "unknown", "x")).rejects.toThrow(SpecialtyFormError.InvalidValue);
    await expect(
      saveSpecialtyFormValue(db, visit.id, "range_of_motion", [{ label: "ثني الركبة", side: "right", value: 200 }]),
    ).rejects.toThrow(SpecialtyFormError.InvalidValue);
    expect(await writeCounts()).toEqual(before);
  });

  it("refuses a completed visit, anyone but its doctor, and a doctor with no specialty form, writing nothing", async () => {
    await useSpecialty("physiotherapy");
    const completed = await makeVisit("2026-09-07", VisitStatus.Completed);
    const open = await makeVisit();
    const before = await writeCounts();
    await expect(saveSpecialtyFormValue(db, completed.id, "pain", 3)).rejects.toThrow(SpecialtyFormError.Completed);
    clearActiveSession();
    await expect(saveSpecialtyFormValue(db, open.id, "pain", 3)).rejects.toThrow(SpecialtyFormError.NotPractitioner);
    setActiveMembershipId(doctor.id);
    await useSpecialty("general");
    await expect(saveSpecialtyFormValue(db, open.id, "pain", 3)).rejects.toThrow(SpecialtyFormError.NoSpecialtyForm);
    expect(await writeCounts()).toEqual(before);
  });
});

describe("earlierAnswers", () => {
  it("lists the patient's earlier completed answers of the template, oldest first, before the day only", async () => {
    await useSpecialty("physiotherapy");
    const first = await makeVisit("2026-08-01");
    const second = await makeVisit("2026-08-15");
    await saveSpecialtyFormValue(db, first.id, "pain", 7);
    await saveSpecialtyFormValue(db, second.id, "pain", 5);
    const later = await makeVisit("2026-09-01");
    await saveSpecialtyFormValue(db, later.id, "pain", 4);
    for (const visit of [first, second, later]) {
      await db.visits.update(visit.id, { status: VisitStatus.Completed });
    }
    expect(await earlierAnswers(db, first.patient_id, templateId("physiotherapy"), "pain", "2026-09-01")).toEqual([
      { day: "2026-08-01", value: 7 },
      { day: "2026-08-15", value: 5 },
    ]);
  });
});

describe("earlierFormAnswers", () => {
  it("reads every field's earlier answers in one pass, oldest first", async () => {
    await useSpecialty("physiotherapy");
    const first = await makeVisit("2026-08-01");
    const second = await makeVisit("2026-08-15");
    await saveSpecialtyFormValue(db, first.id, "pain", 7);
    await saveSpecialtyFormValue(db, second.id, "pain", 5);
    await saveSpecialtyFormValue(db, second.id, "done", ["شد"]);
    for (const visit of [first, second]) {
      await db.visits.update(visit.id, { status: VisitStatus.Completed });
    }
    expect(await earlierFormAnswers(db, first.patient_id, templateId("physiotherapy"), "2026-09-01")).toEqual({
      pain: [{ day: "2026-08-01", value: 7 }, { day: "2026-08-15", value: 5 }],
      done: [{ day: "2026-08-15", value: ["شد"] }],
    });
    expect(await earlierFormAnswers(db, first.patient_id, templateId("physiotherapy"), "2026-08-01")).toEqual({});
  });
});

describe("correctSpecialtyForm", () => {
  it("corrects a completed visit's second row as one group: the revision and the row's update", async () => {
    await useSpecialty("physiotherapy");
    const visit = await makeVisit();
    await saveSpecialtyFormValue(db, visit.id, "pain", 6);
    await db.visits.update(visit.id, { status: VisitStatus.Completed });
    const revision = await correctSpecialtyForm(db, visit.id, { pain: 5 }, "اتكتب غلط");

    expect(revision).toMatchObject({ revision_no: 1, previous_data: { pain: 6 }, new_data: { pain: 5 }, reason: "اتكتب غلط" });
    const row = (await findVisitSpecialtyForm(db, (await db.visits.get(visit.id))!))!.row!;
    expect(row.data).toEqual({ pain: 5 });
    // sync_ops is keyed by a random op id: the correction's ops are the grouped ones.
    const ops = (await db.sync_ops.toArray()).filter((op) => op.group_id !== undefined);
    expect(ops.map((op) => op.entity).sort()).toEqual(["visit_form_data", "visit_form_revisions"]);
    expect(new Set(ops.map((op) => op.group_id)).size).toBe(1);
  });

  it("refuses an open visit, a short reason, data that does not fit and no change, writing nothing", async () => {
    await useSpecialty("physiotherapy");
    const visit = await makeVisit();
    await saveSpecialtyFormValue(db, visit.id, "pain", 6);
    await expect(correctSpecialtyForm(db, visit.id, { pain: 5 }, "اتكتب غلط")).rejects.toThrow(CorrectionError.NotCompleted);
    await db.visits.update(visit.id, { status: VisitStatus.Completed });
    const before = await writeCounts();
    await expect(correctSpecialtyForm(db, visit.id, { pain: 5 }, "غ")).rejects.toThrow(CorrectionError.ReasonRequired);
    await expect(correctSpecialtyForm(db, visit.id, { pain: 15 }, "اتكتب غلط")).rejects.toThrow(SpecialtyFormError.InvalidValue);
    await expect(correctSpecialtyForm(db, visit.id, { pain: 6 }, "اتكتب غلط")).rejects.toThrow(CorrectionError.Unchanged);
    clearActiveSession();
    await expect(correctSpecialtyForm(db, visit.id, { pain: 5 }, "اتكتب غلط")).rejects.toThrow(CorrectionError.NotAllowed);
    expect(await writeCounts()).toEqual(before);
  });
});

describe("review fixes", () => {
  it("keeps a written visit on its own form after the doctor's form changes", async () => {
    await useSpecialty("dental");
    const visit = await makeVisit();
    await saveSpecialtyFormValue(db, visit.id, "procedure", "حشو 36");
    await useSpecialty("physiotherapy");
    const form = await findVisitSpecialtyForm(db, visit);
    expect(form?.template.key).toBe("dental");
    expect(form?.row?.data).toEqual({ procedure: "حشو 36" });
    await saveSpecialtyFormValue(db, visit.id, "next_step", "متابعة");
    expect(await db.visit_form_data.where("visit_id").equals(visit.id).count()).toBe(1);
  });

  it("goes on saving after a chart cleared of every finding comes back from the server as []", async () => {
    await useSpecialty("dental");
    const visit = await makeVisit();
    await saveSpecialtyFormValue(db, visit.id, "teeth", {});
    const row = (await findVisitSpecialtyForm(db, visit))!.row!;
    // The server stores {} and hands it back as [] (PHP's empty array).
    await db.visit_form_data.update(row.id, { data: { teeth: [] } });
    await saveSpecialtyFormValue(db, visit.id, "procedure", "تنظيف");
    expect((await db.visit_form_data.get(row.id))?.data).toEqual({ teeth: [], procedure: "تنظيف" });
  });

  it("counts a visit completed earlier the same day as earlier, the visit shown itself not", async () => {
    await useSpecialty("physiotherapy");
    const morning = await makeVisit("2026-09-07", VisitStatus.InRoom, { ended_at: "2026-09-07T07:00:00.000Z" });
    await saveSpecialtyFormValue(db, morning.id, "pain", 6);
    await db.visits.update(morning.id, { status: VisitStatus.Completed });
    const now = await makeVisit("2026-09-07");
    expect((await earlierFormAnswers(db, now.patient_id, templateId("physiotherapy"), "2026-09-07", now.id)).pain).toEqual([
      { day: "2026-09-07", value: 6 },
    ]);
    expect(await earlierFormAnswers(db, now.patient_id, templateId("physiotherapy"), "2026-09-07", morning.id)).toEqual({});
  });
});
