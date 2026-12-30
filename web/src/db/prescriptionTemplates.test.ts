import { beforeEach, describe, expect, it } from "vitest";
import { setActiveMembershipId } from "../auth/session";
import { describeAuditVerb } from "../domain/auditVerb";
import { id } from "../domain/id";
import { VisitSource } from "../domain/visitSource";
import { VisitStatus } from "../domain/visitStatus";
import { ClintraDatabase } from "./database";
import { addPrescriptionItem, addTemplateToVisit, markPrescriptionPrinted, PrescriptionError } from "./prescriptions";
import { archiveTemplate, listOwnTemplates, saveTemplate, TemplateError, updateTemplate } from "./prescriptionTemplates";
import { seedDatabase } from "./seed";
import type { Membership, PrescriptionTemplateItem, Visit } from "./types";

let db: ClintraDatabase;
let doctor: Membership;
let assistant: Membership;

const AMLODIPINE: PrescriptionTemplateItem = {
  name: "Amlodipine 5mg", form: "Tablet", instructions: "قرص مرة يوميًا", duration: "شهر", duration_days: 30, is_ongoing: false, note: null,
};
const BISOPROLOL: PrescriptionTemplateItem = {
  name: "Bisoprolol 2.5mg", form: null, instructions: "قرص الصبح", duration: "مستمر", duration_days: null, is_ongoing: true, note: null,
};

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-rx-templates-test-${crypto.randomUUID()}`);
  await seedDatabase(db);
  const memberships = await db.memberships.toArray();
  doctor = memberships.find((membership) => membership.practitioner_id !== null)!;
  assistant = memberships.find((membership) => membership.practitioner_id === null)!;
  setActiveMembershipId(doctor.id);
});

async function makeVisit(status: VisitStatus = VisitStatus.InRoom): Promise<Visit> {
  const [patient] = await db.patients.toArray();
  const [location] = await db.locations.toArray();
  const visit: Visit = {
    id: id(), org_id: location.org_id, location_id: location.id, practitioner_id: doctor.practitioner_id!, patient_id: patient.id,
    service_id: null, care_plan_item_id: null, visit_date: "2026-12-27", position: 900 + Math.floor(Math.random() * 1000),
    scheduled_at: null, status, is_overbooked: false, source: VisitSource.Phone, arrived_at: null, started_at: null, ended_at: null,
    cancel_reason: null, rescheduled_from: null, created_by: doctor.id, created_at: "2026-12-27T08:00:00.000Z", note: null, rev: 1,
  };
  await db.visits.add(visit);
  return visit;
}

const counts = async () => [await db.prescription_templates.count(), await db.prescription_items.count(), await db.audit_log.count(), await db.sync_ops.count()];

async function writesNothing(write: () => Promise<unknown>, error: string) {
  const before = await counts();
  await expect(write()).rejects.toThrow(error);
  expect(await counts()).toEqual(before);
}

describe("saved lists", () => {
  it("saves, renames and archives the doctor's own list, each audited without its name or drugs, and queued", async () => {
    const saved = await saveTemplate(db, "  ضغط: أول شهر ", [AMLODIPINE, BISOPROLOL]);
    expect(saved).toMatchObject({ name: "ضغط: أول شهر", practitioner_id: doctor.practitioner_id, items: [AMLODIPINE, BISOPROLOL], archived_at: null });
    expect(await listOwnTemplates(db, doctor.practitioner_id)).toEqual([saved]);

    const renamed = await updateTemplate(db, saved.id, { name: "ضغط", items: [AMLODIPINE] });
    expect(renamed).toMatchObject({ name: "ضغط", items: [AMLODIPINE] });
    // Nothing changed: nothing written.
    const before = await counts();
    await updateTemplate(db, saved.id, { name: " ضغط ", items: [AMLODIPINE] });
    expect(await counts()).toEqual(before);

    await archiveTemplate(db, saved.id);
    expect(await listOwnTemplates(db, doctor.practitioner_id)).toEqual([]);
    expect((await db.prescription_templates.get(saved.id))?.archived_at).not.toBeNull();

    const audit = (await db.audit_log.toArray()).filter((row) => row.entity === "prescription_templates").sort((a, b) => a.seq - b.seq);
    expect(audit.map((row) => describeAuditVerb(row))).toEqual(["حفظ روشتة", "عدّل روشتة محفوظة", "شال روشتة محفوظة"]);
    const ops = (await db.sync_ops.toArray()).filter((op) => op.entity === "prescription_templates");
    expect(ops.sort((a, b) => a.created_at.localeCompare(b.created_at)).map((op) => op.action)).toEqual([
      "create", "update", "update",
    ]);
  });

  it("keeps one active name per doctor, trimmed and case-blind; an archived list frees its name", async () => {
    const saved = await saveTemplate(db, "Flu", [AMLODIPINE]);
    await writesNothing(() => saveTemplate(db, " flu ", [BISOPROLOL]), TemplateError.NameTaken);
    const other = await saveTemplate(db, "نزلة برد", [BISOPROLOL]);
    await writesNothing(() => updateTemplate(db, other.id, { name: "FLU", items: [BISOPROLOL] }), TemplateError.NameTaken);
    await archiveTemplate(db, saved.id);
    expect((await saveTemplate(db, "flu", [AMLODIPINE])).name).toBe("flu");
  });

  it("refuses no name, a long name, no drugs, more than 20, and anyone but a doctor, writing nothing", async () => {
    await writesNothing(() => saveTemplate(db, "  ", [AMLODIPINE]), TemplateError.NameRequired);
    await writesNothing(() => saveTemplate(db, "ض".repeat(81), [AMLODIPINE]), TemplateError.NameTooLong);
    await writesNothing(() => saveTemplate(db, "فاضية", []), TemplateError.Empty);
    await writesNothing(() => saveTemplate(db, "كتير", Array.from({ length: 21 }, () => AMLODIPINE)), TemplateError.TooManyItems);
    const saved = await saveTemplate(db, "ضغط", [AMLODIPINE]);
    setActiveMembershipId(assistant.id);
    await writesNothing(() => saveTemplate(db, "بتاعتي", [AMLODIPINE]), TemplateError.NotOwner);
    await writesNothing(() => updateTemplate(db, saved.id, { name: "غيرتها", items: [AMLODIPINE] }), TemplateError.NotOwner);
    await writesNothing(() => archiveTemplate(db, saved.id), TemplateError.NotOwner);
    expect(await listOwnTemplates(db, null)).toEqual([]);
  });
});

describe("saved lists: the server's bounds and a pulled list", () => {
  it("refuses a drug line over 500 characters, as the server would", async () => {
    await writesNothing(() => saveTemplate(db, "طويلة", [{ ...AMLODIPINE, instructions: "ق".repeat(501) }]), TemplateError.LineTooLong);
  });

  it("writes nothing for an unchanged list whose stored lines hold their fields in another order", async () => {
    const saved = await saveTemplate(db, "ضغط", [AMLODIPINE]);
    // As a pull may store it: the same line, its keys in jsonb's order.
    const reordered = Object.fromEntries(Object.entries(AMLODIPINE).reverse()) as unknown as typeof AMLODIPINE;
    await db.prescription_templates.update(saved.id, { items: [reordered] });
    const before = await counts();
    await updateTemplate(db, saved.id, { name: "ضغط", items: [AMLODIPINE] });
    expect(await counts()).toEqual(before);
  });
});

describe("addTemplateToVisit", () => {
  it("adds the list's drugs in order, leaving out one already prescribed by name, with their days", async () => {
    const saved = await saveTemplate(db, "ضغط", [AMLODIPINE, BISOPROLOL]);
    const visit = await makeVisit();
    await addPrescriptionItem(db, visit.id, { name: " amlodipine 5MG", instructions: "قرص بالليل" });
    const result = await addTemplateToVisit(db, visit.id, saved.id);
    expect([result.items.length, result.skipped]).toEqual([1, 1]);
    const items = await db.prescription_items.where("prescription_id").equals(result.prescription!.id).sortBy("position");
    expect(items.map((item) => [item.name, item.instructions, item.duration_days, item.is_ongoing])).toEqual([
      ["amlodipine 5MG", "قرص بالليل", null, false],
      ["Bisoprolol 2.5mg", "قرص الصبح", null, true],
    ]);
  });

  it("creates the prescription for a visit without one, and writes nothing when every drug is already there", async () => {
    const saved = await saveTemplate(db, "ضغط", [AMLODIPINE]);
    const visit = await makeVisit(VisitStatus.Completed);
    const first = await addTemplateToVisit(db, visit.id, saved.id);
    expect(first.prescriptionAuditLogId).not.toBeNull();
    const before = await counts();
    const again = await addTemplateToVisit(db, visit.id, saved.id);
    expect([again.items.length, again.skipped]).toEqual([0, 1]);
    expect(await counts()).toEqual(before);
  });

  it("refuses an archived list, a printed prescription, a visit not yet seen, and anyone but the visit's doctor", async () => {
    const saved = await saveTemplate(db, "ضغط", [AMLODIPINE]);
    const booked = await makeVisit(VisitStatus.Booked);
    await writesNothing(() => addTemplateToVisit(db, booked.id, saved.id), PrescriptionError.VisitNotPrescribable);

    const visit = await makeVisit();
    const { prescription } = await addPrescriptionItem(db, visit.id, { name: "Paracetamol", instructions: "قرص" });
    await markPrescriptionPrinted(db, prescription.id);
    await writesNothing(() => addTemplateToVisit(db, visit.id, saved.id), PrescriptionError.Printed);

    const fresh = await makeVisit();
    await archiveTemplate(db, saved.id);
    await writesNothing(() => addTemplateToVisit(db, fresh.id, saved.id), PrescriptionError.TemplateNotFound);
    setActiveMembershipId(assistant.id);
    await writesNothing(() => addTemplateToVisit(db, fresh.id, saved.id), PrescriptionError.NotPrescriber);
  });
});
