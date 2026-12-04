import type { Page } from "@playwright/test";
import { InvoiceStatus, PaymentMethod, type Invoice, type InvoiceItem, type Patient, type Payment, type Practitioner, type Service, type Visit } from "../src/db/types";
import { addDaysToClinicDay, cairoInstant, type ClinicDay } from "../src/domain/time";
import type { Piastres } from "../src/domain/money";
import { VisitStatus } from "../src/domain/visitStatus";
import { putRows, readStore, SEEDED_DAY } from "./support";

const money = (value: number) => value as Piastres;
const serviceNames = ["كشف", "متابعة", "أشعة", "تحاليل", "رسم قلب", "استشارة"];
const methods = [PaymentMethod.Cash, PaymentMethod.Card, PaymentMethod.Wallet, PaymentMethod.Transfer];

function monthStart(today: ClinicDay, offset: number): ClinicDay {
  const [year, month] = today.split("-").map(Number);
  const date = new Date(Date.UTC(year, month - 1 + offset, 1));
  return `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, "0")}-01`;
}

/** Historical records for dashboard screenshots; all dates stop at the displayed day. */
export async function seedRichDashboard(page: Page): Promise<void> {
  const [sampleVisit] = await readStore<Visit>(page, "visits");
  const [samplePatient] = await readStore<Patient>(page, "patients");
  const [sampleService] = await readStore<Service>(page, "services");
  const doctors = (await readStore<Practitioner>(page, "practitioners")).slice(0, 2);
  if (!sampleVisit || !samplePatient || !sampleService || doctors.length !== 2) throw new Error("Dashboard seed needs the demo clinic");

  const rows: { store: string; value: unknown }[] = [];
  const patients = new Set<string>();
  const services = serviceNames.map((name, index): Service => ({
    ...sampleService, id: `dashboard-service-${index}`, name,
    default_price: money(80_000 + index * 25_000),
  }));
  for (const service of services) rows.push({ store: "services", value: service });

  for (let monthIndex = 0; monthIndex < 6; monthIndex++) {
    const start = monthStart(SEEDED_DAY, monthIndex - 5);
    for (let doctorIndex = 0; doctorIndex < doctors.length; doctorIndex++) {
      const doctor = doctors[doctorIndex];
      for (let visitIndex = 0; visitIndex < 6; visitIndex++) {
        const candidate = addDaysToClinicDay(start, visitIndex * 4);
        const day = candidate > SEEDED_DAY ? SEEDED_DAY : candidate;
        const instant = cairoInstant(day, "10:00");
        const id = `dashboard-${monthIndex}-${doctorIndex}-${visitIndex}`;
        const patientId = visitIndex < 2 ? `dashboard-patient-${id}` : `dashboard-patient-repeat-${doctorIndex}-${visitIndex}`;
        if (!patients.has(patientId)) {
          patients.add(patientId);
          rows.push({ store: "patients", value: {
            ...samplePatient, id: patientId, full_name: `مريض ${monthIndex + 1} ${doctorIndex + 1} ${visitIndex + 1}`,
            created_at: instant,
          } satisfies Patient });
        }
        const service = services[(monthIndex + doctorIndex + visitIndex) % services.length];
        const noShow = visitIndex === 5;
        rows.push({ store: "visits", value: {
          ...sampleVisit, id: `dashboard-visit-${id}`, practitioner_id: doctor.id, patient_id: patientId,
          service_id: service.id, visit_date: day, position: 20 + doctorIndex * 10 + visitIndex,
          scheduled_at: null, unique_scheduled_at: undefined, status: noShow ? VisitStatus.NoShow : VisitStatus.Completed,
          arrived_at: noShow ? null : instant, started_at: noShow ? null : instant,
          ended_at: noShow ? null : cairoInstant(day, "10:20"),
          cancel_reason: noShow ? "no_show" : null, created_at: instant,
        } satisfies Visit });
        if (noShow) continue;

        const total = money(80_000 + ((monthIndex + doctorIndex + visitIndex) % 6) * 25_000);
        const status = visitIndex === 4 ? InvoiceStatus.Void : visitIndex === 2 ? InvoiceStatus.Partial : InvoiceStatus.Paid;
        const paid = status === InvoiceStatus.Void ? money(0) : status === InvoiceStatus.Partial ? money(Math.round(total * 0.45)) : total;
        const invoiceId = `dashboard-invoice-${id}`;
        rows.push({ store: "invoices", value: {
          id: invoiceId, org_id: sampleVisit.org_id, location_id: sampleVisit.location_id,
          number: 10_000 + monthIndex * 100 + doctorIndex * 10 + visitIndex,
          issued_year: Number(day.slice(0, 4)), series: 1, patient_id: patientId,
          practitioner_id: doctor.id, visit_id: `dashboard-visit-${id}`,
          total, paid, status, issued_at: instant, rev: 1,
        } satisfies Invoice });
        rows.push({ store: "invoice_items", value: {
          id: `dashboard-item-${id}`, invoice_id: invoiceId, service_id: service.id,
          description: service.name, qty: 1, unit_price: total, total, rev: 1,
        } satisfies InvoiceItem });
        if (paid > 0) rows.push({ store: "payments", value: {
          id: `dashboard-payment-${id}`, invoice_id: invoiceId, location_id: sampleVisit.location_id,
          amount: paid, method: methods[(doctorIndex * 5 + visitIndex) % methods.length],
          receipt_number: String(10_000 + monthIndex * 100 + doctorIndex * 10 + visitIndex),
          series: 1, note: null, after_close: false, created_by: sampleVisit.created_by,
          created_at: instant, rev: 1,
        } satisfies Payment });
      }
    }
  }
  await putRows(page, rows);
}
