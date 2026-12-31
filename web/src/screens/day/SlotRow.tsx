import type { VisitResponseKind } from "../../db/types";
import { useEffect, useState } from "react";
import { isSupportMode } from "../../auth/supportMode";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Ltr from "../../components/Ltr";
import { formatEgyptianPhoneForDisplay } from "../../domain/phone";
import type { ClinicDay } from "../../domain/time";
import { VisitStatus } from "../../domain/visitStatus";
import type { Patient, Service, Visit } from "../../db/types";
import { computeActorRecency } from "./actorRecency";
import { dayScreenStrings } from "./strings";
import { slotUntilText } from "./slotUntil";
import { statusVisual, visitStatusLabel } from "./statusStyle";
import VisitMenu, { type VisitMenuActions } from "./VisitMenu";

interface SlotRowProps {
  time: string;
  showTime?: boolean;
  visit?: Visit;
  patient?: Patient;
  service?: Service;
  /** True for every visit after the first sharing this clock time (only reachable through the overbook flow). */
  isExtraAtTime?: boolean;
  /** A still-active visit outside the day's hours (a closed date, or new hours for the date) — db/scheduleExceptions.ts. */
  isOutsideHours?: boolean;
  /** Present only when a single tap on this row does something (see visitActions.ts). */
  onPrimaryAction?: () => void;
  /** True while this row's visit is in its post-tap cooldown — see advanceCooldown.ts. Never affects the empty-slot action, which never advances a visit. */
  disablePrimaryAction?: boolean;
  /** Present only when this row's visit is eligible for the overflow menu. */
  menu?: VisitMenuActions;
  /** Present only for a genuinely (or visually) empty slot when booking is currently possible. */
  onTapEmptySlot?: () => void;
  /** Resolved "recorded by" label for the visit's created_by membership — see actorLabel.ts. */
  actorLabel?: string;
  /** Today, for the actor byline's "· أمس" / short-date suffix — see actorRecency.ts. */
  today: ClinicDay;
  /** Present only when this row's visit is in_room or completed — opens the visit form sheet (see VisitFormSheet.tsx). */
  onOpenVisitForm?: () => void;
  /** True for a completed visit with no visit_form_data row at all — a passive note, never a warning. */
  showEmptyFormHint?: boolean;
  /** The visit's latest answer to its confirmation link (P9). */
  response?: VisitResponseKind;
  /** Present when a postponing answer can open the move sheet ("عايزين يأجّلوا"). */
  onPostponeMove?: () => void;
}

// The row's tappable part (time | patient): the whole first line below `sm`,
// the space the trailing column leaves from `sm` up. min-w-0 on it and
// minmax(0,1fr) on the patient column let a long name truncate instead of
// pushing the trailing column out of the row.
const ROW_MAIN = "grid min-w-0 grow basis-full grid-cols-[60px_minmax(0,1fr)] items-center gap-3.5 text-start sm:basis-0";

const REOPENED_STATUSES = new Set<string>([VisitStatus.Cancelled, VisitStatus.NoShow]);

// in_room and no_show are the two statuses whose `.until` text is a live
// "elapsed since" count, so only they need the minute tick below.
const LIVE_UNTIL_STATUSES = new Set<string>([VisitStatus.InRoom, VisitStatus.NoShow]);

/**
 * One row of the day grid (prototype `.slot`, #s2): time | patient | status
 * pill, with a 3px left accent stripe carrying the status colour
 * (statusStyle.ts). The row's primary button still covers the time+patient
 * area and keeps its exact advance/open-form/cooldown behaviour from before
 * this task; the overflow menu and visit-form pill sit beside the status
 * pill in the trailing column, all centred in the row.
 *
 * Below `sm` a visit row takes two lines: time and patient on the first (the
 * patient gets all the width left), the status pill, visit-form chip and
 * menu on the second, at the end, under the patient column. From `sm` up they
 * share the one line, as before.
 */
