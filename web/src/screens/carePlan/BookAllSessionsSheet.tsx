import { useState } from "react";
import { createPortal } from "react-dom";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Field, { TextInput } from "../../components/ui/Field";
import { SheetPanelBody, SheetPanelFoot } from "../../components/ui/SheetPanel";
import TimeField from "../../components/ui/TimeField";
import ToggleChip from "../../components/ui/ToggleChip";
import { BookAllError, bookAllSessions } from "../../db/bookAllSessions";
import { db } from "../../db/database";
import type { CarePlan, Schedule, ScheduleException, Visit } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";
import {
  BOOK_ALL_HORIZON_DAYS,
  applyChanges,
  planBookAll,
  type PlannerSession,
  type Proposal,
} from "../../domain/bookAllPlanner";
import { CarePlanSessionState } from "../../domain/carePlan";
import { isClinicDay } from "../../domain/followUps";
import { generateSlotTimes } from "../../domain/schedule";
import { effectiveScheduleMode, ScheduleMode } from "../../domain/scheduleMode";
import { addDaysToClinicDay, clockTimeInCairo, todayInCairo, weekdayOf, type ClinicDay, type ClockTime } from "../../domain/time";
import { BOOK_ALL_MAX_SESSIONS } from "../../domain/bookAllPlanner";
import Sheet from "../day/Sheet";
import SheetHeader from "../day/SheetHeader";
import { bookButtonLabel, chosenProposals, proposalTag, proposalWhen, slotTimesOn } from "./bookAllModel";
import { derivePlanSessions } from "./carePlanModel";
import { bookAllStrings as B } from "./strings";

interface BookAllSessionsSheetProps {
  plan: CarePlan;
  onDismiss: () => void;
}

/** The chips run Saturday first, as the design's do. */
const CHIP_ORDER = [6, 0, 1, 2, 3, 4, 5];

const TAG_TONE = { ok: "green", warn: "warning", bad: "danger" } as const;

/**
 * "احجز كل الجلسات" (screen 25, docs/design-phase-2-4.md's P4): the plan's
 * suggested sessions, each proposed on a chosen weekday from a start day,
 * at a time on slots days (domain/bookAllPlanner.ts). Each row can be
 * changed ("غيّر") or left out ("سيبها"); "احجز N جلسات" books them all in
 * one write (db/bookAllSessions.ts). Anyone who books may use it. Rendered
 * in a body-level portal, over the plan's sheet.
 */
export default function BookAllSessionsSheet({ plan, onDismiss }: BookAllSessionsSheetProps) {
  const today = todayInCairo();
  const base = useLiveQuery(async () => {
    const [patient, items, services, schedules, exceptions] = await Promise.all([
      db.patients.get(plan.patient_id),
      db.care_plan_items.where("care_plan_id").equals(plan.id).toArray(),
      db.services.toArray(),
      db.schedules.toArray(),
      db.schedule_exceptions.toArray(),
    ]);
    const linked = items.map((item) => item.visit_id).filter((visitId): visitId is string => visitId !== null);
    const sessionVisits = (linked.length === 0 ? [] : await db.visits.bulkGet(linked)).filter((visit): visit is Visit => visit !== undefined);
    return {
      patientName: patient?.full_name ?? "",
      sessions: derivePlanSessions(items, sessionVisits, services),
      schedules: schedules.filter((row) => row.practitioner_id === plan.practitioner_id),
      exceptions: exceptions.filter((exception) => exception.practitioner_id === plan.practitioner_id),
    };
  }, [plan.id, plan.patient_id, plan.practitioner_id]);

  if (!base) {
    return null;
  }
  return createPortal(
    <div className="print:hidden">
      <BookAllForm plan={plan} today={today} base={base} onDismiss={onDismiss} />
    </div>,
    document.body,
  );
}

interface BookAllBase {
  patientName: string;
  sessions: ReturnType<typeof derivePlanSessions>;
  schedules: Schedule[];
  exceptions: ScheduleException[];
}

