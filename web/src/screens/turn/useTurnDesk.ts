import { db } from "../../db/database";
import { DEFAULT_TURN_SETTINGS, turnSettingsValue, type TurnSettingsValue } from "../../db/turnSettings";
import { useLiveQuery } from "../../db/useLiveQuery";
import { effectiveBody, MessageTemplateKey } from "../../domain/messageTemplates";
import { todayInCairo, type ClinicDay } from "../../domain/time";

export interface TurnDeskExtras {
  settings: TurnSettingsValue;
  /** Today's turn messages at the branch, by visit: when each template was last opened. */
  sentByVisitId: Map<string, { turn_near?: string; doctor_late?: string }>;
  /** The day state's delay changes, oldest first (this device's and the others'). */
  delayChanges: { at: string; before: number; after: number }[];
  clinicName: string;
  branchName: string;
  branchPhone: string | null;
  /** The clinic's "الدكتور اتأخر" body: its override, or the default. */
  lateBody: string;
}

const EMPTY: TurnDeskExtras = {
  settings: DEFAULT_TURN_SETTINGS, sentByVisitId: new Map(), delayChanges: [], clinicName: "", branchName: "", branchPhone: null,
  lateBody: effectiveBody(MessageTemplateKey.DoctorLate, null),
};

const delayOf = (value: unknown): number =>
  value !== null && typeof value === "object" && typeof (value as { delay_minutes?: unknown }).delay_minutes === "number"
    ? (value as { delay_minutes: number }).delay_minutes
    : 0;

/** What the front desk's turn cards read beyond the day screen's own data (screen 34). */
export function useTurnDeskExtras(orgId: string | null, locationId: string | null, today: ClinicDay, dayStateId: string | null): TurnDeskExtras {
  return (
    useLiveQuery(async () => {
      if (!orgId || !locationId) {
        return EMPTY;
      }
      const [settingsRow, messages, location, organization, local, remote, lateOverride] = await Promise.all([
        db.turn_settings.where("location_id").equals(locationId).first(),
        db.messages.where("location_id").equals(locationId).toArray(),
        db.locations.get(locationId),
        db.organizations.get(orgId),
        dayStateId ? db.audit_log.orderBy("seq").reverse().limit(500).toArray() : Promise.resolve([]),
        dayStateId ? db.remote_audit_log.where("[entity+entity_id]").equals(["day_state", dayStateId]).toArray() : Promise.resolve([]),
        db.message_templates.where("key").equals(MessageTemplateKey.DoctorLate).first(),
      ]);
      const sentByVisitId = new Map<string, { turn_near?: string; doctor_late?: string }>();
      for (const message of messages) {
        if (message.visit_id === null || todayInCairo(new Date(message.attempted_at)) !== today) continue;
        if (message.template_key !== "turn_near" && message.template_key !== "doctor_late") continue;
        const held = sentByVisitId.get(message.visit_id) ?? {};
        const key = message.template_key;
        if (!held[key] || held[key]! < message.attempted_at) {
          sentByVisitId.set(message.visit_id, { ...held, [key]: message.attempted_at });
        }
      }
      const delayChanges = [...local.filter((row) => row.entity === "day_state" && row.entity_id === dayStateId), ...remote]
        .map((row) => ({ at: row.at, before: delayOf(row.before), after: delayOf(row.after) }))
        .sort((a, b) => a.at.localeCompare(b.at));
      return {
        settings: turnSettingsValue(settingsRow),
        sentByVisitId,
        delayChanges,
        clinicName: organization?.name ?? "",
        branchName: location?.name ?? "",
        branchPhone: location?.phone ?? null,
        lateBody: effectiveBody(MessageTemplateKey.DoctorLate, lateOverride),
      };
    }, [orgId, locationId, today, dayStateId]) ?? EMPTY
  );
}
