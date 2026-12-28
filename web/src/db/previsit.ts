import Dexie from "dexie";
import { countedSessions, deriveCarePlanSessions, CarePlanSessionState } from "../domain/carePlan";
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
export async function loadPrevisitSummary(db: ClintraDatabase, visit: Pick<Visit, "id" | "patient_id" | "visit_date">, now: Date = new Date()): Promise<PrevisitSummary | null> {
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
  const openFollowUp = followUps
    .filter((row) => row.status === FollowUpStatus.Open && row.visit_id !== visit.id)
    .sort((a, b) => b.due_date.localeCompare(a.due_date))[0];

  const activePlan = plans.find((plan) => plan.status === CarePlanStatus.Active);
  let plan: { done: number; total: number } | null = null;
  if (activePlan) {
    const planItems = await db.care_plan_items.where("care_plan_id").equals(activePlan.id).toArray();
    const linked = planItems.flatMap((item) => (item.visit_id ? [item.visit_id] : []));
    const planVisits = (await db.visits.bulkGet(linked)).filter((row): row is Visit => row !== undefined);
    const sessions = countedSessions(deriveCarePlanSessions(planItems, new Map(planVisits.map((row) => [row.id, row])), new Map()));
    plan = { done: sessions.filter((session) => session.state === CarePlanSessionState.Done).length, total: sessions.length };
  }

  // Every visit of the patient, whatever its state: a booked visit's invoice is owed too.
  const allVisits = await db.visits.where("[patient_id+status]").between([patientId, Dexie.minKey], [patientId, Dexie.maxKey]).toArray();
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
  });
}
