import { useState } from "react";
import SlashDate from "../../components/SlashDate";
import Button from "../../components/ui/Button";
import Field, { TextInput } from "../../components/ui/Field";
import ToggleGroup from "../../components/ui/ToggleGroup";
import { db } from "../../db/database";
import { FollowUpError, setVisitFollowUp } from "../../db/followUps";
import { FollowUpCloseReason, FollowUpStatus, type Visit } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";
import {
  FollowUpChoice,
  followUpChoiceOf,
  isValidFollowUpDate,
  presetDueDate,
  type FollowUpTarget,
} from "../../domain/followUps";
import { formatSlashDayMonth } from "../../domain/slashDate";
import type { ClinicDay } from "../../domain/time";
import { VisitStatus } from "../../domain/visitStatus";
import { visitWorkspaceStrings as T } from "./strings";

interface FollowUpChipsProps {
  visit: Visit;
  /** The signed-in person's practitioner, or null. */
  actingPractitionerId: string | null;
}

const PRESETS = [FollowUpChoice.Week, FollowUpChoice.TwoWeeks, FollowUpChoice.Month] as const;

const PRESET_LABELS: Record<(typeof PRESETS)[number], string> = {
  week: T.followUpWeek,
  two_weeks: T.followUpTwoWeeks,
  month: T.followUpMonth,
};

function errorLine(error: unknown): string {
  const code = error instanceof Error ? error.message : "";
  if (code === FollowUpError.InvalidDate) {
    return T.followUpInvalidDate;
  }
  return code === FollowUpError.OtherPatient ? T.followUpTakenByEarlier : T.followUpFailed;
}

/**
 * "متابعة بعد" under the visit form (screen 23's `.fup`): أسبوع، أسبوعين،
 * شهر، تاريخ تاني، من غير متابعة. The pressed chip shows the day it resolves
 * to ("أسبوعين · 10 / 1"); "تاريخ تاني" takes a date (YYYY-MM-DD, after the
 * visit's day). Only the visit's own practitioner sets it, while the visit
 * is in the room or completed (db/followUps.ts says the same); anyone else
 * reads what was set, and nothing shows before it is. Works offline: each
 * choice is one write through mutate().
 */
export default function FollowUpChips({ visit, actingPractitionerId }: FollowUpChipsProps) {
  const stored = useLiveQuery(() => db.follow_ups.where("visit_id").equals(visit.id).first(), [visit.id]);
  // A freed visit row reused for another patient keeps the earlier patient's follow-up: not this visit's.
  const followUp = stored && stored.patient_id === visit.patient_id ? stored : undefined;
  const takenByEarlier = stored !== undefined && followUp === undefined;
  const [otherDate, setOtherDate] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);
  const canSet =
    actingPractitionerId !== null &&
    actingPractitionerId === visit.practitioner_id &&
    (visit.status === VisitStatus.InRoom || visit.status === VisitStatus.Completed);
  const chosen = followUpChoiceOf(followUp, visit.visit_date);

  const closedLine =
    followUp?.status === FollowUpStatus.Closed && followUp.closed_reason !== FollowUpCloseReason.NotNeeded
      ? `${T.followUpClosedPrefix} ${followUp.closed_reason === FollowUpCloseReason.Refused ? T.followUpClosedRefused : T.followUpClosedUnreachable}`
      : null;

  if (!canSet) {
    if (!followUp) {
      return null;
    }
    return (
      <p className="border-t border-dashed border-rule pt-3.5 text-[12.5px] text-muted">
        {T.followUpHeading}:{" "}
        {closedLine ?? (followUp.status === FollowUpStatus.Closed ? (
          T.followUpNone
        ) : (
          <SlashDate className="font-semibold text-text">{formatSlashDayMonth(followUp.due_date)}</SlashDate>
        ))}
      </p>
    );
  }

  if (takenByEarlier) {
    return (
      <p className="border-t border-dashed border-rule pt-3.5 text-[12.5px] text-muted">
        {T.followUpHeading}: {T.followUpTakenByEarlier}
      </p>
    );
  }

  async function save(target: FollowUpTarget) {
    setIsSaving(true);
    setError(null);
    try {
      await setVisitFollowUp(db, visit.id, target);
      setOtherDate(null);
    } catch (caught) {
      setError(errorLine(caught));
    } finally {
      setIsSaving(false);
    }
  }

  function choose(choice: FollowUpChoice | "") {
    if (isSaving || choice === "") {
      return;
    }
    if (choice === FollowUpChoice.Date) {
      setOtherDate(chosen === FollowUpChoice.Date && followUp ? followUp.due_date : "");
      return;
    }
    void save(choice === FollowUpChoice.None ? { kind: "none" } : { kind: "due", dueDate: presetDueDate(visit.visit_date, choice) });
  }

  const label = (choice: FollowUpChoice) => {
    if (choice === FollowUpChoice.None) {
      return T.followUpNone;
    }
    const base = choice === FollowUpChoice.Date ? T.followUpOtherDate : PRESET_LABELS[choice];
    const day: ClinicDay | null =
      chosen !== choice || !followUp ? null : choice === FollowUpChoice.Date ? followUp.due_date : presetDueDate(visit.visit_date, choice);
    return day === null ? base : (
      <>
        {base} · <SlashDate>{formatSlashDayMonth(day)}</SlashDate>
      </>
    );
  };

  const typed = otherDate?.trim() ?? "";
  return (
    // `.fup`
    <section aria-label={T.followUpHeading} data-support-write className="flex flex-col gap-1.5 border-t border-dashed border-rule pt-3.5">
      <span className="text-[11px] font-bold tracking-[0.05em] text-muted">{T.followUpHeading}</span>
      <ToggleGroup<FollowUpChoice | "">
        variant="chip"
        label={T.followUpHeading}
        value={otherDate !== null ? FollowUpChoice.Date : (chosen ?? "")}
        onChange={choose}
        options={[...PRESETS, FollowUpChoice.Date, FollowUpChoice.None].map((choice) => ({ value: choice, label: label(choice) }))}
      />
      {closedLine && <p className="text-[12.5px] font-semibold text-muted">{closedLine}</p>}
      {otherDate !== null && (
        <form
          className="mt-1.5 flex flex-wrap items-end gap-2"
          noValidate
          onSubmit={(event) => {
            event.preventDefault();
            if (!isValidFollowUpDate(visit.visit_date, typed)) {
              setError(T.followUpInvalidDate);
              return;
            }
            void save({ kind: "due", dueDate: typed });
          }}
        >
          <Field label={T.followUpDateLabel} id={`follow-up-date-${visit.id}`}>
            <TextInput
              variant="mono"
              dir="ltr"
              inputMode="text"
              placeholder={T.followUpDatePlaceholder}
              value={otherDate}
              onChange={(event) => setOtherDate(event.target.value)}
            />
          </Field>
          <Button type="submit" variant="secondary" size="sm" className="min-h-11" disabled={isSaving}>
            {T.followUpSetDate}
          </Button>
          <Button variant="plain" size="sm" className="min-h-11" onClick={() => setOtherDate(null)}>
            {T.followUpCancel}
          </Button>
        </form>
      )}
      {error && (
        <p role="alert" className="text-[12.5px] font-semibold text-danger">
          {error}
        </p>
      )}
    </section>
  );
}
