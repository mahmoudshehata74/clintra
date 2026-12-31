import {
  CarePlanStatus,
  FollowUpStatus,
  type CarePlan,
  type CarePlanItem,
  type FollowUp,
  type Membership,
  type Message,
  type Patient,
  type Visit,
} from "../../db/types";
import {
  carePlanStalledDays,
  CarePlanSessionState,
  countedSessions,
  deriveCarePlanSessions,
  isCarePlanOngoing,
  nextSuggestedSession,
  type CarePlanSession,
} from "../../domain/carePlan";
import { daysSince, followUpProgress, followUpStands, lastFollowUpReminder } from "../../domain/followUps";
import type { Piastres } from "../../domain/money";
import { normalizeEgyptianPhone } from "../../domain/phone";
import { LocationScope, PractitionerScope } from "../../domain/scope";
import { addDaysToClinicDay, calendarDayInCairo, type ClinicDay, type Instant } from "../../domain/time";
import { occupiesSlot, VisitStatus } from "../../domain/visitStatus";

// The follow-ups page (screen 20, docs/design-phase-2-4.md's P1): four lists
// with counts, built from what the device holds. Pure — the caller reads the
// rows and the clock.

export type FollowUpsTab = "overdue" | "week" | "stalled" | "lapsed";

/** A patient is "غاب من زمان" once their last completed visit is more than this many days ago. */
export const LAPSED_AFTER_DAYS = 180;

/** "جاية الأسبوع ده": due today or in the six days after. */
export const WEEK_DAYS = 7;

/** The lapsed list shows this many at a time ("اعرض أكتر"). */
export const LAPSED_PAGE_SIZE = 50;

/** Who is looking: their organization, and the branches and doctors their scope lists. */
export interface FollowUpsAccess {
  membership: Pick<Membership, "org_id" | "location_scope" | "practitioner_scope" | "practitioner_id">;
  listedLocationIds: ReadonlySet<string>;
  listedPractitionerIds: ReadonlySet<string>;
}

export interface FollowUpsSources {
  followUps: readonly FollowUp[];
  visits: readonly Visit[];
  patients: readonly Patient[];
  carePlans: readonly CarePlan[];
  carePlanItems: readonly CarePlanItem[];
  /** The doctors' names, by id. */
  practitionerNames: ReadonlyMap<string, string>;
  serviceNames: ReadonlyMap<string, string>;
  messages: readonly Pick<Message, "visit_id" | "template_key" | "attempted_at">[];
  access: FollowUpsAccess;
  now: Date;
}

interface PatientFacts {
  patientId: string;
  name: string;
  /** Whether the patient has a usable mobile number. */
  hasPhone: boolean;
  /** E.164, for display; null without one. */
  phone: string | null;
  /** patients.gender is "female": the row's verbs agree with her. */
  female: boolean;
}

export interface FollowUpRow extends PatientFacts {
  kind: "follow_up";
  followUp: FollowUp;
  doctorName: string;
  dueDate: ClinicDay;
  /** When a follow-up reminder was last opened for it, or null. */
  lastReminderAt: Instant | null;
}

export interface StalledRow extends PatientFacts {
  kind: "stalled";
  plan: CarePlan;
  /** Sessions done, and the sessions that count (not skipped). */
  done: number;
  total: number;
  stalledDays: number;
  /** The next suggested session — what "احجز الجلسة" books — and the visit a reminder is sent on. */
  next: CarePlanSession;
  /** The plan's latest visit with a booking: the send sheet's visit. */
  lastVisitId: string | null;
  sessionsLeft: number;
  valueLeft: Piastres;
}

export interface LapsedRow extends PatientFacts {
  kind: "lapsed";
  lastVisit: Visit;
  doctorName: string;
}

export interface FollowUpsModel {
  overdue: FollowUpRow[];
  week: FollowUpRow[];
  stalled: StalledRow[];
  stalledTiles: { patients: number; sessionsLeft: number; valueLeft: Piastres };
  lapsed: LapsedRow[];
  /** The distinct patients across the four lists (the card head's badge). */
  patientCount: number;
}

