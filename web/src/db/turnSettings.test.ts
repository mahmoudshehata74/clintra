import { beforeEach, describe, expect, it } from "vitest";
import { setActiveMembershipId } from "../auth/session";
import { ClintraDatabase } from "./database";
import { seedDatabase } from "./seed";
import { saveTurnSettings, TurnSettingsError, turnSettingsValue } from "./turnSettings";
import type { Membership } from "./types";

let db: ClintraDatabase;
let owner: Membership;
let assistant: Membership;

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-turn-settings-test-${crypto.randomUUID()}`);
  await seedDatabase(db);
  const memberships = await db.memberships.toArray();
  owner = memberships.find((membership) => membership.role === "owner")!;
  assistant = memberships.find((membership) => membership.role !== "owner")!;
});

describe("saveTurnSettings", () => {
  it("reads as on, at 4, until the owner saves; then one row per branch, one op per change", async () => {
    const [location] = await db.locations.toArray();
    expect(turnSettingsValue(await db.turn_settings.where("location_id").equals(location.id).first())).toEqual({ enabled: true, nearAt: 4 });
    setActiveMembershipId(owner.id);
    const ops = await db.sync_ops.count();

    await saveTurnSettings(db, owner.org_id, location.id, { enabled: true, nearAt: 2 });
    await saveTurnSettings(db, owner.org_id, location.id, { enabled: false, nearAt: 2 });
    expect(await saveTurnSettings(db, owner.org_id, location.id, { enabled: false, nearAt: 2 })).toBeNull();

    expect(await db.turn_settings.toArray()).toEqual([expect.objectContaining({ id: location.id, location_id: location.id, enabled: false, near_at: 2, updated_by: owner.id })]);
    expect(await db.sync_ops.count()).toBe(ops + 2);
  });

  it("refuses anyone but the owner, and a near setting outside 1 to 4", async () => {
    const [location] = await db.locations.toArray();
    setActiveMembershipId(assistant.id);
    await expect(saveTurnSettings(db, owner.org_id, location.id, { enabled: false, nearAt: 3 })).rejects.toThrow(TurnSettingsError.NotOwner);
    setActiveMembershipId(owner.id);
    await expect(saveTurnSettings(db, owner.org_id, location.id, { enabled: true, nearAt: 5 })).rejects.toThrow(TurnSettingsError.Invalid);
    expect(await db.turn_settings.count()).toBe(0);
  });
});
