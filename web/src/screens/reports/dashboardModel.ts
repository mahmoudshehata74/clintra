import { InvoiceStatus, PaymentMethod, type Invoice, type InvoiceItem, type Patient, type Payment, type Practitioner, type Service, type Visit } from "../../db/types";
import { formatDayMonthName } from "../../domain/displayDate";
import { formatSlashDayMonth } from "../../domain/slashDate";
import { addDaysToClinicDay, todayInCairo, type ClinicDay } from "../../domain/time";
import { VisitStatus } from "../../domain/visitStatus";
import { dayScreenStrings } from "../day/strings";

export type DashboardPeriod = "this_month" | "last_month" | "last_30_days" | "last_6_months";
export interface DashboardData {
  patients: readonly Patient[];
  visits: readonly Visit[];
  invoices: readonly Invoice[];
  invoiceItems: readonly InvoiceItem[];
  payments: readonly Payment[];
  practitioners: readonly Practitioner[];
  services: readonly Service[];
}
export interface DashboardPoint { label: string; value: number }
export interface DashboardBucket { label: string; invoiced: number; collected: number; newPatients: number; returningPatients: number }
export interface DashboardSummary {
  from: ClinicDay;
  to: ClinicDay;
  granularity: "day" | "month";
  completedVisits: number;
  /** No-shows in the range: noShowRate's numerator; completedVisits + noShows its denominator. */
  noShows: number;
  /** Distinct patients with a completed visit in the range. */
  patientsSeen: number;
  newPatients: number;
  collected: number;
  outstanding: number;
  noShowRate: number | null;
  buckets: DashboardBucket[];
  services: DashboardPoint[];
  methods: DashboardPoint[];
  doctorVisits: DashboardPoint[];
  doctors: { id: string; label: string }[];
}

function monthStart(day: ClinicDay, offset: number): ClinicDay {
  const [year, month] = day.split("-").map(Number);
  const date = new Date(Date.UTC(year, month - 1 + offset, 1));
  return `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, "0")}-01`;
}
function range(period: DashboardPeriod, today: ClinicDay): { from: ClinicDay; to: ClinicDay } {
  if (period === "this_month") return { from: monthStart(today, 0), to: today };
  if (period === "last_month") return { from: monthStart(today, -1), to: addDaysToClinicDay(monthStart(today, 0), -1) };
  if (period === "last_30_days") return { from: addDaysToClinicDay(today, -29), to: today };
  return { from: monthStart(today, -5), to: today };
}
const add = (map: Map<string, number>, key: string, amount: number) => map.set(key, (map.get(key) ?? 0) + amount);
const sortedTop = (map: Map<string, number>, limit = 8): DashboardPoint[] => [...map].filter(([, value]) => value > 0)
  .map(([label, value]) => ({ label, value })).sort((a, b) => b.value - a.value || a.label.localeCompare(b.label, "ar")).slice(0, limit);

/** All table scans are linear; maps hold each period bucket and cross-table join. */
export function buildDashboard(data: DashboardData, orgId: string, today: ClinicDay, period: DashboardPeriod = "this_month", practitionerId: string | null = null): DashboardSummary {
  const { from, to } = range(period, today);
  return buildDashboardRange(data, orgId, from, to, period === "last_6_months" ? "month" : "day", practitionerId);
}

/**
 * The dashboard's figures for any range of clinic days, both ends included:
 * what buildDashboard shows for a period, and what the weekly report counts
 * for a week (screens/reports/weeklyReportModel.ts), by the same rules.
 */
