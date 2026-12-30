import type { VisitResponseKind } from "../../db/types";
import { InvoiceStatus, type Invoice, type Visit } from "../../db/types";
import { arabicCount, type ArabicCountForms } from "../../domain/arabicText";
import { formatWeekdayDayMonth } from "../../domain/displayDate";
import { daysAgoPhrase, daysSince } from "../../domain/followUps";
import type { Piastres } from "../../domain/money";
import { addDaysToClinicDay, clockTimeInCairo, todayInCairo, type ClinicDay, type Instant } from "../../domain/time";
import { occupiesSlot, VisitStatus } from "../../domain/visitStatus";
import { formatMoneyAmount } from "../money";
import type { FollowUpsModel } from "../followUps/followUpsModel";
import type { DashboardData } from "../reports/dashboardModel";
import { MAX_RANGE_DAYS } from "../reports/reportsModel";
import { withDoctorPrefix } from "../day/doctorName";
import { buildWeeklyReport, lastFinishedWeek, noShowPercent, weekFigures, weekOf } from "../reports/weeklyReportModel";
import { morningStrings as M } from "./strings";

// The morning summary (screen 22, docs/design-phase-2-4.md's P2): the
// doctor's screen's first card, and above the owner's dashboard for an owner
// with no practitioner. Pure: the caller reads the rows and the clock.

/** Lines about money ("محتاج منك"'s invoices, the week's collected tile) need reports.view. */
export interface MorningAccess {
  /** The doctor whose day, tiles and missing diagnoses count; null counts every doctor's (an owner with no practitioner). */
  practitionerId: string | null;
  /**
   * The doctor whose owed invoices count: the one the unpaid-invoices report
   * opens on for this member (reportsModel.ts's fixedPractitionerId), so the
   * line and its report list the same invoices; null for every doctor's.
   */
  reportPractitionerId: string | null;
  /** The branch whose appointments today count (the doctor's screen's); null for every branch. */
  locationId: string | null;
  /** reports.view: money is shown. */
  money: boolean;
  /** Reads clinical text (domain/clinicalAccess.ts): the missing-diagnosis line. */
  clinical: boolean;
}

export interface MorningSources {
  orgId: string;
  /** Who is greeted: a doctor's name is greeted "د. {first name}". */
  greetName: string;
  isDoctor: boolean;
  data: DashboardData;
  /** The visit form's diagnosis per completed visit (db/visitForm.ts). */
  diagnosisByVisitId: ReadonlyMap<string, string>;
  followUps: Pick<FollowUpsModel, "overdue" | "stalled">;
  /** Open rows in the sync review (sync_review.needs_review). */
  syncReviews: number;
  /** Each visit's latest answer to its confirmation link (P9; domain/visitResponses.ts). */
  responseByVisitId?: ReadonlyMap<string, VisitResponseKind>;
  access: MorningAccess;
  now: Date;
}

export type MorningLineKind = "missing_diagnosis" | "overdue_follow_ups" | "stalled_plans" | "owed_invoices" | "sync_review" | "postpone_requests";

export interface MorningLine {
  kind: MorningLineKind;
  count: number;
  title: string;
  detail: string | null;
  action: string;
  /** missing_diagnosis: the oldest such visit, which "كمّله" opens; postpone_requests: the earliest one, which "شوفهم" shows. */
  visitId?: string;
}

export interface MorningTile {
  label: string;
  value: string;
  unit?: string;
  sub?: string;
  tone?: "ok" | "copper" | "warn";
}

export interface MorningSummary {
  greeting: string;
  /** "الأحد 27 ديسمبر · أول ميعاد 5:00" — the first appointment omitted when there is none. */
  dateLine: string;
  tiles: MorningTile[];
  lines: MorningLine[];
}

/** A completed visit without a diagnosis is listed for this many days, today included. */
export const MISSING_DIAGNOSIS_DAYS = 7;
/** An invoice still owed is listed once it is more than this many days old. */
export const OWED_AFTER_DAYS = 7;

/**
 * The days an owed invoice is counted from, and the range "شوفهم" opens the
 * unpaid-invoices report on: issued more than a week ago, within the longest
 * range a report takes, so the line and the report list the same invoices.
 */
