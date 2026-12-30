import { id } from "../domain/id";
import { cairoYear, type Instant } from "../domain/time";
import type { Membership, Prescription, PrescriptionItem, PrescriptionTemplate, PrescriptionTemplateItem, Visit } from "./types";

/** The demo's prescriptions sit in another device's number series, so this device's own numbers are untouched. */
export const DEMO_PRESCRIPTION_SERIES = 2;

const AMLODIPINE: PrescriptionTemplateItem = {
  name: "Amlodipine 5mg", form: "Tablet", instructions: "قرص مرة يوميًا", duration: "شهر", duration_days: 30, is_ongoing: false, note: null,
};
const BISOPROLOL: PrescriptionTemplateItem = {
  name: "Bisoprolol 2.5mg", form: "Tablet", instructions: "قرص الصبح", duration: "مستمر", duration_days: null, is_ongoing: true, note: null,
};
const PARACETAMOL: PrescriptionTemplateItem = {
  name: "Paracetamol 500mg", form: "Tablet", instructions: "قرص كل 8 ساعات عند اللزوم", duration: "5 أيام", duration_days: 5, is_ongoing: false, note: null,
};
const CETIRIZINE: PrescriptionTemplateItem = {
  name: "Cetirizine 10mg", form: "Tablet", instructions: "قرص بالليل", duration: "أسبوع", duration_days: 7, is_ongoing: false, note: null,
};
const OTRIVIN: PrescriptionTemplateItem = {
  name: "Otrivin 0.1%", form: "Nasal spray", instructions: "بخة في كل فتحة مرتين يوميًا", duration: "3 أيام", duration_days: 3, is_ongoing: false, note: "ما يزيدش عن 3 أيام",
};

export interface DemoPrescriptionRows {
  templates: PrescriptionTemplate[];
  prescriptions: Prescription[];
  items: PrescriptionItem[];
}

/**
 * The demo doctor's saved lists ("روشتات محفوظة", screen 24) and one earlier
 * printed prescription on a demo patient's completed visit, so "كرّر آخر
 * وصفة" and P8's run-out drugs have something to show. Invented drugs and
 * lists only. Pure: the caller writes the rows.
 */
export function buildDemoPrescriptions(sources: {
  owner: Membership;
  practitionerId: string;
  earlierVisit: Visit;
  printedAt: Instant;
  createdAt: Instant;
}): DemoPrescriptionRows {
  const { owner, practitionerId, earlierVisit, printedAt, createdAt } = sources;
  const template = (name: string, items: PrescriptionTemplateItem[]): PrescriptionTemplate => ({
    id: id(), org_id: owner.org_id, practitioner_id: practitionerId, name, items, archived_at: null, created_by: owner.id,
    created_at: createdAt, rev: 1,
  });
  const prescription: Prescription = {
    id: id(),
    org_id: earlierVisit.org_id,
    location_id: earlierVisit.location_id,
    visit_id: earlierVisit.id,
    patient_id: earlierVisit.patient_id,
    practitioner_id: earlierVisit.practitioner_id,
    series: DEMO_PRESCRIPTION_SERIES,
    issued_year: cairoYear(printedAt),
    number: 1,
    diagnosis: "ضغط عالي",
    printed_at: printedAt,
    created_by: owner.id,
    created_at: printedAt,
    rev: 1,
  };
  return {
    templates: [template("ضغط: أول شهر", [AMLODIPINE, BISOPROLOL]), template("نزلة برد", [PARACETAMOL, CETIRIZINE, OTRIVIN])],
    prescriptions: [prescription],
    items: [AMLODIPINE, BISOPROLOL].map((line, index) => ({ id: id(), prescription_id: prescription.id, ...line, position: index + 1, rev: 1 })),
  };
}
