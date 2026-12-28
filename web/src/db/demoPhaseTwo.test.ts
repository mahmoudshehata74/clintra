import { beforeEach, describe, expect, it } from "vitest";
import { addDaysToClinicDay, cairoInstant } from "../domain/time";
import { buildFollowUpsModel } from "../screens/followUps/followUpsModel";
import { lastFinishedWeek, weekFigures } from "../screens/reports/weeklyReportModel";
import { LocationScope, PractitionerScope } from "../domain/scope";
import { ClintraDatabase } from "./database";
import { seedPhaseTwoDemo } from "./demoPhaseTwo";
import { seedDatabase, seededVisitsDate } from "./seed";
import { runOutItems } from "../domain/rxRunOut";
import { validateDefinition } from "../domain/formSchema";
import { earlierFormAnswers } from "./specialtyForms";

let db: ClintraDatabase;
const TODAY = "2026-12-27";
const NOW = new Date(cairoInstant(TODAY, "09:00"));

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-demo-phase-two-test-${crypto.randomUUID()}`);
  await seedDatabase(db, { includeQueueDemo: true });
});

describe("seedPhaseTwoDemo", () => {
  it("fills every list of the follow-ups page, once, and queues nothing", async () => {
    await seedPhaseTwoDemo(db, NOW);
    await seedPhaseTwoDemo(db, NOW);

    const [followUps, visits, patients, carePlans, carePlanItems, practitioners, services] = await Promise.all([
      db.follow_ups.toArray(), db.visits.toArray(), db.patients.toArray(), db.care_plans.toArray(),
      db.care_plan_items.toArray(), db.practitioners.toArray(), db.services.toArray(),
    ]);
    expect(followUps).toHaveLength(3);
    const model = buildFollowUpsModel({
      followUps, visits, patients, carePlans, carePlanItems,
      practitionerNames: new Map(practitioners.map((practitioner) => [practitioner.id, practitioner.full_name])),
      serviceNames: new Map(services.map((service) => [service.id, service.name])),
      messages: [],
      access: {
        membership: { org_id: patients[0].org_id, location_scope: LocationScope.All, practitioner_scope: PractitionerScope.All, practitioner_id: null },
        listedLocationIds: new Set(), listedPractitionerIds: new Set(),
      },
      now: NOW,
    });
    expect(model.overdue.map((row) => row.name)).toEqual(["سلوى إبراهيم", "محمود سيد"]);
    expect(model.week.map((row) => row.dueDate)).toEqual([addDaysToClinicDay(TODAY, 4)]);
    expect(model.stalled.map((row) => row.name)).toEqual(["ياسر محمد"]);
    expect(model.lapsed.map((row) => row.name)).toEqual(["عادل فؤاد", "نادية سمير"]);
    expect(await db.sync_ops.count()).toBe(0);
    expect(await db.audit_log.count()).toBe(0);
  });

  it("fills the last finished week for both doctors, in another device's number series", async () => {
    await seedPhaseTwoDemo(db, NOW);
    const [visits, patients, invoices, invoiceItems, payments, practitioners, services] = await Promise.all([
      db.visits.toArray(), db.patients.toArray(), db.invoices.toArray(), db.invoice_items.toArray(), db.payments.toArray(),
      db.practitioners.toArray(), db.services.toArray(),
    ]);
    const data = { visits, patients, invoices, invoiceItems, payments, practitioners, services };
    const week = lastFinishedWeek(TODAY);
    const doctors = [...new Set(visits.filter((visit) => visit.visit_date >= week.from && visit.visit_date <= week.to).map((visit) => visit.practitioner_id))];
    expect(doctors).toHaveLength(2);
    for (const doctor of doctors) {
      expect(weekFigures(data, patients[0].org_id, week, doctor).completed).toBeGreaterThan(0);
    }
    expect(invoices.every((invoice) => invoice.series === 2)).toBe(true);
    expect(payments.every((payment) => payment.series === 2)).toBe(true);
  });

  it("does nothing on a database with no seeded clinic", async () => {
    const empty = new ClintraDatabase(`clintra-demo-phase-two-empty-${crypto.randomUUID()}`);
    await seedPhaseTwoDemo(empty, NOW);
    expect(await empty.follow_ups.count()).toBe(0);
  });
});

describe("seedPhaseTwoDemo: clinical profiles", () => {
  it("gives كريم an allergy, a condition and a medication, and سلوى no known allergy", async () => {
    await seedPhaseTwoDemo(db, NOW);
    const patients = await db.patients.toArray();
    const profileOf = async (name: string) =>
      db.patient_clinical_profiles.where("patient_id").equals(patients.find((patient) => patient.full_name === name)!.id).first();
    expect(await profileOf("كريم فتحي")).toMatchObject({ allergies: ["بنسلين"], chronic_conditions: ["ضغط"], no_known_allergies: false });
    expect(await profileOf("سلوى إبراهيم")).toMatchObject({ allergies: [], no_known_allergies: true });
  });

  it("records كريم's consent to the visit review, the demo's one review panel, and no one else's", async () => {
    await seedPhaseTwoDemo(db, NOW);
    const consented = (await db.patient_clinical_profiles.toArray()).filter((profile) => profile.review_consent === "yes");
    const karim = (await db.patients.toArray()).find((patient) => patient.full_name === "كريم فتحي")!;
    expect(consented.map((profile) => profile.patient_id)).toEqual([karim.id]);
  });
});

describe("seedPhaseTwoDemo: prescriptions", () => {
  it("gives the doctor two saved lists and سلوى a printed prescription whose month has run out", async () => {
    await seedPhaseTwoDemo(db, NOW);
    const templates = await db.prescription_templates.toArray();
    expect(templates.map((template) => [template.name, template.items.length]).sort()).toEqual([["ضغط: أول شهر", 2], ["نزلة برد", 3]]);
    const [prescription] = await db.prescriptions.toArray();
    expect(prescription.printed_at).not.toBeNull();
    const items = await db.prescription_items.toArray();
    expect(runOutItems([prescription], items, prescription.patient_id, TODAY).map((row) => row.item.name)).toEqual(["Amlodipine 5mg"]);
  });
});

describe("seedPhaseTwoDemo: specialty forms", () => {
  it("puts the queue doctor on physiotherapy with two earlier sessions for ياسمين, and adds one clinic form", async () => {
    await seedPhaseTwoDemo(db, NOW);
    const templates = await db.specialty_templates.toArray();
    const physio = templates.find((template) => template.key === "physiotherapy")!;
    const queueDoctor = (await db.practitioners.toArray()).find((row) => row.specialty_id === physio.id);
    expect(queueDoctor?.full_name).toBe("سلمى إبراهيم");
    const yasmin = (await db.patients.toArray()).find((row) => row.full_name === "ياسمين توفيق")!;
    const seededDay = seededVisitsDate(TODAY);
    const answers = await earlierFormAnswers(db, yasmin.id, physio.id, seededDay);
    expect(answers.pain).toEqual([
      { day: addDaysToClinicDay(seededDay, -14), value: 7 },
      { day: addDaysToClinicDay(seededDay, -7), value: 5 },
    ]);
    const clinic = templates.filter((template) => template.org_id !== null);
    expect(clinic.map((template) => template.name)).toEqual(["جلدية"]);
    const definition = (await db.form_definitions.toArray()).find((row) => row.template_id === clinic[0].id)!;
    expect(validateDefinition(definition.schema, { system: false })).toBeNull();
    expect(await db.sync_ops.count()).toBe(0);
  });
});

describe("seedPhaseTwoDemo: specialty forms on the seed's own day", () => {
  it("places ياسمين's earlier sessions after a queue the seed put on one of their days", async () => {
    const day = addDaysToClinicDay(seededVisitsDate(TODAY), -7);
    const queueDoctorId = (await db.practitioners.toArray()).find((row) => row.full_name === "سلمى إبراهيم")!.id;
    // As the e2e build's seed does when its pinned day is a week back.
    const queueVisit = (await db.visits.toArray()).find((row) => row.practitioner_id === queueDoctorId)!;
    await db.visits.add({ ...queueVisit, id: crypto.randomUUID(), visit_date: day, position: 1 });
    await seedPhaseTwoDemo(db, NOW);
    const onDay = await db.visits.where("[practitioner_id+visit_date]").equals([queueDoctorId, day]).toArray();
    expect(onDay.map((row) => row.position).sort()).toEqual([1, 2]);
    expect(await db.follow_ups.count()).toBe(3);
  });
});

describe("seedPhaseTwoDemo: attachments", () => {
  it("gives سلوى an x-ray and a blood test from her visit and a photo still waiting, each with its bytes on this device", async () => {
    await seedPhaseTwoDemo(db, NOW);
    const huda = (await db.patients.toArray()).find((row) => row.full_name === "سلوى إبراهيم")!;
    const rows = await db.attachments.where("patient_id").equals(huda.id).toArray();
    expect(rows.map((row) => [row.title, row.kind, row.mime]).sort()).toEqual([
      ["أشعة صدر", "xray", "image/png"],
      ["الركبة قبل", "photo", "image/png"],
      ["تحليل دم", "lab", "application/pdf"],
    ].sort());
    const blobs = await db.attachment_blobs.toArray();
    for (const row of rows) {
      const file = blobs.find((blob) => blob.id === `${row.id}:file`)!;
      expect(file.size).toBe(row.size_bytes);
      expect(row.sha256).toMatch(/^[0-9a-f]{64}$/);
    }
    expect(blobs.filter((blob) => blob.state === "waiting").length).toBe(2);
    expect(await db.sync_ops.count()).toBe(0);
  });
});