export function owedReportRange(today: ClinicDay): { from: ClinicDay; to: ClinicDay } {
  const to = addDaysToClinicDay(today, -(OWED_AFTER_DAYS + 1));
  return { from: addDaysToClinicDay(to, -(MAX_RANGE_DAYS - 1)), to };
}

const VISIT_FORMS: ArabicCountForms = { one: M.visitOne, two: M.visitTwo, few: M.visitFew, many: M.visitMany };
const SESSION_FORMS: ArabicCountForms = { one: M.sessionOne, two: M.sessionTwo, few: M.sessionFew, many: M.sessionMany };

function counted(count: number, forms: ArabicCountForms): string {
  const { numeral, words } = arabicCount(count, forms);
  return numeral === null ? words : `${numeral} ${words}`;
}

/** "5:00", "17:30": the app's 24-hour clock without a leading zero. */
function shortClock(instant: Instant): string {
  return clockTimeInCairo(instant).replace(/^0(\d)/, "$1");
}

/** "اليوم": "النهارده", "امبارح", "من 3 أيام". */
function dayPhrase(day: ClinicDay, today: ClinicDay): string {
  const days = daysSince(day, today);
  return days === 0 ? M.today : daysAgoPhrase(days);
}

export function buildMorningSummary(sources: MorningSources): MorningSummary {
  const today = todayInCairo(sources.now);
  const { access, data, orgId } = sources;
  const mine = (visit: Pick<Visit, "org_id" | "practitioner_id">) =>
    visit.org_id === orgId && (access.practitionerId === null || visit.practitioner_id === access.practitionerId);

  const todays = data.visits.filter(
    (visit) => mine(visit) && (access.locationId === null || visit.location_id === access.locationId)
      && visit.visit_date === today && occupiesSlot(visit.status),
  );
  const first = todays
    .map((visit) => visit.scheduled_at)
    .filter((at): at is Instant => at !== null)
    .sort()[0];
  const firstName = sources.greetName.trim().split(/\s+/)[0] ?? "";
  const greeting = `${M.greeting} ${sources.isDoctor ? withDoctorPrefix(firstName) : firstName}`.trim();
  const dateLine = [formatWeekdayDayMonth(today), first ? `${M.firstAppointment} ${shortClock(first)}` : null]
    .filter(Boolean)
    .join(" · ");

  const lines: MorningLine[] = [];
  if (access.clinical && sources.isDoctor) {
    const since = addDaysToClinicDay(today, -(MISSING_DIAGNOSIS_DAYS - 1));
    const missing = data.visits
      .filter((visit) => mine(visit) && visit.status === VisitStatus.Completed && visit.visit_date >= since && visit.visit_date <= today)
      .filter((visit) => (sources.diagnosisByVisitId.get(visit.id) ?? "").trim() === "")
      .sort((a, b) => a.visit_date.localeCompare(b.visit_date) || a.id.localeCompare(b.id));
    if (missing.length > 0) {
      const oldest = missing[0];
      const patientName = data.patients.find((patient) => patient.id === oldest.patient_id)?.full_name ?? null;
      lines.push({
        kind: "missing_diagnosis",
        count: missing.length,
        title: missing.length === 1
          ? `${M.visitOne} ${dayPhrase(oldest.visit_date, today)} ${M.withoutDiagnosis}`
          : `${counted(missing.length, VISIT_FORMS)} ${M.withoutDiagnosis}`,
        detail: missing.length === 1 ? patientName : `${M.oldestFem} ${dayPhrase(oldest.visit_date, today)}`,
        action: M.complete,
        visitId: oldest.id,
      });
    }
  }
  // As the follow-ups page lists them for this member ("شوفهم" opens it): already scoped by followUpsModel.ts.
  const overdue = sources.followUps.overdue;
  if (overdue.length > 0) {
    const oldest = overdue.reduce((min, row) => (row.dueDate < min ? row.dueDate : min), overdue[0].dueDate);
    lines.push({
      kind: "overdue_follow_ups",
      count: overdue.length,
      title: M.overdueFollowUps,
      detail: `${M.oldestPlural} ${daysAgoPhrase(daysSince(oldest, today))}`,
      action: M.see,
    });
  }
  const stalled = sources.followUps.stalled;
  if (stalled.length > 0) {
    const sessions = stalled.reduce((sum, row) => sum + row.sessionsLeft, 0);
    lines.push({
      kind: "stalled_plans",
      count: stalled.length,
      title: M.stalledPlans,
      detail: `${counted(sessions, SESSION_FORMS)} ${M.notDoneYet}`,
      action: M.see,
    });
  }
  if (access.money) {
    const range = owedReportRange(today);
    const owed = data.invoices.filter((invoice: Invoice) => {
      const issued = todayInCairo(new Date(invoice.issued_at));
      return (
        invoice.org_id === orgId &&
        (access.reportPractitionerId === null || invoice.practitioner_id === access.reportPractitionerId) &&
        invoice.status !== InvoiceStatus.Void &&
        invoice.total - invoice.paid > 0 &&
        issued >= range.from &&
        issued <= range.to
      );
    });
    if (owed.length > 0) {
      const total = owed.reduce((sum, invoice) => sum + (invoice.total - invoice.paid), 0) as Piastres;
      lines.push({
        kind: "owed_invoices",
        count: new Set(owed.map((invoice) => invoice.patient_id)).size,
        title: M.owedInvoices,
        detail: `${formatMoneyAmount(total)} ${M.currency}`,
        action: M.see,
      });
    }
  }
  // Patients who asked from the link to move their appointment today or tomorrow (P9): the front desk calls them.
  const tomorrow = addDaysToClinicDay(today, 1);
  const postponing = data.visits
    .filter((visit) => visit.org_id === orgId && (visit.visit_date === today || visit.visit_date === tomorrow)
      && (visit.status === VisitStatus.Booked || visit.status === VisitStatus.Confirmed)
      && (access.practitionerId === null || visit.practitioner_id === access.practitionerId)
      && (access.locationId === null || visit.location_id === access.locationId)
      && sources.responseByVisitId?.get(visit.id) === "postpone")
    .sort((a, b) => (a.visit_date + (a.scheduled_at ?? "")).localeCompare(b.visit_date + (b.scheduled_at ?? "")));
  if (postponing.length > 0) {
    lines.push({ kind: "postpone_requests", count: postponing.length, title: M.postponeRequests, detail: M.postponeRequestsDetail,
      action: M.see, visitId: postponing[0].id });
  }
  if (sources.syncReviews > 0) {
    lines.push({ kind: "sync_review", count: sources.syncReviews, title: M.syncReview, detail: null, action: M.review });
  }

  const tiles: MorningTile[] = [{ label: M.tileToday, value: String(todays.length) }];
  if (access.money) {
    const weekToDate = { from: weekOf(today).from, to: today };
    const collected = weekFigures(data, orgId, weekToDate, access.practitionerId).collected;
    tiles.push({ label: M.tileWeekCollected, value: formatMoneyAmount(collected), unit: M.currency, sub: M.sinceSaturday, tone: "copper" });
  }
  const lastWeek = buildWeeklyReport(data, orgId, lastFinishedWeek(today), access.practitionerId);
  const lastRate = noShowPercent(lastWeek.current);
  const beforeRate = noShowPercent(lastWeek.previous);
  tiles.push({
    label: M.tileLastWeekNoShow,
    value: lastRate === null ? `${lastWeek.current.noShows} ${M.of} ${lastWeek.current.completed + lastWeek.current.noShows}` : `${lastRate}%`,
    ...(lastRate !== null && beforeRate !== null ? { sub: `${M.was} ${beforeRate}%` } : {}),
    tone: lastRate !== null && beforeRate !== null && lastRate > beforeRate ? "warn" : "ok",
  });
  const needs = lines.reduce((sum, line) => sum + line.count, 0);
  tiles.push({ label: M.tileNeeds, value: String(needs), ...(needs > 0 ? { tone: "warn" as const } : {}) });

  return { greeting, dateLine, tiles, lines };
}

/** The device preference key that closes the summary for a member until the next day ("اقفله لحد بكرة"). */
export function morningClosedKey(membershipId: string): string {
  return `morning_summary_closed:${membershipId}`;
}
