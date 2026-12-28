import { id } from "../domain/id";
import { isBookable, type Proposal } from "../domain/bookAllPlanner";
import { scheduleOnDate } from "../domain/scheduleExceptions";
import { ScheduleMode } from "../domain/scheduleMode";
import { resolveActingMembership } from "./actingMembership";
import { refreshCarePlan, sessionLinkTables } from "./carePlans";
import type { ClintraDatabase } from "./database";
import { mutate } from "./mutate";
import type { CarePlan } from "./types";
import { bookExistingPatientVisit } from "./visitBooking";
import { addToQueue } from "./visitQueue";

/** Every refusal bookAllSessions throws, as the error's message; each leaves nothing written. */
export const BookAllError = {
  /** Nothing chosen to book. */
  NothingChosen: "book_all_nothing_chosen",
  /** A proposal is not bookable as it stands (closed, full, beyond the horizon). */
  NotBookable: "book_all_not_bookable",
  /** The day has no hours at the plan's branch any more. */
  DayClosed: "book_all_day_closed",
  /** A chosen slot was taken meanwhile (on this device). */
  SlotTaken: "book_all_slot_taken",
} as const;

export interface BookAllResult {
  /** The sessions booked, in order. */
  booked: number;
}

/**
 * "احجز N جلسات" (screen 25, docs/design-phase-2-4.md's P4): books every
 * chosen proposal in one Dexie transaction — all or nothing on the device —
 * through the day screen's own writers (bookExistingPatientVisit on a slots
 * day, addToQueue on a queue day), each linking its session as a single
 * booking does. Each session is its own sync group, its visit and its
 * session link together, so a slot another device took first comes back to
 * the review alone; the plan's derived fields are refreshed once, after
 * them and in no group, so another device's edit of the plan costs only
 * that refresh. A refusal (a slot taken meanwhile, a day closed since)
 * throws and writes nothing.
 */
export async function bookAllSessions(db: ClintraDatabase, plan: CarePlan, chosen: readonly Proposal[]): Promise<BookAllResult> {
  if (chosen.length === 0) {
    throw new Error(BookAllError.NothingChosen);
  }
  if (!chosen.every(isBookable)) {
    throw new Error(BookAllError.NotBookable);
  }

  const actor = await resolveActingMembership(db);

  return db.transaction(
    "rw",
    [db.visits, ...sessionLinkTables(db), db.schedules, db.schedule_exceptions, db.memberships, db.audit_log, db.sync_ops],
    async () => {
      const rows = (await db.schedules.toArray()).filter(
        (row) => row.practitioner_id === plan.practitioner_id && row.location_id === plan.location_id,
      );
      const exceptions = (await db.schedule_exceptions.toArray()).filter((exception) => exception.practitioner_id === plan.practitioner_id);
      for (const proposal of chosen) {
        const day = proposal.day!;
        const common = {
          practitionerId: plan.practitioner_id,
          locationId: plan.location_id,
          orgId: plan.org_id,
          patientId: plan.patient_id,
          serviceId: proposal.serviceId,
          visitDate: day,
          carePlanItemId: proposal.itemId,
          groupId: id(),
          skipPlanRefresh: true,
        };
        if (proposal.mode === ScheduleMode.Queue) {
          await addToQueue(db, common);
          continue;
        }
        const schedule = scheduleOnDate(rows, exceptions, plan.practitioner_id, day);
        if (!schedule) {
          throw new Error(BookAllError.DayClosed);
        }
        const result = await bookExistingPatientVisit(db, { ...common, time: proposal.time!, schedule });
        if (!result.ok) {
          throw new Error(BookAllError.SlotTaken);
        }
      }
      // Once, after every session, and outside their groups (db/carePlans.ts's linkSessionToVisit).
      await refreshCarePlan((mutation) => mutate(db, mutation), db, plan.id, actor.id);
      return { booked: chosen.length };
    },
  );
}
