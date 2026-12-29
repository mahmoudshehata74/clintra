import { Role } from "../domain/role";
import { DEFAULT_NEAR_AT } from "../domain/turnInput";
import { resolveActingMembership } from "./actingMembership";
import type { ClintraDatabase } from "./database";
import { runAtomicMutations } from "./mutate";
import { AuditAction, type TurnSettings } from "./types";

/** A branch's turn settings as read: its row, or the defaults (on, at 3) without one. */
export interface TurnSettingsValue {
  enabled: boolean;
  nearAt: number;
}

export const DEFAULT_TURN_SETTINGS: TurnSettingsValue = { enabled: true, nearAt: DEFAULT_NEAR_AT };

export function turnSettingsValue(row: Pick<TurnSettings, "enabled" | "near_at"> | undefined): TurnSettingsValue {
  return row ? { enabled: row.enabled, nearAt: row.near_at } : DEFAULT_TURN_SETTINGS;
}

export const TurnSettingsError = {
  NotOwner: "turn_settings_not_owner",
  Invalid: "turn_settings_invalid",
} as const;

/**
 * Saves a branch's turn settings (screen 35, "الدور للمرضى"): the owner
 * only, the near setting 1 to 4. The first save makes the branch's row, a
 * later one updates it; nothing is written when nothing changed. The server
 * holds the same rules (SyncOpApplier's turn settings rule).
 */
export async function saveTurnSettings(
  db: ClintraDatabase,
  orgId: string,
  locationId: string,
  value: TurnSettingsValue,
): Promise<TurnSettings | null> {
  const actor = await resolveActingMembership(db);
  if (actor.role !== Role.Owner) {
    throw new Error(TurnSettingsError.NotOwner);
  }
  if (!Number.isInteger(value.nearAt) || value.nearAt < 1 || value.nearAt > 4) {
    throw new Error(TurnSettingsError.Invalid);
  }
  return runAtomicMutations(db, [db.turn_settings], async (write) => {
    const before = await db.turn_settings.where("location_id").equals(locationId).first();
    if (before && before.enabled === value.enabled && before.near_at === value.nearAt) {
      return null;
    }
    const now = new Date().toISOString();
    const after: TurnSettings = before
      ? { ...before, enabled: value.enabled, near_at: value.nearAt, updated_by: actor.id, updated_at: now }
      // The branch's own id: two devices saving its first settings offline write the same row, the later an update.
      : { id: locationId, org_id: orgId, location_id: locationId, enabled: value.enabled, near_at: value.nearAt, updated_by: actor.id, updated_at: now, rev: 1 };
    await write({
      table: db.turn_settings,
      entity: "turn_settings",
      entityId: after.id,
      action: before ? AuditAction.Update : AuditAction.Create,
      before: before ?? null,
      after,
      actorMembershipId: actor.id,
      orgId,
    });
    return after;
  });
}