export default function SlotRow({
  time,
  showTime = true,
  visit,
  patient,
  service,
  isExtraAtTime = false,
  isOutsideHours = false,
  onPrimaryAction,
  disablePrimaryAction = false,
  menu,
  onTapEmptySlot,
  actorLabel,
  today,
  onOpenVisitForm,
  showEmptyFormHint = false,
  response,
  onPostponeMove,
}: SlotRowProps) {
  const visual = visit ? statusVisual(visit.status) : null;
  const handleClick = onPrimaryAction ?? onTapEmptySlot;
  const isTappable = !isSupportMode() && Boolean(handleClick);

  // `.until`'s "minutes since" text (in_room/no_show) is wall-clock-derived,
  // so nothing re-renders it on its own — this tick forces one every minute.
  const [, forceMinuteTick] = useState(0);
  const isLive = visit !== undefined && LIVE_UNTIL_STATUSES.has(visit.status);
  useEffect(() => {
    if (!isLive) {
      return;
    }
    const interval = setInterval(() => forceMinuteTick((tick) => tick + 1), 60_000);
    return () => clearInterval(interval);
  }, [isLive]);

  if (!visual || !visit) {
    return (
      <li className="relative grid grid-cols-[60px_1fr_auto] items-center gap-3.5 border-b border-hair px-[18px] py-2.5 last:border-b-0 before:absolute before:inset-y-0 before:start-0 before:w-[3px] before:bg-transparent before:content-[''] hover:bg-field">
        <span className="text-sm font-medium leading-none tracking-[-0.02em] text-muted tabular-nums">
          {showTime && <Ltr>{time}</Ltr>}
        </span>
        <span className="text-xs text-muted">{dayScreenStrings.emptySlotFreeLabel}</span>
        {isTappable ? (
          <Button
            variant="dashed"
            onClick={handleClick}
            aria-label={dayScreenStrings.emptySlot}
            data-slot-time={time}
          >
            {dayScreenStrings.emptySlotQuickActionLabel}
          </Button>
        ) : !isSupportMode() ? (
          <span className="text-[11.5px] font-semibold text-muted" aria-hidden="true">
            {dayScreenStrings.emptySlotQuickActionLabel}
          </span>
        ) : null}
      </li>
    );
  }

  const phoneDisplay = patient?.phone ? formatEgyptianPhoneForDisplay(patient.phone) : null;
  const recency = computeActorRecency(visit.created_at, today);
  const until = slotUntilText(visit, patient, today, new Date());

  const timeBlock = (
    <span className={`text-sm font-bold leading-none tracking-[-0.02em] tabular-nums ${visual.timeClassName}`}>
      {showTime && <Ltr>{time}</Ltr>}
      {until && <span className={`mt-[3px] block text-[10px] font-medium ${visual.untilClassName}`}>{until}</span>}
    </span>
  );

  const whoBlock = (
    <span className="flex min-w-0 flex-col gap-px">
      <span className={`truncate text-sm font-semibold leading-[1.3] tracking-[-0.005em] ${visual.nameClassName}`}>
        {patient?.full_name}
      </span>
      {/* One line of text that truncates as a whole: nothing in it can push
          past the row, and the ellipsis cuts into the text itself. Real
          spaces between the parts keep Arabic letters from joining across
          them; the leading badges are small atomic boxes. */}
      <span className={`truncate text-[11px] leading-5 ${visual.metaClassName}`}>
        {isExtraAtTime && (
          <Badge appearance="soft" tone="neutral" className="me-1.5 inline-block align-middle leading-none">
            {dayScreenStrings.overbookedRowBadge}
          </Badge>
        )}
        {isOutsideHours && (
          <Badge appearance="soft" tone="warning" className="me-1.5 inline-block align-middle leading-none">
            {dayScreenStrings.outsideHoursRowBadge}
          </Badge>
        )}
        {response === "coming" && (
          <Badge appearance="soft" tone="green" className="me-1.5 inline-block align-middle leading-none">
            {dayScreenStrings.responseComingBadge}
          </Badge>
        )}
        {response === "on_way" && (
          <Badge appearance="soft" tone="green" className="me-1.5 inline-block align-middle leading-none">
            {dayScreenStrings.responseOnWayBadge}
          </Badge>
        )}
        {response === "postpone" && !onPostponeMove && (
          <Badge appearance="soft" tone="copper" className="me-1.5 inline-block align-middle leading-none">
            {dayScreenStrings.responsePostponeBadge}
          </Badge>
        )}
        {service && <span>{service.name}</span>}
        {phoneDisplay && (
          <>
            {" "}
            <span aria-hidden="true" className="mx-1 inline-block h-[3px] w-[3px] rounded-full bg-faint align-middle" />{" "}
            <Ltr className="font-mono text-[10.5px] tracking-[0.02em]">{phoneDisplay}</Ltr>
          </>
        )}
        {REOPENED_STATUSES.has(visit.status) && (
          <>
            {" "}
            <span>{dayScreenStrings.slotAvailableAgain}</span>
          </>
        )}
      </span>
      {actorLabel && (
        <span className="mt-0.5 truncate text-[10px] text-muted">
          {dayScreenStrings.recordedByPrefix} {actorLabel}
          {recency?.kind === "yesterday" && ` · ${dayScreenStrings.actorYesterdaySuffix}`}
          {recency?.kind === "earlier" && (
            <>
              {" · "}
              <Ltr>{`${recency.day}/${recency.month}`}</Ltr>
            </>
          )}
        </span>
      )}
      {showEmptyFormHint && <span className="truncate text-[10px] text-muted">{dayScreenStrings.visitFormEmptyHint}</span>}
    </span>
  );

  return (
    <li
      data-visit-row-id={visit.id}
      className={`relative flex flex-wrap items-center gap-x-3.5 gap-y-2 border-b border-hair px-[18px] py-3 transition-colors duration-150 last:border-b-0 before:absolute before:inset-y-0 before:start-0 before:w-[3px] before:content-[''] hover:bg-field ${visual.stripeClassName} ${visual.rowBgClassName}`}
    >
      {isTappable ? (
        <button
          type="button"
          onClick={handleClick}
          disabled={onPrimaryAction ? disablePrimaryAction : undefined}
          className={ROW_MAIN}
        >
          {timeBlock}
          {whoBlock}
        </button>
      ) : (
        <div className={ROW_MAIN}>
          {timeBlock}
          {whoBlock}
        </div>
      )}
      {/* `.slot .state`, centred in the row like the prototype's; the
          visit-form chip and the menu sit beside it on the same line. Below
          `sm` they take the second line, inset by the time column (60px)
          and its gap. */}
      <div className="flex basis-full items-center justify-end gap-1.5 ps-[74px] sm:flex-none sm:ps-0">
        <Badge {...visual.badge} shape="pill">
          {visitStatusLabel(visit.status, patient?.gender)}
        </Badge>
        {onOpenVisitForm && (
          <button
            data-support-nav
            type="button"
            onClick={onOpenVisitForm}
            className="shrink-0 rounded-chip bg-field px-2 py-0.5 text-xs text-muted hover:bg-green-wash hover:text-green"
          >
            {dayScreenStrings.visitFormPillLabel}
          </button>
        )}
        {response === "postpone" && onPostponeMove && (
          // The patient asked to move it from the link: one tap opens the move sheet; nothing moves by itself.
          <button
            data-support-write
            type="button"
            onClick={onPostponeMove}
            className="min-h-11 shrink-0 rounded-chip border border-copper-line bg-copper-wash px-2 py-0.5 text-xs font-semibold text-copper-ink hover:bg-copper hover:text-on-copper"
          >
            {dayScreenStrings.responsePostponeBadge}
          </button>
        )}
        {menu && <VisitMenu actions={menu} />}
      </div>
    </li>
  );
}
