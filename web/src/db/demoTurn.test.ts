import { beforeEach, describe, expect, it } from "vitest";
import { ScheduleMode } from "../domain/scheduleMode";
import { todayInCairo } from "../domain/time";
import { VisitStatus } from "../domain/visitStatus";
import { ClintraDatabase } from "./database";
import { seedTurnDemo } from "./demoTurn";
import { seedDatabase } from "./seed";

let db: ClintraDatabase;
const NOW = new Date("2026-12-29T17:00:00.000Z");

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-demo-turn-test-${crypto.randomUUID()}`);
  await seedDatabase(db, { includeQueueDemo: true });
});

describe("seedTurnDemo", () => {
  it("writes today's queue for the queue doctor once: three done, one in the room, the rest waiting", async () => {
    await seedTurnDemo(db, NOW);
    await seedTurnDemo(db, NOW);
    const doctor = (await db.schedules.toArray()).find((schedule) => schedule.mode === ScheduleMode.Queue)!.practitioner_id;
    const visits = await db.visits.where("[practitioner_id+visit_date]").equals([doctor, todayInCairo(NOW)]).sortBy("position");
    expect(visits.map((visit) => visit.status)).toEqual([
      VisitStatus.Completed, VisitStatus.Completed, VisitStatus.Completed, VisitStatus.InRoom,
      VisitStatus.Arrived, VisitStatus.Booked, VisitStatus.Booked, VisitStatus.Arrived, VisitStatus.Booked,
    ]);
    expect(visits[3].started_at).toBe("2026-12-29T16:54:00.000Z");
    expect((await db.sync_ops.toArray()).filter((op) => op.entity === "visits")).toEqual([]);
  });

  it("makes the doctor 40 minutes late today, so the late doctor's card shows", async () => {
    await seedTurnDemo(db, NOW);
    await seedTurnDemo(db, NOW);
    const schedule = (await db.schedules.toArray()).find((entry) => entry.mode === ScheduleMode.Queue)!;
    const today = await db.day_state.where("[practitioner_id+location_id+date]")
      .equals([schedule.practitioner_id, schedule.location_id, todayInCairo(NOW)]).toArray();
    expect(today).toMatchObject([{ delay_minutes: 40, is_closed: false }]);
    expect((await db.sync_ops.toArray()).filter((op) => op.entity === "day_state")).toEqual([]);
  });
});
