import { id } from "../domain/id";
import type { Piastres } from "../domain/money";
import { addDaysToClinicDay, cairoInstant, type ClinicDay, type Instant } from "../domain/time";
import { VisitSource } from "../domain/visitSource";
import { CancelReason, VisitStatus } from "../domain/visitStatus";
import {
  InvoiceStatus,
  PaymentMethod,
  type Invoice,
  type InvoiceItem,
  type Membership,
  type Patient,
  type Payment,
  type Service,
  type Visit,
  type VisitFormData,
} from "./types";

/** The number series the history's invoices and receipts sit in: another device's, so this one's own numbers are untouched. */
export const HISTORY_SERIES = 2;

/** The history's visits take day positions from here on, so a booking made on those days keeps 1 up. */
export const HISTORY_FIRST_POSITION = 100;

/** Each doctor's visits per day, Saturday to Friday: the last finished week, then the week before. */
const SLOTS_DOCTOR_DAYS = { last: [9, 11, 10, 12, 10, 0, 0], previous: [8, 9, 10, 8, 12, 0, 0] } as const;
const QUEUE_DOCTOR_DAYS = { last: [3, 2, 3, 2, 3, 0, 0], previous: [2, 3, 2, 3, 2, 0, 0] } as const;

const NAMES: readonly [string, "male" | "female"][] = [
  ["هبة عادل", "female"], ["شريف منير", "male"], ["دعاء حسين", "female"], ["وائل رشدي", "male"], ["إيمان صبري", "female"],
  ["طارق عزت", "male"], ["سماح فاروق", "female"], ["حازم جلال", "male"], ["رحاب نبيل", "female"], ["أيمن شوقي", "male"],
  ["نهى مختار", "female"], ["عمرو بهجت", "male"], ["منى سليمان", "female"], ["خالد رأفت", "male"], ["ريهام كمال", "female"],
  ["مصطفى زكي", "male"], ["أسماء طلعت", "female"], ["هشام عبد الله", "male"], ["لبنى فتحي", "female"], ["ماجد سامي", "male"],
];
const DIAGNOSES = ["التهاب في الحلق", "ضغط عالي متابعة", "حساسية موسمية", "نزلة برد", "ألم في الضهر", "التهاب معدة"] as const;
const COMPLAINTS = ["كحة من يومين", "صداع ودوخة", "عطس ورشح", "سخونية خفيفة", "ألم مع الحركة", "حموضة بعد الأكل"] as const;

export interface WeeklyHistorySources {
  orgId: string;
  locationId: string;
  slotsDoctorId: string;
  queueDoctorId: string | null;
  owner: Membership;
  services: readonly Service[];
  formDefinitionId: string;
  today: ClinicDay;
  createdAt: Instant;
  /** "practitioner|day" pairs that already hold visits (the seed's own day): left empty here, so no slot is taken twice. */
  busy: ReadonlySet<string>;
}

export interface WeeklyHistoryRows {
  patients: Patient[];
  visits: Visit[];
  invoices: Invoice[];
  invoiceItems: InvoiceItem[];
  payments: Payment[];
  forms: VisitFormData[];
}

/** The Saturday that starts the last finished Saturday-to-Friday week before `today`. */
function lastFinishedSaturday(today: ClinicDay): ClinicDay {
  const weekday = new Date(`${today}T00:00:00Z`).getUTCDay();
  return addDaysToClinicDay(today, -((weekday + 1) % 7) - 7);
}

/**
 * The demo clinic's last two finished weeks (`?demo=1`, docs/design-phase-2-4.md's
 * P2), so the weekly report and the morning summary read like a real week:
 * both doctors' visits, a few missed and cancelled, every completed one with
 * its invoice paid in cash and a diagnosis, except the slots doctor's last
 * completed visit, left without one for the morning summary's "من غير تشخيص".
 * Invented patients only. Pure: the caller writes the rows.
 */