export function buildDashboardRange(data: DashboardData, orgId: string, from: ClinicDay, to: ClinicDay, granularity: "day" | "month", practitionerId: string | null = null): DashboardSummary {
  const bucketKey = (day: ClinicDay) => granularity === "month" ? day.slice(0, 7) : day;
  const inPeriod = (day: ClinicDay) => day >= from && day <= to;
  const dayCache = new Map<string, ClinicDay>();
  const dayOf = (instant: string) => {
    let day = dayCache.get(instant);
    if (!day) { day = todayInCairo(new Date(instant)); dayCache.set(instant, day); }
    return day;
  };
  const doctorsById = new Map<string, string>();
  const activeDoctors = new Set<string>();
  const doctorsWithData = new Set<string>();
  for (const doctor of data.practitioners) if (doctor.org_id === orgId) {
    doctorsById.set(doctor.id, doctor.full_name);
    if (doctor.is_active) activeDoctors.add(doctor.id);
  }
  const servicesById = new Map<string, string>();
  for (const service of data.services) if (service.org_id === orgId) servicesById.set(service.id, service.name);

  const firstCompleted = new Map<string, ClinicDay>();
  const patientsInPeriod = new Map<string, ClinicDay>();
  const patientsByBucket = new Map<string, Set<string>>();
  const doctorCounts = new Map<string, number>();
  let completedVisits = 0;
  let noShows = 0;
  for (const visit of data.visits) {
    if (visit.org_id !== orgId) continue;
    doctorsWithData.add(visit.practitioner_id);
    if (visit.status === VisitStatus.Completed) {
      const first = firstCompleted.get(visit.patient_id);
      if (!first || visit.visit_date < first) firstCompleted.set(visit.patient_id, visit.visit_date);
    }
    if (!inPeriod(visit.visit_date) || (practitionerId && visit.practitioner_id !== practitionerId)) continue;
    if (visit.status === VisitStatus.Completed) {
      completedVisits++;
      add(doctorCounts, visit.practitioner_id, 1);
      const firstInPeriod = patientsInPeriod.get(visit.patient_id);
      if (!firstInPeriod || visit.visit_date < firstInPeriod) patientsInPeriod.set(visit.patient_id, visit.visit_date);
      const key = bucketKey(visit.visit_date);
      let patients = patientsByBucket.get(key);
      if (!patients) { patients = new Set<string>(); patientsByBucket.set(key, patients); }
      patients.add(visit.patient_id);
    } else if (visit.status === VisitStatus.NoShow) noShows++;
  }

  const invoicesById = new Map<string, Invoice>();
  const invoicedByBucket = new Map<string, number>();
  let outstanding = 0;
  for (const invoice of data.invoices) {
    if (invoice.org_id === orgId) doctorsWithData.add(invoice.practitioner_id);
    if (invoice.org_id !== orgId || invoice.status === InvoiceStatus.Void || (practitionerId && invoice.practitioner_id !== practitionerId)) continue;
    invoicesById.set(invoice.id, invoice);
    outstanding += Math.max(0, invoice.total - invoice.paid);
    const day = dayOf(invoice.issued_at);
    if (inPeriod(day)) add(invoicedByBucket, bucketKey(day), invoice.total);
  }

  const invoiceServices = new Map<string, { label: string; total: number }[]>();
  for (const item of data.invoiceItems) {
    const invoice = invoicesById.get(item.invoice_id);
    if (invoice && inPeriod(dayOf(invoice.issued_at))) {
      const items = invoiceServices.get(invoice.id) ?? [];
      items.push({ label: servicesById.get(item.service_id) ?? item.description, total: item.total });
      invoiceServices.set(invoice.id, items);
    }
  }

  const collectedByBucket = new Map<string, number>();
  const methodTotals = new Map<string, number>();
  const collectedByInvoice = new Map<string, number>();
  let collected = 0;
  for (const payment of data.payments) {
    if (!invoicesById.has(payment.invoice_id)) continue;
    const day = dayOf(payment.created_at);
    if (!inPeriod(day)) continue;
    collected += payment.amount;
    add(collectedByBucket, bucketKey(day), payment.amount);
    add(methodTotals, payment.method, payment.amount);
    add(collectedByInvoice, payment.invoice_id, payment.amount);
  }
  const serviceTotals = new Map<string, number>();
  for (const [invoiceId, items] of invoiceServices) {
    const invoice = invoicesById.get(invoiceId)!;
    const paid = collectedByInvoice.get(invoiceId) ?? 0;
    if (invoice.total > 0) for (const item of items) add(serviceTotals, item.label, Math.round(paid * item.total / invoice.total));
  }

  const newByBucket = new Map<string, number>();
  const returningByBucket = new Map<string, number>();
  let newPatients = 0;
  for (const [patientId, day] of patientsInPeriod) if (firstCompleted.get(patientId) === day) newPatients++;
  for (const [key, patients] of patientsByBucket) {
    for (const patientId of patients) {
      if (bucketKey(firstCompleted.get(patientId)!) === key) add(newByBucket, key, 1);
      else add(returningByBucket, key, 1);
    }
  }

  const keys: ClinicDay[] = [];
  if (granularity === "day") for (let day = from; day <= to; day = addDaysToClinicDay(day, 1)) keys.push(day);
  else for (let day = from; day <= to; day = monthStart(day, 1)) keys.push(day);
  const spansYears = from.slice(0, 4) !== to.slice(0, 4);
  const buckets = keys.map((day) => {
    const key = bucketKey(day);
    return {
      label: granularity === "day" ? formatSlashDayMonth(day) : `${formatDayMonthName(day).replace(/^\d+ /, "")}${spansYears ? ` ${day.slice(0, 4)}` : ""}`,
      invoiced: invoicedByBucket.get(key) ?? 0,
      collected: collectedByBucket.get(key) ?? 0,
      newPatients: newByBucket.get(key) ?? 0,
      returningPatients: returningByBucket.get(key) ?? 0,
    };
  });
  const methodLabels: Record<PaymentMethod, string> = {
    [PaymentMethod.Cash]: dayScreenStrings.paymentMethodCash,
    [PaymentMethod.Card]: dayScreenStrings.paymentMethodCard,
    [PaymentMethod.Wallet]: dayScreenStrings.paymentMethodWallet,
    [PaymentMethod.Transfer]: dayScreenStrings.paymentMethodTransfer,
  };
  return {
    from, to, granularity, completedVisits, noShows, patientsSeen: patientsInPeriod.size, newPatients, collected, outstanding,
    noShowRate: completedVisits + noShows ? Math.round(noShows * 100 / (completedVisits + noShows)) : null,
    buckets, services: sortedTop(serviceTotals),
    methods: Object.values(PaymentMethod).map((method) => ({ label: methodLabels[method], value: methodTotals.get(method) ?? 0 })),
    doctorVisits: sortedTop(new Map([...doctorCounts].map(([id, value]) => [doctorsById.get(id) ?? "غير معروف", value]))),
    doctors: [...doctorsById].filter(([id]) => activeDoctors.has(id) || doctorsWithData.has(id))
      .map(([id, label]) => ({ id, label })),
  };
}
