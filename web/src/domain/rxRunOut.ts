import type { Prescription, PrescriptionItem } from "../db/types";
import { addDaysToClinicDay, todayInCairo, type ClinicDay } from "./time";

/** A drug's name as two lines are compared: trimmed, lower case, single spaces ("Amlodipine 5mg" = " amlodipine  5MG"). */
export function normaliseDrugName(name: string): string {
  return name.trim().toLowerCase().replace(/\s+/g, " ");
}

export interface RunOutItem {
  item: PrescriptionItem;
  prescription: Prescription;
  /** The last day the drug covers: the print day plus its days. */
  endDay: ClinicDay;
}

/**
 * A patient's drugs that have run out (docs/design-phase-2-4.md, P3; read
 * by P8's pre-visit summary): on a printed prescription, with a number of
 * days, not ongoing, whose print day (Cairo) plus those days is before
 * `today`, and that no later prescription of the same patient names again
 * (by normalised name). Ordered by prescription, then by position.
 */
export function runOutItems(
  prescriptions: readonly Prescription[],
  items: readonly PrescriptionItem[],
  patientId: string,
  today: ClinicDay,
): RunOutItem[] {
  const own = prescriptions
    .filter((prescription) => prescription.patient_id === patientId)
    .sort((a, b) => a.created_at.localeCompare(b.created_at));
  const itemsOf = (prescription: Prescription) =>
    items.filter((item) => item.prescription_id === prescription.id).sort((a, b) => a.position - b.position);

  const runOut: RunOutItem[] = [];
  own.forEach((prescription, index) => {
    if (prescription.printed_at === null) {
      return;
    }
    const printedDay = todayInCairo(new Date(prescription.printed_at));
    const laterNames = new Set(own.slice(index + 1).flatMap((later) => itemsOf(later).map((item) => normaliseDrugName(item.name))));
    for (const item of itemsOf(prescription)) {
      const days = item.duration_days ?? null;
      if (days === null || item.is_ongoing === true || laterNames.has(normaliseDrugName(item.name))) {
        continue;
      }
      const endDay = addDaysToClinicDay(printedDay, days);
      if (endDay < today) {
        runOut.push({ item, prescription, endDay });
      }
    }
  });
  return runOut;
}