function BookAllForm({ plan, today, base, onDismiss }: { plan: CarePlan; today: ClinicDay; base: BookAllBase; onDismiss: () => void }) {
  const suggested = base.sessions.filter((session) => session.state === CarePlanSessionState.Suggested);
  const firstIndex = base.sessions.findIndex((session) => session.state === CarePlanSessionState.Suggested);
  const previousDay =
    base.sessions
      .slice(0, Math.max(firstIndex, 0))
      .filter((session) => session.visit !== null)
      .map((session) => session.date)
      .filter((date): date is ClinicDay => date !== null)
      .at(-1) ?? null;
  const firstDate = suggested[0]?.date ?? null;
  const initialStart = firstDate !== null && firstDate > today ? firstDate : today;
  const atBranch = base.schedules.filter((row) => row.location_id === plan.location_id);
  // The time defaults to the first slot of the start day's own hours, else of any slots day at the branch.
  const slotsRow =
    atBranch.find((row) => row.weekday === weekdayOf(initialStart) && effectiveScheduleMode(row, initialStart) === ScheduleMode.Slots) ??
    atBranch.find((row) => effectiveScheduleMode(row, initialStart) === ScheduleMode.Slots);
  const hasSlots = slotsRow !== undefined;

  const [weekdays, setWeekdays] = useState<Set<number>>(() => new Set([weekdayOf(initialStart)]));
  const [time, setTime] = useState<ClockTime>(() => (slotsRow ? (generateSlotTimes(slotsRow)[0] ?? "17:00") : "17:00"));
  const [startText, setStartText] = useState<string>(initialStart);
  const [leftOut, setLeftOut] = useState<Set<string>>(new Set());
  const [overrides, setOverrides] = useState<Map<string, { day: ClinicDay; time: ClockTime }>>(new Map());
  const [changing, setChanging] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [isBooking, setIsBooking] = useState(false);

  const startDay = isClinicDay(startText) && startText >= today ? startText : null;
  const visits = useLiveQuery<Visit[]>(
    () =>
      startDay === null
        ? Promise.resolve([])
        : db.visits
            .where("[practitioner_id+visit_date]")
            .between([plan.practitioner_id, startDay], [plan.practitioner_id, addDaysToClinicDay(startDay, BOOK_ALL_HORIZON_DAYS)], true, true)
            .toArray(),
    [plan.practitioner_id, startDay],
  );

  const sessions: PlannerSession[] = suggested.map((session) => ({
    itemId: session.item.id,
    sequence: session.item.sequence,
    serviceId: session.item.service_id,
    minGapDays: session.item.min_gap_days,
  }));
  const context = {
    practitionerId: plan.practitioner_id,
    locationId: plan.location_id,
    schedules: base.schedules,
    exceptions: base.exceptions,
    visits: visits ?? [],
    time: hasSlots ? time : null,
    now: { day: today, time: clockTimeInCairo(new Date().toISOString()) },
  };
  const proposals: Proposal[] = (() => {
    if (startDay === null || visits === undefined) {
      return [];
    }
    const planned = planBookAll({ ...context, sessions, previousDay, weekdays, startDay });
    return applyChanges(planned, overrides, { ...context, sessions, startDay });
  })();
  const chosen = chosenProposals(proposals, leftOut);

  function toggleDay(weekday: number) {
    setWeekdays((current) => {
      const next = new Set(current);
      if (next.has(weekday)) {
        next.delete(weekday);
      } else {
        next.add(weekday);
      }
      return next;
    });
  }

  async function book() {
    setError(null);
    setIsBooking(true);
    try {
      await bookAllSessions(db, plan, chosen);
      onDismiss();
    } catch (caught) {
      const code = caught instanceof Error ? caught.message : "";
      setError(code === BookAllError.SlotTaken ? B.errorSlotTaken : code === BookAllError.DayClosed ? B.errorDayClosed : B.errorFailed);
    } finally {
      setIsBooking(false);
    }
  }

  return (
    <Sheet onDismiss={onDismiss}>
      <SheetHeader title={`${B.titlePrefix} ${base.patientName}`} onDismiss={onDismiss} />
      <SheetPanelBody>
        {suggested.length === 0 ? (
          <p className="text-[12.5px] text-muted">{B.nothingSuggested}</p>
        ) : (
          <>
            <div className="flex flex-col gap-[5px]">
              <span className="text-[11px] font-bold tracking-[0.02em] text-muted">{B.daysLabel}</span>
              <div role="group" aria-label={B.daysLabel} className="flex flex-wrap gap-1.5">
                {CHIP_ORDER.map((weekday) => (
                  <ToggleChip key={weekday} variant="chip" pressed={weekdays.has(weekday)} onClick={() => toggleDay(weekday)}>
                    {B.weekdays[weekday]}
                  </ToggleChip>
                ))}
              </div>
            </div>
            <div className="grid grid-cols-1 gap-3 min-[420px]:grid-cols-2">
              {hasSlots && (
                <Field label={B.timeLabel} id="book-all-time">
                  <TimeField label={B.timeLabel} value={time} onChange={(value) => setTime(value as ClockTime)} />
                </Field>
              )}
              <Field label={B.fromLabel} id="book-all-from" error={startDay === null ? B.invalidDay : undefined}>
                <TextInput variant="mono" dir="ltr" inputMode="text" placeholder={B.dayPlaceholder} value={startText} onChange={(event) => setStartText(event.target.value.trim())} />
              </Field>
            </div>
            <ul aria-label={B.resultsLabel} className="flex flex-col gap-1.5">
              {proposals.map((proposal) => {
                const isLeftOut = leftOut.has(proposal.itemId);
                const tag = proposalTag(proposal, slotTimesOn(base.schedules, base.exceptions, plan.practitioner_id, plan.location_id, proposal.day), isLeftOut);
                return (
                  // `.ses`
                  <li key={proposal.itemId} className="grid grid-cols-[30px_1fr_auto] items-center gap-2.5 rounded-control border border-rule bg-field px-3 py-2">
                    <span className="flex h-[26px] w-[26px] items-center justify-center rounded-full bg-card text-[12px] font-bold tabular-nums text-muted">
                      {proposal.sequence}
                    </span>
                    <div className="min-w-0">
                      {proposal.day !== null && <b className="me-2 text-[13px] tabular-nums text-text">{proposalWhen(proposal)}</b>}
                      <Badge appearance="soft" tone={TAG_TONE[tag.tone]}>
                        {tag.text}
                      </Badge>
                      {changing === proposal.itemId && (
                        <ChangeRow
                          initialDay={proposal.day ?? startDay ?? today}
                          initialTime={proposal.time ?? time}
                          hasSlots={hasSlots}
                          minDay={startDay ?? today}
                          onApply={(day, at) => {
                            setOverrides((current) => new Map(current).set(proposal.itemId, { day, time: at }));
                            setChanging(null);
                          }}
                          onCancel={() => setChanging(null)}
                        />
                      )}
                    </div>
                    <div className="flex flex-col gap-1 min-[420px]:flex-row">
                      <Button
                        variant="plain"
                        size="sm"
                        className="min-h-11"
                        aria-label={`${B.change} ${B.sessionWord} ${proposal.sequence}`}
                        onClick={() => setChanging(proposal.itemId)}
                      >
                        {B.change}
                      </Button>
                      <Button
                        variant="plain"
                        size="sm"
                        className="min-h-11"
                        aria-label={`${isLeftOut ? B.putBack : B.leaveOut} ${B.sessionWord} ${proposal.sequence}`}
                        onClick={() =>
                          setLeftOut((current) => {
                            const next = new Set(current);
                            if (isLeftOut) {
                              next.delete(proposal.itemId);
                            } else {
                              next.add(proposal.itemId);
                            }
                            return next;
                          })
                        }
                      >
                        {isLeftOut ? B.putBack : B.leaveOut}
                      </Button>
                    </div>
                  </li>
                );
              })}
            </ul>
            {suggested.length > BOOK_ALL_MAX_SESSIONS && (
              <p className="text-[11.5px] text-muted">{B.firstForty}</p>
            )}
            {error && (
              <p role="alert" className="text-[12.5px] text-danger">
                {error}
              </p>
            )}
          </>
        )}
      </SheetPanelBody>
      <SheetPanelFoot>
        <div data-support-write className="contents">
          <Button variant="primary" disabled={chosen.length === 0 || isBooking} onClick={() => void book()}>
            {bookButtonLabel(chosen.length)}
          </Button>
        </div>
        <Button variant="secondary" onClick={onDismiss}>
          {B.cancel}
        </Button>
      </SheetPanelFoot>
    </Sheet>
  );
}

