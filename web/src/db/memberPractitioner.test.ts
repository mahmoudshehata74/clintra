import { afterEach, beforeEach, expect, it } from "vitest";
import { ClintraDatabase } from "./database";
import { seedDatabase } from "./seed";
import { linkMemberPractitioner } from "./memberPractitioner";
import { StaffServerError, type StaffServer } from "../sync/staffServer";
import { Role } from "../domain/role";
import { clearActiveSession, setActiveMembershipId } from "../auth/session";

let db: ClintraDatabase;
beforeEach(async () => {
  db = new ClintraDatabase(`member-doctor-${crypto.randomUUID()}`);
  await seedDatabase(db);
  const owner = (await db.memberships.toArray()).find((row) => row.role === Role.Owner)!;
  await db.memberships.update(owner.id, { practitioner_scope: "all", practitioner_id: null });
  setActiveMembershipId(owner.id);
});
afterEach(() => clearActiveSession());

it("links an owner with all scope online and leaves role, scope and outbox untouched", async () => {
  const owner = (await db.memberships.toArray()).find((row) => row.role === Role.Owner)!;
  const doctor = (await db.practitioners.toArray())[0];
  let calls = 0;
  const server = { setMemberPractitioner: async (memberId: string, doctorId: string | null) => {
    calls++;
    expect([memberId, doctorId]).toEqual([owner.id, doctor.id]);
    return { membership_id: memberId, practitioner_id: doctorId, rev: 2, changed: true };
  } } as StaffServer;
  const beforeOps = await db.sync_ops.count();
  expect(await linkMemberPractitioner(db, server, owner.id, doctor.id, true)).toEqual({ ok: true, changed: true });
  expect(calls).toBe(1);
  expect(await db.memberships.get(owner.id)).toMatchObject({ role: Role.Owner, practitioner_scope: "all", practitioner_id: doctor.id, rev: 2 });
  expect(await db.sync_ops.count()).toBe(beforeOps);
});

it("refuses offline and translates an occupied doctor without a local write", async () => {
  const owner = (await db.memberships.toArray()).find((row) => row.role === Role.Owner)!;
  const doctor = (await db.practitioners.toArray())[0];
  let calls = 0;
  const server = { setMemberPractitioner: async () => { calls++; throw new StaffServerError("doctor_taken"); } } as unknown as StaffServer;
  expect(await linkMemberPractitioner(db, server, owner.id, doctor.id, false)).toEqual({ ok: false, reason: "offline" });
  expect(calls).toBe(0);
  expect(await linkMemberPractitioner(db, server, owner.id, doctor.id, true)).toEqual({ ok: false, reason: "doctor_taken" });
  expect((await db.memberships.get(owner.id))?.practitioner_id).toBeNull();
});

it("does not offer an inactive doctor for a new staff link", async () => {
  const owner = (await db.memberships.toArray()).find((row) => row.role === Role.Owner)!;
  const doctor = (await db.practitioners.toArray())[0];
  await db.practitioners.update(doctor.id, { is_active: false });
  let calls = 0;
  const server = { setMemberPractitioner: async () => { calls++; throw new Error("should not call"); } } as unknown as StaffServer;

  expect(await linkMemberPractitioner(db, server, owner.id, doctor.id, true)).toEqual({ ok: false, reason: "not_found" });
  expect(calls).toBe(0);
  expect((await db.memberships.get(owner.id))?.practitioner_id).toBeNull();
});
