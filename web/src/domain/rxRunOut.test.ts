import { describe, expect, it } from "vitest";
import type { Prescription, PrescriptionItem } from "../db/types";
import { cairoInstant } from "./time";
import { normaliseDrugName, runOutItems } from "./rxRunOut";

function prescription(id: string, printedDay: string | null, overrides: Partial<Prescription> = {}): Prescription {
  return {
    id, org_id: "org-1", location_id: "loc-1", visit_id: `visit-${id}`, patient_id: "p-1", practitioner_id: "doc-1", series: 1,
    issued_year: 2026, number: 1, diagnosis: null, printed_at: printedDay === null ? null : cairoInstant(printedDay, "10:00"),
    created_by: "m-1", created_at: cairoInstant(printedDay ?? "2026-12-20", "09:00"), rev: 1, ...overrides,
  };
}

function item(id: string, prescriptionId: string, name: string, days: number | null, ongoing = false): PrescriptionItem {
  return {
    id, prescription_id: prescriptionId, name, form: null, instructions: "قرص", duration: null, duration_days: days,
    is_ongoing: ongoing, note: null, position: 1, rev: 1,
  };
}

describe("normaliseDrugName", () => {
  it("compares names trimmed, case-blind and with single spaces", () => {
    expect(normaliseDrugName("  Amlodipine   5mg ")).toBe(normaliseDrugName("amlodipine 5MG"));
    expect(normaliseDrugName("Amlodipine 5mg")).not.toBe(normaliseDrugName("Amlodipine 10mg"));
  });
});

describe("runOutItems", () => {
  it("lists a printed drug whose days ended before today, from its print day", () => {
    const rx = prescription("rx-1", "2026-11-01");
    const items = [item("a", "rx-1", "Amlodipine 5mg", 30), item("b", "rx-1", "Omeprazole 20mg", 60)];
    // 1 November + 30 days = 1 December: run out from 2 December.
    expect(runOutItems([rx], items, "p-1", "2026-12-01").map((row) => row.item.id)).toEqual([]);
    expect(runOutItems([rx], items, "p-1", "2026-12-02")).toEqual([{ item: items[0], prescription: rx, endDay: "2026-12-01" }]);
  });

  it("leaves out an ongoing drug, one with no number, an unprinted prescription, and another patient's", () => {
    const printed = prescription("rx-1", "2026-11-01");
    const draft = prescription("rx-2", null);
    const other = prescription("rx-3", "2026-11-01", { patient_id: "p-2" });
    const items = [
      item("ongoing", "rx-1", "Levothyroxine", null, true),
      item("none", "rx-1", "Paracetamol", null),
      item("draft", "rx-2", "Ibuprofen", 3),
      item("other", "rx-3", "Cetirizine", 5),
    ];
    expect(runOutItems([printed, draft, other], items, "p-1", "2026-12-27")).toEqual([]);
  });

  it("leaves out a drug a later prescription of the patient names again, by normalised name", () => {
    const first = prescription("rx-1", "2026-10-01");
    const later = prescription("rx-2", "2026-11-01");
    const items = [item("a", "rx-1", "Amlodipine 5mg", 30), item("b", "rx-1", "Bisoprolol 2.5mg", 30), item("c", "rx-2", " amlodipine  5MG", 30)];
    expect(runOutItems([first, later], items, "p-1", "2026-12-27").map((row) => row.item.id)).toEqual(["b", "c"]);
  });

  it("reads the print day as the clinic's: printed at 00:30 Cairo is the evening before's day, at 06:00 that day's", () => {
    const late = prescription("rx-1", null, { printed_at: cairoInstant("2026-12-01", "00:30") });
    expect(runOutItems([late], [item("a", "rx-1", "X", 1)], "p-1", "2026-12-03").map((row) => row.endDay)).toEqual(["2026-12-01"]);
    const morning = prescription("rx-1", null, { printed_at: cairoInstant("2026-12-01", "06:00") });
    expect(runOutItems([morning], [item("a", "rx-1", "X", 1)], "p-1", "2026-12-03").map((row) => row.endDay)).toEqual(["2026-12-02"]);
  });

  it("is empty with no prescriptions", () => {
    expect(runOutItems([], [], "p-1", "2026-12-27")).toEqual([]);
  });
});
