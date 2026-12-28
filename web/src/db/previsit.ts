import Dexie from "dexie";
import { followUpProgress, followUpStands } from "../domain/followUps";
import { carePlanBadgeProgress, derivePlanSessions, ongoingPlanFor } from "../screens/carePlan/carePlanModel";
import { formatMoneyAmount } from "../screens/money";
import type { Piastres } from "../domain/money";
import { buildPrevisitSummary, type PrevisitSummary } from "../domain/previsitSummary";
import { runOutItems } from "../domain/rxRunOut";
import { todayInCairo } from "../domain/time";
import { readVitals } from "../domain/vitals";
import { VisitStatus } from "../domain/visitStatus";
import type { ClintraDatabase } from "./database";
import { CarePlanStatus, FollowUpStatus, InvoiceStatus, type Visit } from "./types";
import { findGeneralFormDefinition } from "./visitForm";

/**
 * Reads a visit's pre-visit summary (domain/previsitSummary.ts) from this
 * device's rows: the patient's completed visits before it and their vitals,
 * this visit's vitals so far, the patient's attachments, drugs that ran out,
 * the open follow-up, the active plan's progress and what is owed. The
 * caller shows it only to who reads clinical content.
 */
export async function loadPrevisitSummary(
  db: ClintraDatabase,
  visit: Pick<Visit, "id" | "patient_id" | "practitioner_id" | "visit_date">,
  now: Date = new Date(),
): Promise<PrevisitSummary | null> {
  if (!visit.patient_id) {
    return null;
  }
  const patientId = visit.patient_id;
  const today = todayInCairo(now);
  const [general, completed, attachments, prescriptions, followUps, plans] = await Promise.all([
    findGeneralFormDefinition(db),
    db.visits.where("[patient_id+status]").equals([patientId, VisitStatus.Completed]).toArray(),
    db.attachments.where("patient_id").equals(patientId).toArray(),
    db.prescriptions.where("patient_id").equals(patientId).toArray(),
    db.follow_ups.where("patient_id").equals(patientId).toArray(),
    db.care_plans.where("patient_id").equals(patientId).toArray(),
  ]);
  // Before this visit: an earlier day, or the same day and already completed (another visit, not this one).
  const earlierVisits = completed
    .filter((row) => row.id !== visit.id && row.visit_date <= visit.visit_date)
    .sort((a, b) => a.visit_date.localeCompare(b.visit_date) || (a.ended_at ?? "").localeCompare(b.ended_at ?? ""));
  const formRows = await db.visit_form_data.where("visit_id").anyOf([visit.id, ...earlierVisits.map((row) => row.id)]).toArray();
  const vitalsOf = (visitId: string) => readVitals(formRows.find((row) => row.visit_id === visitId && row.form_definition_id === general.id)?.data ?? null);

  const items = prescriptions.length > 0 ? await db.prescription_items.where("prescription_id").anyOf(prescriptions.map((row) => row.id)).toArray() : [];
  // Every visit of the patient, whatever its state: what a follow-up was kept by, and a booked visit's invoice.
  const allVisits = await db.visits.where("[patient_id+status]").between([patientId, Dexie.minKey], [patientId, Dexie.maxKey]).toArray();
  const visitsById = new Map(allVisits.map((row) => [row.id, row]));
  // The follow-up that was due and not kept: its visit still stands, no later completed visit kept it (this one
  // aside), latest due first.
  const others = allVisits.filter((row) => row.id !== visit.id);
  const openFollowUp = followUps
    .filter((row) => {
      const origin = visitsById.get(row.visit_id);
      return row.status === FollowUpStatus.Open && row.visit_id !== visit.id && row.due_date <= today && origin !== undefined
        && followUpStands(row, origin) && followUpProgress(row, origin.visit_date, others).kind !== "done";
    })
    .sort((a, b) => b.due_date.localeCompare(a.due_date))[0];

  // The plan as the visit's own badge reads it: the plan this visit is a session of, else the doctor's ongoing one.
  const doctorsPlans = plans.filter((row) => row.practitioner_id === visit.practitioner_id && row.status !== CarePlanStatus.Stopped);
  let plan: string | null = null;
  if (doctorsPlans.length > 0) {
    const planItems = await db.care_plan_items.where("care_plan_id").anyOf(doctorsPlans.map((row) => row.id)).toArray();
    const withSessions = doctorsPlans.map((row) => ({
      plan: row,
      sessions: derivePlanSessions(planItems.filter((item) => item.care_plan_id === row.id), allVisits, []),
    }));
    const own = withSessions.find(({ sessions }) => sessions.some((session) => session.item.visit_id === visit.id))
      ?? ongoingPlanFor(withSessions, patientId, visit.practitioner_id);
    plan = own ? carePlanBadgeProgress(own.sessions, visit.id) : null;
  }

  const visitIds = [...new Set([...allVisits.map((row) => row.id), visit.id])];
  const invoices = await db.invoices.where("visit_id").anyOf(visitIds).toArray();
  const owed = invoices
    .filter((invoice) => invoice.status !== InvoiceStatus.Void)
    .reduce((sum, invoice) => sum + Math.max(0, invoice.total - invoice.paid), 0) as Piastres;

  return buildPrevisitSummary({
    today,
    earlier: earlierVisits.map((row) => ({ day: row.visit_date, endedAt: row.ended_at, vitals: vitalsOf(row.id) })),
    current: vitalsOf(visit.id),
    attachments: attachments
      .filter((row) => !row.removed_at)
      .sort((a, b) => a.created_at.localeCompare(b.created_at))
      .map((row) => ({ id: row.id, title: row.title, takenOn: row.taken_on, createdAt: row.created_at })),
    ranOut: runOutItems(prescriptions, items, patientId, today).map((entry) => ({ name: entry.item.name, endDay: entry.endDay })),
    followUp: openFollowUp ? { dueDate: openFollowUp.due_date } : null,
    plan,
    owed,
    formatOwed: (amount) => `${formatMoneyAmount(amount)} ج.م`,
  });
}
