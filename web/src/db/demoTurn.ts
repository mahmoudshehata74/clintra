import { id } from "../domain/id";
import { ScheduleMode } from "../domain/scheduleMode";
import { todayInCairo } from "../domain/time";
import { VisitSource } from "../domain/visitSource";
import { VisitStatus } from "../domain/visitStatus";
import type { ClintraDatabase } from "./database";
import type { Patient, Visit } from "./types";

const MINUTE = 60_000;
/** The demo's doctor came this late: the late doctor's card shows from 15. */
export const DEMO_DELAY_MINUTES = 40;

/**
 * The demo's live turn (`?demo=1`; TURN.md part 3): today's queue for the
 * seed's queue doctor, relative to the moment the demo opens — two done, one
 * in the room for six minutes, then a few arrived and a few still at home —
 * so "قرّب دورهم ولسه ماوصلوش" and "شوف اللي المريض بيشوفه" show something
 * on a sales visit, and calling the next patient moves every number. The
 * doctor came 40 minutes late, so the late doctor's card shows too. Its own
 * invented patients (the seed's names stay one row each on the day); written
 * once, straight into the local store like the seed: nothing here is pushed.
 */

/** Invented, and look it: name, sex, mobile (or none). */
export const TURN_DEMO_PATIENTS: readonly [string, "male" | "female", string | null][] = [
  ["نادية فاروق", "female", "+201005550201"],
  ["حسام عادل", "male", "+201005550202"],
  ["رانيا شوقي", "female", "+201005550203"],
  ["مجدي سالم", "male", "+201005550204"],
  ["هالة نبيل", "female", "+201005550205"],
  ["تامر يسري", "male", "+201005550206"],
  ["سوسن رأفت", "female", null],
  ["وائل مختار", "male", "+201005550208"],
  ["دعاء حمدي", "female", "+201005550209"],
];
export async function seedTurnDemo(db: ClintraDatabase, now: Date = new Date()): Promise<void> {
  const today = todayInCairo(now);
  await db.transaction("rw", [db.schedules, db.visits, db.patients, db.services, db.memberships, db.locations, db.day_state], async () => {
    const queueSchedule = (await db.schedules.toArray()).find((schedule) => schedule.mode === ScheduleMode.Queue);
    if (!queueSchedule) {
      return;
    }
    const doctorId = queueSchedule.practitioner_id;
    if ((await db.visits.where("[practitioner_id+visit_date]").equals([doctorId, today]).count()) > 0) {
      return;
    }
    const [services, memberships] = await Promise.all([db.services.toArray(), db.memberships.toArray()]);
    const owner = memberships.find((membership) => membership.role === "owner");
    // The front desk books them: the owner's name is the slots doctor's own.
    const desk = memberships.find((membership) => membership.role !== "owner" && membership.practitioner_id == null) ?? owner;
    if (services.length === 0 || !owner || !desk) {
      return;
    }
    const patients: Patient[] = TURN_DEMO_PATIENTS.map(([fullName, gender, phone], index) => ({
      id: id(), org_id: owner.org_id, full_name: fullName, phone, gender, birth_year: 1970 + index * 3, note: null,
      created_at: new Date(now.getTime() - 30 * 24 * 60 * MINUTE).toISOString(), archived_at: null, rev: 1,
    }));
    await db.patients.bulkAdd(patients);
    await db.day_state.add({
      id: id(), practitioner_id: doctorId, location_id: queueSchedule.location_id, date: today, delay_minutes: DEMO_DELAY_MINUTES,
      is_closed: false, avg_consult_minutes: null, rev: 1,
    });
    const at = (minutesAgo: number) => new Date(now.getTime() - minutesAgo * MINUTE).toISOString();
    const plan: { status: Visit["status"]; started?: number; lasted?: number }[] = [
      { status: VisitStatus.Completed, started: 50, lasted: 12 },
      { status: VisitStatus.Completed, started: 36, lasted: 10 },
      { status: VisitStatus.Completed, started: 24, lasted: 13 },
      { status: VisitStatus.InRoom, started: 6 },
      { status: VisitStatus.Arrived },
      { status: VisitStatus.Booked },
      { status: VisitStatus.Booked },
      { status: VisitStatus.Arrived },
      { status: VisitStatus.Booked },
    ];
    await db.visits.bulkAdd(
      plan.map((entry, index): Visit => ({
        id: id(),
        org_id: owner.org_id,
        location_id: queueSchedule.location_id,
        practitioner_id: doctorId,
        patient_id: patients[index].id,
        service_id: services[index % services.length].id,
        care_plan_item_id: null,
        visit_date: today,
        position: index + 1,
        scheduled_at: null,
        status: entry.status,
        is_overbooked: false,
        source: VisitSource.Phone,
        arrived_at: entry.status === VisitStatus.Booked ? null : at(70 - index * 5),
        started_at: entry.started === undefined ? null : at(entry.started),
        ended_at: entry.started === undefined || entry.lasted === undefined ? null : at(entry.started - entry.lasted),
        cancel_reason: null,
        rescheduled_from: null,
        created_by: desk.id,
        created_at: at(240),
        note: null,
        rev: 1,
      })),
    );
  });
}
