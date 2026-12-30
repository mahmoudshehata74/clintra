import { beforeEach, expect, it } from "vitest";
import { id } from "../domain/id";
import { cairoInstant } from "../domain/time";
import { VisitSource } from "../domain/visitSource";
import { VisitStatus } from "../domain/visitStatus";
import { ClintraDatabase } from "./database";
import { loadPrevisitSummary } from "./previsit";
import { seedDatabase } from "./seed";
import { FollowUpStatus, InvoiceStatus, type Visit } from "./types";
import { findGeneralFormDefinition } from "./visitForm";

let db: ClintraDatabase;
const NOW = new Date(cairoInstant("2026-12-28", "10:00"));

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-previsit-test-${crypto.randomUUID()}`);
  await seedDatabase(db);
});

async function visitOn(patientId: string, day: string, status: VisitStatus, position: number): Promise<Visit> {
  const template = (await db.visits.toArray())[0];
  const row: Visit = {
    ...template, id: id(), patient_id: patientId, visit_date: day, status, position, scheduled_at: null,
    ended_at: status === VisitStatus.Completed ? cairoInstant(day, "10:30") : null, care_plan_item_id: null, source: VisitSource.Phone,
  };
  delete (row as Partial<Visit>).unique_scheduled_at;
  await db.visits.add(row);
  return row;
}

async function vitals(visitId: string, data: Record<string, unknown>) {
  const general = await findGeneralFormDefinition(db);
  await db.visit_form_data.add({ id: id(), visit_id: visitId, form_definition_id: general.id, data: { complaint: "", diagnosis: "", ...data }, rev: 1 });
}

/** A patient of the seed's clinic with no visit yet (the seed's own patients have theirs). */
async function newPatient() {
  const [template] = await db.patients.toArray();
  const patient = { ...template, id: id(), full_name: "مريض الملخص" };
  await db.patients.add(patient);
  return patient;
}

it("gathers what changed since the last completed visit from the store", async () => {
  const patient = await newPatient();
  const last = await visitOn(patient.id, "2026-08-24", VisitStatus.Completed, 80);
  await vitals(last.id, { weight: 68, systolic: 120, diastolic: 80 });
  const today = await visitOn(patient.id, "2026-12-28", VisitStatus.Arrived, 81);
  await vitals(today.id, { weight: 74 });
  await db.attachments.add({
    id: "att-1", org_id: patient.org_id, location_id: today.location_id, patient_id: patient.id, visit_id: null, kind: "lab", title: "صورة تحليل",
    taken_on: "2026-12-20", mime: "image/jpeg", size_bytes: 10, sha256: "a".repeat(64), width: 10, height: 10, has_thumb: false,
    created_by: today.created_by, created_at: "2026-12-20T09:00:00.000Z", removed_at: null, removed_by: null, rev: 1,
  });
  await db.follow_ups.add({
    id: id(), org_id: patient.org_id, location_id: last.location_id, patient_id: patient.id, practitioner_id: last.practitioner_id, visit_id: last.id,
    due_date: "2026-11-24", status: FollowUpStatus.Open, closed_reason: null, closed_by: null, closed_at: null, created_by: last.created_by,
    created_at: last.ended_at!, rev: 1,
  });
  await db.invoices.add({
    id: id(), org_id: patient.org_id, location_id: last.location_id, number: 900, issued_year: 2026, series: 1, visit_id: last.id,
    total: 30000, paid: 15000, status: InvoiceStatus.Partial, issued_at: last.ended_at!, rev: 1,
  } as never);

  const summary = await loadPrevisitSummary(db, today, NOW);

  expect(summary?.heading).toBe("اللي اتغيّر من آخر زيارة (24 / 8)");
  expect(summary?.lines.map((line) => `${line.label} ${line.value}`)).toEqual([
    "الوزن زاد 6 كيلو 68 ← 74",
    "مرفق جديد: صورة تحليل 20 / 12",
    "المتابعة: كانت المفروض 24 / 11",
    "متبقي: 150 ج.م",
  ]);
});

it("shows nothing for a patient's first visit", async () => {
  const patient = await newPatient();
  const first = await visitOn(patient.id, "2026-12-28", VisitStatus.Arrived, 82);
  expect(await loadPrevisitSummary(db, first, NOW)).toBeNull();
});
