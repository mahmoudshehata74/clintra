import { useState, type ReactNode } from "react";
import Button from "../../components/ui/Button";
import ToggleGroup from "../../components/ui/ToggleGroup";
import { db } from "../../db/database";
import { saveTurnSettings, turnSettingsValue, type TurnSettingsValue } from "../../db/turnSettings";
import { useLiveQuery } from "../../db/useLiveQuery";
import { SetBody, SettingsFooter } from "../day/SettingsLayout";
import { turnStrings as T } from "./strings";

const NEAR_OPTIONS = ["1", "2", "3", "4"].map((value) => ({ value, label: value }));

/** One `.sw-row`: what it is, its line under it, and its control. */
function SwitchRow({ title, detail, children }: { title: string; detail: string; children: ReactNode }) {
  return (
    <div className="flex flex-wrap items-center justify-between gap-3 border-b border-hair py-3.5 last:border-b-0">
      <div className="min-w-0">
        <div className="text-sm font-semibold text-text">{title}</div>
        <div className="text-[12.5px] text-muted">{detail}</div>
      </div>
      {children}
    </div>
  );
}

/**
 * Screen 35, "الدور للمرضى": the owner's settings of the live turn for the
 * branch the day screen shows (db/turnSettings.ts). Automatic messages are
 * turned on by the Clintra team in the panel, so the row only says so.
 */
export default function TurnSettingsPanel({ orgId, locationId }: { orgId: string; locationId: string }) {
  const stored = useLiveQuery(
    async () => turnSettingsValue(await db.turn_settings.where("location_id").equals(locationId).first()),
    [locationId],
  );
  const [draft, setDraft] = useState<TurnSettingsValue | null>(null);
  const [state, setState] = useState<"idle" | "saving" | "saved" | "failed">("idle");
  const value = draft ?? stored;
  if (!value) {
    return null;
  }

  async function save() {
    if (!value) return;
    setState("saving");
    try {
      await saveTurnSettings(db, orgId, locationId, value);
      setDraft(null);
      setState("saved");
    } catch (caught) {
      console.error(caught);
      setState("failed");
    }
  }

  return (
    <>
      <SetBody>
        <div data-support-write>
          <SwitchRow title={T.enabledTitle} detail={T.enabledDetail}>
            <ToggleGroup
              variant="chip"
              label={T.enabledTitle}
              value={value.enabled ? "on" : "off"}
              onChange={(next) => { setState("idle"); setDraft({ ...value, enabled: next === "on" }); }}
              options={[{ value: "off", label: T.off }, { value: "on", label: T.on }]}
            />
          </SwitchRow>
          <SwitchRow title={T.nearTitle} detail={T.nearDetail}>
            <ToggleGroup
              variant="chip"
              label={T.nearTitle}
              value={String(value.nearAt)}
              onChange={(next) => { setState("idle"); setDraft({ ...value, nearAt: Number(next) }); }}
              options={NEAR_OPTIONS}
            />
          </SwitchRow>
          <SwitchRow title={T.autoTitle} detail={T.autoDetail}>
            <span className="rounded-full border border-rule px-2.5 py-0.5 text-[12px] font-semibold text-muted">{T.off}</span>
          </SwitchRow>
        </div>
      </SetBody>
      <SettingsFooter count={state === "saved" ? T.saved : state === "failed" ? <span role="alert" className="text-danger">{T.saveFailed}</span> : undefined}>
        <Button variant="primary" disabled={state === "saving" || draft === null} onClick={() => void save()}>
          {T.save}
        </Button>
      </SettingsFooter>
    </>
  );
}