/** "غيّر": another day, and a time on a slots day, for one session. */
function ChangeRow({
  initialDay,
  initialTime,
  hasSlots,
  minDay,
  onApply,
  onCancel,
}: {
  initialDay: ClinicDay;
  initialTime: ClockTime;
  hasSlots: boolean;
  minDay: ClinicDay;
  onApply: (day: ClinicDay, time: ClockTime) => void;
  onCancel: () => void;
}) {
  const [dayText, setDayText] = useState<string>(initialDay);
  const [at, setAt] = useState<ClockTime>(initialTime);
  const valid = isClinicDay(dayText) && dayText >= minDay;
  return (
    <div className="mt-2 flex flex-col gap-2">
      <Field label={B.changeDayLabel} id={`book-all-change-${initialDay}`} error={valid ? undefined : B.invalidDay}>
        <TextInput variant="mono" dir="ltr" inputMode="text" value={dayText} onChange={(event) => setDayText(event.target.value.trim())} />
      </Field>
      {hasSlots && (
        <Field label={B.timeLabel} id={`book-all-change-time-${initialDay}`}>
          <TimeField label={B.timeLabel} value={at} onChange={(value) => setAt(value as ClockTime)} />
        </Field>
      )}
      <div className="flex gap-2">
        <Button variant="secondary" size="sm" className="min-h-11" disabled={!valid} onClick={() => onApply(dayText, at)}>
          {B.changeApply}
        </Button>
        <Button variant="plain" size="sm" className="min-h-11" onClick={onCancel}>
          {B.changeCancel}
        </Button>
      </div>
    </div>
  );
}