function inScope(row: { org_id: string; location_id: string; practitioner_id: string }, access: FollowUpsAccess): boolean {
  const { membership } = access;
  if (row.org_id !== membership.org_id) {
    return false;
  }
  if (membership.location_scope !== LocationScope.All && !access.listedLocationIds.has(row.location_id)) {
    return false;
  }
  switch (membership.practitioner_scope) {
    case PractitionerScope.All:
      return true;
    case PractitionerScope.Self:
      return row.practitioner_id === membership.practitioner_id;
    default:
      return access.listedPractitionerIds.has(row.practitioner_id);
  }
}

function patientFacts(patient: Patient): PatientFacts {
  const phone = patient.phone === null ? null : normalizeEgyptianPhone(patient.phone);
  return {
    patientId: patient.id,
    name: patient.full_name,
    hasPhone: phone !== null && phone.ok,
    phone: phone !== null && phone.ok ? phone.value : null,
    female: patient.gender === "female",
  };
}

function isArchived(patient: Patient): boolean {
  return (patient.archived_at ?? null) !== null;
}

/**
 * The four lists:
 * - overdue: open follow-ups, neither booked nor done, due before today; the oldest first;
 * - week: the same, due today or in the next six days; the soonest first;
 * - stalled: active plans carePlanStalledDays calls stalled; the longest stalled first;
 * - lapsed: patients not archived whose last completed visit is more than 180
 *   days ago, with nothing booked, no follow-up still waiting (one they came
 *   back for does not count) and no plan under way;
 *   the most recent last visit first.
 * An archived patient is in none of them. Only rows the membership may see
 * count (its organization, branches and doctors); a patient's lapse is
 * judged from the visits it may see.
 */
