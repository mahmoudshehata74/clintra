import { isValidFollowUpDate, presetDueDate, type FollowUpTarget } from "../domain/followUps";
import { id } from "../domain/id";
import { VisitStatus } from "../domain/visitStatus";
import { resolveActingMembership } from "./actingMembership";
import type { ClintraDatabase } from "./database";
import { mutate } from "./mutate";
import { AuditAction, FollowUpCloseReason, FollowUpStatus, type FollowUp } from "./types";

/** Every refusal the follow-up writers throw, as the error's message. */
export const FollowUpError = {
  VisitNotFound: "visit_not_found",
  /** Only the visit's own practitioner sets its follow-up, or closes it as not needed. */
  NotPractitioner: "follow_up_not_practitioner",
  /** Set only while the visit is in the room or completed. */
  VisitNotOpen: "follow_up_visit_not_open",
  /** The due date is not after the visit's day, more than 730 days after it, or not a date. */
  InvalidDate: "follow_up_invalid_date",
  NotFound: "follow_up_not_found",
  /** The visit's row was freed and reused for another patient's booking after a follow-up was set on it. */
  OtherPatient: "follow_up_other_patient",
  AlreadyClosed: "follow_up_already_closed",
} as const;

const SETTABLE_STATUSES: ReadonlySet<string> = new Set([VisitStatus.InRoom, VisitStatus.Completed]);

/**
 * Sets a visit's follow-up from its "متابعة بعد" chips (docs/design-phase-2-4.md,
 * P1): a due date opens it (a closed one is opened again), "من غير متابعة"
 * closes it as not needed. One row per visit, never deleted: the first
 * choice creates it, every later one updates it. Only the visit's own
 * practitioner, while the visit is in the room or completed — the server
 * holds the same rules (SyncOpApplier's follow-up rule). A row closed as not
 * needed keeps the due date it had, or, made that way, the visit's day plus
 * a week (due_date is never empty).
 *
 * Returns the row as stored; writes nothing (no audit row, no op) when the
 * choice is what is already stored.
 */
export async function setVisitFollowUp(db: ClintraDatabase, visitId: string, target: FollowUpTarget): Promise<FollowUp> {
  const actor = await resolveActingMembership(db);

  return db.transaction("rw", db.visits, db.follow_ups, db.audit_log, db.sync_ops, async () => {
    const visit = await db.visits.get(visitId);
    if (!visit) {
      throw new Error(FollowUpError.VisitNotFound);
    }
    if (actor.practitioner_id == null || actor.practitioner_id !== visit.practitioner_id) {
      throw new Error(FollowUpError.NotPractitioner);
    }
    if (!SETTABLE_STATUSES.has(visit.status)) {
      throw new Error(FollowUpError.VisitNotOpen);
    }
    if (target.kind === "due" && !isValidFollowUpDate(visit.visit_date, target.dueDate)) {
      throw new Error(FollowUpError.InvalidDate);
    }

    const before = await db.follow_ups.where("visit_id").equals(visitId).first();
    if (before && before.patient_id !== visit.patient_id) {
      throw new Error(FollowUpError.OtherPatient);
    }
    const now = new Date().toISOString();
    const state: Pick<FollowUp, "due_date" | "status" | "closed_reason" | "closed_by" | "closed_at"> =
      target.kind === "due"
        ? { due_date: target.dueDate, status: FollowUpStatus.Open, closed_reason: null, closed_by: null, closed_at: null }
        : before?.status === FollowUpStatus.Closed && before.closed_reason === FollowUpCloseReason.NotNeeded
          ? { due_date: before.due_date, status: before.status, closed_reason: before.closed_reason, closed_by: before.closed_by, closed_at: before.closed_at }
          : {
              due_date: before?.due_date ?? presetDueDate(visit.visit_date, "week"),
              status: FollowUpStatus.Closed,
              closed_reason: FollowUpCloseReason.NotNeeded,
              closed_by: actor.id,
              closed_at: now,
            };

    if (before) {
      if (
        before.due_date === state.due_date &&
        before.status === state.status &&
        before.closed_reason === state.closed_reason
      ) {
        return before;
      }
      const after: FollowUp = { ...before, ...state };
      await mutate(db, {
        table: db.follow_ups,
        entity: "follow_ups",
        entityId: before.id,
        action: AuditAction.Update,
        before,
        after,
        actorMembershipId: actor.id,
        orgId: before.org_id,
      });
      return after;
    }

    const after: FollowUp = {
      id: id(),
      org_id: visit.org_id,
      location_id: visit.location_id,
      patient_id: visit.patient_id,
      practitioner_id: visit.practitioner_id,
      visit_id: visit.id,
      ...state,
      created_by: actor.id,
      created_at: now,
      rev: 1,
    };
    await mutate(db, {
      table: db.follow_ups,
      entity: "follow_ups",
      entityId: after.id,
      action: AuditAction.Create,
      before: null,
      after,
      actorMembershipId: actor.id,
      orgId: after.org_id,
    });
    return after;
  });
}

/**
 * Closes an open follow-up from the follow-ups page ("اقفل المتابعة"), with
 * why: not needed, the patient refused, or could not be reached. Anyone who
 * sees the page may close it as refused or unreachable; "not needed" is a
 * clinical call, the follow-up's own doctor's only. The server holds the same
 * rule (SyncOpApplier's follow-up rule).
 */
export async function closeFollowUp(
  db: ClintraDatabase,
  followUpId: string,
  reason: FollowUpCloseReason,
): Promise<FollowUp> {
  const actor = await resolveActingMembership(db);

  return db.transaction("rw", db.follow_ups, db.audit_log, db.sync_ops, async () => {
    const before = await db.follow_ups.get(followUpId);
    if (!before) {
      throw new Error(FollowUpError.NotFound);
    }
    if (before.status === FollowUpStatus.Closed) {
      throw new Error(FollowUpError.AlreadyClosed);
    }
    if (reason === FollowUpCloseReason.NotNeeded && actor.practitioner_id !== before.practitioner_id) {
      throw new Error(FollowUpError.NotPractitioner);
    }
    const after: FollowUp = {
      ...before,
      status: FollowUpStatus.Closed,
      closed_reason: reason,
      closed_by: actor.id,
      closed_at: new Date().toISOString(),
    };
    await mutate(db, {
      table: db.follow_ups,
      entity: "follow_ups",
      entityId: before.id,
      action: AuditAction.Update,
      before,
      after,
      actorMembershipId: actor.id,
      orgId: before.org_id,
    });
    return after;
  });
}