export function buildWeeklyHistory(sources: WeeklyHistorySources): WeeklyHistoryRows {
  const { orgId, locationId, owner, services, today, createdAt } = sources;
  const patients: Patient[] = NAMES.map(([fullName, gender], index) => ({
    id: id(),
    org_id: orgId,
    full_name: fullName,
    phone: `+2010055502${String(index).padStart(2, "0")}`,
    gender,
    birth_year: 1960 + ((index * 7) % 40),
    note: null,
    created_at: createdAt,
    archived_at: null,
    rev: 1,
  }));
  const rows: WeeklyHistoryRows = { patients, visits: [], invoices: [], invoiceItems: [], payments: [], forms: [] };
  const lastSaturday = lastFinishedSaturday(today);
  const service = services[0];
  let sequence = 0;
  let number = 0;
  let unfinishedVisitId: string | null = null;

  const doctors = [
    { practitionerId: sources.slotsDoctorId, days: SLOTS_DOCTOR_DAYS, slots: true },
    ...(sources.queueDoctorId ? [{ practitionerId: sources.queueDoctorId, days: QUEUE_DOCTOR_DAYS, slots: false }] : []),
  ];
  // The week before first, so a patient's first visit is the earliest one.
  for (const [weekIndex, weekKey] of [[1, "previous"], [0, "last"]] as const) {
    const saturday = addDaysToClinicDay(lastSaturday, -7 * weekIndex);
    for (const doctor of doctors) {
      doctor.days[weekKey].forEach((count, dayIndex) => {
        const day = addDaysToClinicDay(saturday, dayIndex);
        if (sources.busy.has(`${doctor.practitionerId}|${day}`)) {
          return;
        }
        for (let position = 1; position <= count; position++) {
          sequence++;
          const minute = 17 * 60 + (position - 1) * 15;
          const clock = (minutes: number) => `${String(Math.floor(minutes / 60)).padStart(2, "0")}:${String(minutes % 60).padStart(2, "0")}`;
          // Waits run longer the week before (28 against 21 minutes, at the middle).
          const wait = (weekKey === "previous" ? 22 : 15) + ((sequence * 5) % 13);
          const consult = 9 + ((sequence * 3) % 7);
          const status = sequence % 11 === 0 ? VisitStatus.NoShow : sequence % 17 === 0 ? VisitStatus.Cancelled : VisitStatus.Completed;
          const patient = patients[(sequence * 7) % patients.length];
          const scheduledAt = doctor.slots ? cairoInstant(day, clock(minute)) : null;
          const completed = status === VisitStatus.Completed;
          const visit: Visit = {
            id: id(),
            org_id: orgId,
            location_id: locationId,
            practitioner_id: doctor.practitionerId,
            patient_id: patient.id,
            service_id: service.id,
            care_plan_item_id: null,
            visit_date: day,
            // From 100, clear of the positions a day's own bookings take (1 up).
            position: HISTORY_FIRST_POSITION + position,
            scheduled_at: scheduledAt,
            ...(scheduledAt ? { unique_scheduled_at: scheduledAt } : {}),
            status,
            is_overbooked: false,
            source: VisitSource.Phone,
            arrived_at: completed ? cairoInstant(day, clock(minute - 5)) : null,
            started_at: completed ? cairoInstant(day, clock(minute - 5 + wait)) : null,
            ended_at: completed ? cairoInstant(day, clock(minute - 5 + wait + consult)) : null,
            cancel_reason: status === VisitStatus.Cancelled ? CancelReason.Patient : null,
            rescheduled_from: null,
            created_by: owner.id,
            created_at: createdAt,
            note: null,
            rev: 1,
          };
          rows.visits.push(visit);
          if (!completed) {
            continue;
          }
          number++;
          const issuedAt = visit.ended_at as Instant;
          const invoice: Invoice = {
            id: id(),
            org_id: orgId,
            location_id: locationId,
            number,
            issued_year: Number(day.slice(0, 4)),
            series: HISTORY_SERIES,
            patient_id: patient.id,
            practitioner_id: doctor.practitionerId,
            visit_id: visit.id,
            total: service.default_price,
            paid: service.default_price,
            status: InvoiceStatus.Paid,
            issued_at: issuedAt,
            rev: 1,
          };
          rows.invoices.push(invoice);
          rows.invoiceItems.push({
            id: id(),
            invoice_id: invoice.id,
            service_id: service.id,
            description: service.name,
            qty: 1,
            unit_price: service.default_price,
            total: service.default_price,
            rev: 1,
          });
          rows.payments.push({
            id: id(),
            invoice_id: invoice.id,
            location_id: locationId,
            amount: service.default_price as Piastres,
            method: PaymentMethod.Cash,
            receipt_number: String(number),
            series: HISTORY_SERIES,
            note: null,
            after_close: false,
            created_by: owner.id,
            created_at: issuedAt,
            rev: 1,
          });
          rows.forms.push({
            id: id(),
            visit_id: visit.id,
            form_definition_id: sources.formDefinitionId,
            data: { complaint: COMPLAINTS[sequence % COMPLAINTS.length], diagnosis: DIAGNOSES[sequence % DIAGNOSES.length] },
            rev: 1,
          });
          if (doctor.slots) {
            unfinishedVisitId = visit.id;
          }
        }
      });
    }
  }
  rows.forms = rows.forms.filter((form) => form.visit_id !== unfinishedVisitId);
  return rows;
}