export function buildFollowUpsModel(sources: FollowUpsSources): FollowUpsModel {
  const today = calendarDayInCairo(sources.now);
  const weekEnd = addDaysToClinicDay(today, WEEK_DAYS - 1);
  const patientsById = new Map(sources.patients.map((patient) => [patient.id, patient]));
  const visible = sources.visits.filter((visit) => inScope(visit, sources.access));
  const visitsById = new Map(sources.visits.map((visit) => [visit.id, visit]));
  const visitsByPatient = new Map<string, Visit[]>();
  for (const visit of visible) {
    visitsByPatient.set(visit.patient_id, [...(visitsByPatient.get(visit.patient_id) ?? []), visit]);
  }
  // The doctor is named only when the clinic has more than one (screen 20 names one row's doctor, not every row's).
  const doctorName = (practitionerId: string) =>
    sources.practitionerNames.size > 1 ? (sources.practitionerNames.get(practitionerId) ?? "") : "";

  const overdue: FollowUpRow[] = [];
  const week: FollowUpRow[] = [];
  const openFollowUpPatients = new Set<string>();
  for (const followUp of sources.followUps) {
    if (followUp.status !== FollowUpStatus.Open || !inScope(followUp, sources.access)) {
      continue;
    }
    const patient = patientsById.get(followUp.patient_id);
    const origin = visitsById.get(followUp.visit_id);
    if (origin && !followUpStands(followUp, origin)) {
      continue;
    }
    // Waiting (or its visit not on this device yet): the patient has a follow-up to come to.
    if (!origin || followUpProgress(followUp, origin.visit_date, visitsByPatient.get(followUp.patient_id) ?? []).kind === "waiting") {
      openFollowUpPatients.add(followUp.patient_id);
    }
    if (!patient || !origin || isArchived(patient)) {
      continue;
    }
    if (followUpProgress(followUp, origin.visit_date, visitsByPatient.get(followUp.patient_id) ?? []).kind !== "waiting") {
      continue;
    }
    const row: FollowUpRow = {
      kind: "follow_up",
      ...patientFacts(patient),
      followUp,
      doctorName: doctorName(followUp.practitioner_id),
      dueDate: followUp.due_date,
      lastReminderAt: lastFollowUpReminder(sources.messages, followUp.visit_id),
    };
    if (followUp.due_date < today) {
      overdue.push(row);
    } else if (followUp.due_date <= weekEnd) {
      week.push(row);
    }
  }
  const byDue = (a: FollowUpRow, b: FollowUpRow) =>
    a.dueDate.localeCompare(b.dueDate) || a.name.localeCompare(b.name, "ar") || a.followUp.id.localeCompare(b.followUp.id);
  overdue.sort(byDue);
  week.sort(byDue);

  const itemsByPlan = new Map<string, CarePlanItem[]>();
  for (const item of sources.carePlanItems) {
    itemsByPlan.set(item.care_plan_id, [...(itemsByPlan.get(item.care_plan_id) ?? []), item]);
  }
  const stalled: StalledRow[] = [];
  const ongoingPlanPatients = new Set<string>();
  for (const plan of sources.carePlans) {
    if (plan.status !== CarePlanStatus.Active || !inScope(plan, sources.access)) {
      continue;
    }
    const sessions = deriveCarePlanSessions(itemsByPlan.get(plan.id) ?? [], visitsById, sources.serviceNames);
    if (isCarePlanOngoing(plan, sessions)) {
      ongoingPlanPatients.add(plan.patient_id);
    }
    const stalledDays = carePlanStalledDays(plan, sessions, today);
    const next = nextSuggestedSession(sessions);
    const patient = patientsById.get(plan.patient_id);
    if (stalledDays === null || next === null || !patient || isArchived(patient)) {
      continue;
    }
    const counted = countedSessions(sessions);
    const left = counted.filter((session) => session.state !== CarePlanSessionState.Done);
    const lastBooked = [...counted].reverse().find((session) => session.visit !== null);
    stalled.push({
      kind: "stalled",
      ...patientFacts(patient),
      plan,
      done: counted.length - left.length,
      total: counted.length,
      stalledDays,
      next,
      lastVisitId: lastBooked?.visit?.id ?? null,
      sessionsLeft: left.length,
      valueLeft: left.reduce((sum, session) => sum + session.item.price, 0) as Piastres,
    });
  }
  stalled.sort((a, b) => b.stalledDays - a.stalledDays || a.name.localeCompare(b.name, "ar") || a.plan.id.localeCompare(b.plan.id));
  const stalledPatients = new Set(stalled.map((row) => row.patientId));

  const lapsed: LapsedRow[] = [];
  for (const [patientId, visits] of visitsByPatient) {
    const patient = patientsById.get(patientId);
    if (!patient || isArchived(patient) || openFollowUpPatients.has(patientId) || ongoingPlanPatients.has(patientId)) {
      continue;
    }
    if (visits.some((visit) => occupiesSlot(visit.status) && visit.status !== VisitStatus.Completed)) {
      continue;
    }
    const completed = visits.filter((visit) => visit.status === VisitStatus.Completed);
    const last = completed.reduce<Visit | null>(
      (latest, visit) => (latest === null || visit.visit_date > latest.visit_date ? visit : latest),
      null,
    );
    if (last === null || daysSince(last.visit_date, today) <= LAPSED_AFTER_DAYS) {
      continue;
    }
    lapsed.push({ kind: "lapsed", ...patientFacts(patient), lastVisit: last, doctorName: doctorName(last.practitioner_id) });
  }
  lapsed.sort(
    (a, b) => b.lastVisit.visit_date.localeCompare(a.lastVisit.visit_date) || a.name.localeCompare(b.name, "ar") || a.patientId.localeCompare(b.patientId),
  );

  const patients = new Set([
    ...overdue.map((row) => row.patientId),
    ...week.map((row) => row.patientId),
    ...stalledPatients,
    ...lapsed.map((row) => row.patientId),
  ]);

  return {
    overdue,
    week,
    stalled,
    stalledTiles: {
      patients: stalledPatients.size,
      sessionsLeft: stalled.reduce((sum, row) => sum + row.sessionsLeft, 0),
      valueLeft: stalled.reduce((sum, row) => sum + row.valueLeft, 0) as Piastres,
    },
    lapsed,
    patientCount: patients.size,
  };
}
