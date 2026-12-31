import type { VisitResponseKind } from "../../db/types";
import type { ReactNode } from "react";
import { waitingVisits } from "../../domain/queueReorder";
import Ltr from "../../components/Ltr";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Card, { CardFooter, CardHead } from "../../components/ui/Card";
import { effectiveScheduleMode, ScheduleMode } from "../../domain/scheduleMode";
import { clockTimeInCairo, type ClinicDay, type ClockTime } from "../../domain/time";
import { VisitStatus } from "../../domain/visitStatus";
import type { Patient, Schedule, Service, Visit } from "../../db/types";
import { ACTIVE_VISIT_STATUSES } from "../../domain/scheduleExceptions";
import { closedDayRows, computeGridRows } from "./dayGrid";
import { computeEmptySlots } from "./emptySlots";
import { queueInRoomMeta } from "./queueInRoomMeta";
import { computeQueueRowEstimate, computeQueueSummary } from "./queueSummary";
import { DEFAULT_NEAR_AT, sessionStartOf, type TurnContext, type TurnHistory } from "../../domain/turnInput";
import QueueRow, { type QueueRowKind } from "./QueueRow";
import { resolveDayScheduleState } from "./scheduleState";
import SlotRow from "./SlotRow";
import { arrivedWord, statusVisual, visitStatusLabel } from "./statusStyle";
import { dayScreenStrings } from "./strings";
import { isMenuEligible, isQueueWaiting, primaryAdvanceTarget } from "./visitActions";

interface PractitionerColumnProps {
  practitionerName: string;
  showLabel: boolean;
  /** Today's schedule for this practitioner at the selected location, if any — either mode. */
  todaysSchedule: Schedule | undefined;
  /** Whether this practitioner has any schedule row at all, for any weekday. */
  hasAnySchedule: boolean;
  /** Today is closed for this practitioner by a schedule exception (domain/scheduleExceptions.ts). */
  isClosedDate?: boolean;
  /** That closure's optional reason ("سبب الإجازة"), shown on the closed day's line. */
  closedReason?: string | null;
  /** The weekday's own row, before any exception — on a closed date, which mode its visits were booked in. */
  weeklySchedule?: Schedule;
  visits: readonly Visit[];
  patientsById: ReadonlyMap<string, Patient>;
  servicesById: ReadonlyMap<string, Service>;
  /** Which of these visits have an invoice, and which — see db/visitCompletion.ts. */
  invoiceIdByVisitId: ReadonlyMap<string, string>;
  /** The doctor's recent median at this branch (domain/turnInput.ts): the queue's expected times before two are done today. */
  turnHistory?: TurnHistory;
  /** day_state.delay_minutes: the queue's expected times count from the session's start plus it. */
  delayMinutes?: number;
  /** Resolved "recorded by" label per visit id — slots mode only for now (queue mode is a separate task). */
  actorLabelByVisitId: ReadonlyMap<string, string>;
  /** Which visits already have a visit_form_data row — see db/visitForm.ts. Drives the completed-row empty-form hint. */
  formDataVisitIds: ReadonlySet<string>;
  /** Each visit's latest answer to its confirmation link (P9). */
  responseByVisitId?: ReadonlyMap<string, VisitResponseKind>;
  /** Visit ids whose primary row button is in its post-tap cooldown — see advanceCooldown.ts. */
  advancingVisitIds: ReadonlySet<string>;
  today: ClinicDay;
  /** Present only when booking is currently possible — slots mode only. Tapping an empty slot opens the booking sheet pre-filled with that time. */
  onTapEmptySlot?: (time: ClockTime) => void;
  /** The card footer's primary action — opens the booking sheet with no preset time/queue position. Present only when booking is currently possible. */
  onOpenBooking?: () => void;
  /** The card footer's secondary "مريض جه دلوقتي" action. Present only when booking is currently possible. */
  onWalkIn?: () => void;
  onAdvance: (visit: Visit, toStatus: VisitStatus) => void;
  openMenuVisitId: string | null;
  onOpenMenu: (visitId: string) => void;
  onCloseMenu: () => void;
  onRequestMove: (visit: Visit) => void;
  onRequestCancel: (visit: Visit) => void;
  onMarkNoShow: (visit: Visit) => void;
  onOpenInvoice: (invoiceId: string) => void;
  /** The overflow menu's "ابعت رسالة", offered on any visit whose patient exists (SendMessageSheet). */
  onSendMessage?: (visit: Visit) => void;
  /** The overflow menu's "ملف المريض", offered on any visit whose patient exists (PatientProfileSheet). */
  onOpenProfile: (visit: Visit) => void;
  onSendToEnd: (visit: Visit) => void;
  /** Queue mode's reorder buttons on the waiting rows; undefined when the signed-in role may not reorder (domain/queueReorder.ts). */
  onMoveWaiting?: (visit: Visit, direction: "up" | "down") => void;
  onOpenVisitForm?: (visit: Visit) => void;
  /** The slots card's trailing action ("ورقة الغد") — slots mode only. The audit log ("السجل") moved to AppShell's rail. */
  onOpenDaySheet?: () => void;
}

export default function PractitionerColumn({
  practitionerName,
  showLabel,
  todaysSchedule,
  hasAnySchedule,
  isClosedDate = false,
  closedReason = null,
  weeklySchedule,
  visits,
  patientsById,
  servicesById,
  invoiceIdByVisitId,
  turnHistory = NO_TURN_HISTORY,
  delayMinutes = 0,
  actorLabelByVisitId,
  formDataVisitIds,
  responseByVisitId,
  advancingVisitIds,
  today,
  onTapEmptySlot,
  onOpenBooking,
  onWalkIn,
  onAdvance,
  openMenuVisitId,
  onOpenMenu,
  onCloseMenu,
  onRequestMove,
  onRequestCancel,
  onMarkNoShow,
  onOpenInvoice,
  onSendMessage,
  onOpenProfile,
  onSendToEnd,
  onMoveWaiting,
  onOpenVisitForm,
  onOpenDaySheet,
}: PractitionerColumnProps) {
  const scheduleState = resolveDayScheduleState(todaysSchedule, hasAnySchedule);
  // A closed date still lists the visits booked on it, each flagged — a
  // closure never cancels them.
  const closedRows = isClosedDate && scheduleState.kind !== "scheduled" ? closedDayRows(visits) : [];
  const isClosedQueueDay =
    isClosedDate &&
    scheduleState.kind !== "scheduled" &&
    weeklySchedule !== undefined &&
    effectiveScheduleMode(weeklySchedule, today) === ScheduleMode.Queue &&
    visits.some((visit) => ACTIVE_VISIT_STATUSES.has(visit.status));

  if (scheduleState.kind !== "scheduled" && closedRows.length === 0 && !isClosedQueueDay) {
    const message = isClosedDate
      ? dayScreenStrings.dayClosedByException
      : scheduleState.kind === "day_off"
        ? dayScreenStrings.noScheduleToday
        : dayScreenStrings.scheduleNotConfigured;

    return (
      <div className="rounded-panel border border-rule p-6 text-center">
        {showLabel && <h3 className="text-lg font-medium">{practitionerName}</h3>}
        <p className="mt-2 text-muted">{message}</p>
        {isClosedDate && closedReason && (
          <p className="mt-1 text-sm text-muted">
            {dayScreenStrings.closureReasonPrefix} {closedReason}
          </p>
        )}
        {scheduleState.kind === "not_configured" && (
          <p className="mt-1 text-sm text-muted">{dayScreenStrings.scheduleNotConfiguredHint}</p>
        )}
      </div>
    );
  }

  if (isClosedQueueDay || (scheduleState.kind === "scheduled" && effectiveScheduleMode(scheduleState.schedule, today) === ScheduleMode.Queue)) {
    return (
      <QueueColumn
        isClosedDate={isClosedQueueDay}
        closedReason={closedReason}
        practitionerName={practitionerName}
        showLabel={showLabel}
        visits={visits}
        patientsById={patientsById}
        servicesById={servicesById}
        invoiceIdByVisitId={invoiceIdByVisitId}
        turnContext={{
          mode: "queue",
          delayMinutes,
          sessionStart: sessionStartOf(todaysSchedule, today),
          history: turnHistory,
          nearAt: DEFAULT_NEAR_AT,
        }}
        actorLabelByVisitId={actorLabelByVisitId}
        formDataVisitIds={formDataVisitIds}
        responseByVisitId={responseByVisitId}
        advancingVisitIds={advancingVisitIds}
        onAdvance={onAdvance}
        openMenuVisitId={openMenuVisitId}
        onOpenMenu={onOpenMenu}
        onCloseMenu={onCloseMenu}
        onRequestCancel={onRequestCancel}
        onMarkNoShow={onMarkNoShow}
        onOpenInvoice={onOpenInvoice}
        onSendMessage={onSendMessage}
        onOpenProfile={onOpenProfile}
        onSendToEnd={onSendToEnd}
        onMoveWaiting={onMoveWaiting}
        onOpenVisitForm={onOpenVisitForm}
        onOpenBooking={isClosedQueueDay ? undefined : onOpenBooking}
        onWalkIn={isClosedQueueDay ? undefined : onWalkIn}
        today={today}
      />
    );
  }

  const schedule = scheduleState.kind === "scheduled" ? scheduleState.schedule : null;
  const rows = schedule ? computeGridRows(schedule, visits) : closedRows;
  // Only computed when booking is actually possible, since it's the one
  // extra piece of work this component would otherwise do on every render
  // for no reason — see emptySlots.ts, the exact same source of truth
  // BookingSheet's own slot list reads from.
  const emptySlotTimes = onTapEmptySlot && schedule
    ? new Set(computeEmptySlots(schedule, visits).map((slot) => slot.time))
    : null;

  const bookedCount = rows.filter((row) => row.visit).length;
  const freeCount = rows.length - bookedCount;

  return (
    <Card>
      <CardHead
        badge={dayScreenStrings.slotsCardBadge}
        title={showLabel ? practitionerName : dayScreenStrings.slotsCardTitle}
        subtitle={
          <>
            <Ltr>{bookedCount}</Ltr> {dayScreenStrings.slotsCardSubtitleBookedSuffix}
            {" · "}
            <Ltr>{freeCount}</Ltr> {dayScreenStrings.slotsCardSubtitleFreeSuffix}
            {schedule?.slot_minutes != null && (
              <>
                {" · "}
                <Ltr>{schedule.slot_minutes}</Ltr> {dayScreenStrings.delayMinutesSuffix}
              </>
            )}
          </>
        }
        action={
          onOpenDaySheet && (
            <Button variant="onDark" size="sm" onClick={onOpenDaySheet}>
              {dayScreenStrings.daySheetButtonLabel}
            </Button>
          )
        }
      />
      {schedule === null && isClosedDate && <ClosedDayNote reason={closedReason} />}
      <ul>
        {rows.map((row) => {
          const { time, visit, isExtraAtTime, isOutsideHours } = row;
          const patient = visit ? patientsById.get(visit.patient_id) : undefined;
          const service = visit?.service_id ? servicesById.get(visit.service_id) : undefined;
          const advanceTarget = visit ? primaryAdvanceTarget(visit.status) : null;
          const invoiceId = visit ? invoiceIdByVisitId.get(visit.id) : undefined;
          const administrable = Boolean(visit && isMenuEligible(visit.status));
          const menuEligible = Boolean(visit && (administrable || invoiceId || patient));
          const showVisitFormPill =
            visit != null && (visit.status === VisitStatus.Arrived || visit.status === VisitStatus.InRoom || visit.status === VisitStatus.Completed);
          const openVisitForm = visit && onOpenVisitForm ? () => onOpenVisitForm(visit) : undefined;
          const isCompleted = visit != null && visit.status === VisitStatus.Completed;
          const isVisuallyEmpty = !visit || statusIsVisuallyEmpty(visit.status);

          return (
            <SlotRow
              key={visit ? visit.id : `${time}-empty`}
              time={time}
              visit={visit ?? undefined}
              patient={patient}
              service={service}
              isExtraAtTime={isExtraAtTime}
              isOutsideHours={isOutsideHours === true}
              actorLabel={visit ? actorLabelByVisitId.get(visit.id) : undefined}
              today={today}
              onPrimaryAction={
                advanceTarget && visit ? () => onAdvance(visit, advanceTarget) : isCompleted ? openVisitForm : undefined
              }
              disablePrimaryAction={visit ? advancingVisitIds.has(visit.id) : false}
              onOpenVisitForm={showVisitFormPill ? openVisitForm : undefined}
              showEmptyFormHint={isCompleted && visit ? !formDataVisitIds.has(visit.id) : false}
              response={visit ? responseByVisitId?.get(visit.id) : undefined}
              onPostponeMove={visit && menuEligible && administrable ? () => onRequestMove(visit) : undefined}
              onTapEmptySlot={
                onTapEmptySlot && isVisuallyEmpty && emptySlotTimes?.has(time)
                  ? () => onTapEmptySlot(time)
                  : undefined
              }
              menu={
                menuEligible && visit
                  ? {
                      isOpen: openMenuVisitId === visit.id,
                      onOpen: () => onOpenMenu(visit.id),
                      onClose: onCloseMenu,
                      onMove: administrable ? () => onRequestMove(visit) : undefined,
                      onCancel: administrable ? () => onRequestCancel(visit) : undefined,
                      onNoShow: administrable ? () => onMarkNoShow(visit) : undefined,
                      onInvoice: invoiceId ? () => onOpenInvoice(invoiceId) : undefined,
                      onSendMessage: patient && onSendMessage ? () => onSendMessage(visit) : undefined,
                      onOpenProfile: patient ? () => onOpenProfile(visit) : undefined,
                    }
                  : undefined
              }
            />
          );
        })}
      </ul>
      <CardFooter
        count={
          <>
            <Ltr>{rows.length}</Ltr> {dayScreenStrings.slotsFooterCountTotalSuffix}
            {" · "}
            <Ltr>{bookedCount}</Ltr> {dayScreenStrings.slotsFooterCountBookedSuffix}
            {" · "}
            <Ltr>{freeCount}</Ltr> {dayScreenStrings.slotsFooterCountFreeSuffix}
          </>
        }
      >
        {onOpenBooking && (
          <Button variant="primary" size="sm" onClick={onOpenBooking}>
            {dayScreenStrings.bookingRunButtonLabel}
          </Button>
        )}
        {onWalkIn && (
          <Button variant="secondary" size="sm" onClick={onWalkIn}>
            {dayScreenStrings.walkInButtonLabel}
          </Button>
        )}
      </CardFooter>
    </Card>
  );
}

// Mirrors SlotRow.tsx's own "visually empty" rule (statusVisual returns null
// only for rescheduled) without importing its full StatusVisual shape here —
// this component only needs the yes/no answer, not the styling it implies.
/**
 * The closed date's line above a list it still shows (its visits stay,
 * flagged outside working hours): "اليوم ده إجازة للدكتور", then the
 * closure's reason when it has one.
 */
function ClosedDayNote({ reason }: { reason: string | null }) {
  return (
    <p data-closed-day-note="" className="border-b border-rule bg-warning-wash px-4 py-2.5 text-[12.5px] font-semibold text-text">
      {dayScreenStrings.dayClosedByException}
      {reason && (
        <>
          {" — "}
          {dayScreenStrings.closureReasonPrefix} {reason}
        </>
      )}
    </p>
  );
}

function statusIsVisuallyEmpty(status: Visit["status"]): boolean {
  return status === VisitStatus.Rescheduled;
}

interface QueueColumnProps {
  /** The date is closed (a schedule exception): every still-active row is flagged outside working hours. */
  isClosedDate?: boolean;
  /** That closure's optional reason. */
  closedReason?: string | null;
  practitionerName: string;
  showLabel: boolean;
  visits: readonly Visit[];
  patientsById: ReadonlyMap<string, Patient>;
  servicesById: ReadonlyMap<string, Service>;
  invoiceIdByVisitId: ReadonlyMap<string, string>;
  /** What the live turn's rule needs beyond the day's visits: the waiting rows' expected times read it. */
  turnContext: TurnContext;
  actorLabelByVisitId: ReadonlyMap<string, string>;
  formDataVisitIds: ReadonlySet<string>;
  /** Each visit's latest answer to its confirmation link (P9). */
  responseByVisitId?: ReadonlyMap<string, VisitResponseKind>;
  /** Visit ids whose primary row button is in its post-tap cooldown — see advanceCooldown.ts. */
  advancingVisitIds: ReadonlySet<string>;
  onAdvance: (visit: Visit, toStatus: VisitStatus) => void;
  openMenuVisitId: string | null;
  onOpenMenu: (visitId: string) => void;
  onCloseMenu: () => void;
  onRequestCancel: (visit: Visit) => void;
  onMarkNoShow: (visit: Visit) => void;
  onOpenInvoice: (invoiceId: string) => void;
  /** The overflow menu's "ابعت رسالة", offered on any visit whose patient exists (SendMessageSheet). */
  onSendMessage?: (visit: Visit) => void;
  /** The overflow menu's "ملف المريض", offered on any visit whose patient exists (PatientProfileSheet). */
  onOpenProfile: (visit: Visit) => void;
  onSendToEnd: (visit: Visit) => void;
  /** Queue mode's reorder buttons on the waiting rows; undefined when the signed-in role may not reorder (domain/queueReorder.ts). */
  onMoveWaiting?: (visit: Visit, direction: "up" | "down") => void;
  onOpenVisitForm?: (visit: Visit) => void;
  onOpenBooking?: () => void;
  onWalkIn?: () => void;
  /** Today, for the elapsed in_room meta phrase's real-day gating — see elapsedLabel.ts. */
  today: ClinicDay;
}

const NO_TURN_HISTORY: TurnHistory = { median: null, count: 0 };

function QueueColumn({
  practitionerName,
  showLabel,
  visits,
  patientsById,
  servicesById,
  invoiceIdByVisitId,
  turnContext,
  actorLabelByVisitId,
  formDataVisitIds,
  responseByVisitId,
  advancingVisitIds,
  onAdvance,
  openMenuVisitId,
  onOpenMenu,
  onCloseMenu,
  onRequestCancel,
  onMarkNoShow,
  onOpenInvoice,
  onSendMessage,
  onOpenProfile,
  onSendToEnd,
  onMoveWaiting,
  onOpenVisitForm,
  onOpenBooking,
  onWalkIn,
  today,
  isClosedDate = false,
  closedReason = null,
}: QueueColumnProps) {
  const now = new Date();
  const sortedVisits = [...visits].sort((a, b) => a.position - b.position);
  const summary = computeQueueSummary(sortedVisits);
  const completedCount = sortedVisits.filter((visit) => visit.status === VisitStatus.Completed).length;
  const waitingIds = waitingVisits(sortedVisits).map((visit) => visit.id);

  return (
    <Card>
      <CardHead
        badge={dayScreenStrings.queueCardBadge}
        title={showLabel ? practitionerName : dayScreenStrings.queueCardTitle}
        subtitle={dayScreenStrings.queueCardSubtitle}
      />
      {isClosedDate && <ClosedDayNote reason={closedReason} />}
      <ul>
        {sortedVisits.map((visit) => {
          const patient = patientsById.get(visit.patient_id);
          const service = visit.service_id ? servicesById.get(visit.service_id) : undefined;
          const advanceTarget = primaryAdvanceTarget(visit.status);
          const invoiceId = invoiceIdByVisitId.get(visit.id);
          const isWaiting = isQueueWaiting(visit.status);
          const isNext = visit.id === summary.nextVisitId;
          const menuEligible = Boolean(isMenuEligible(visit.status) || invoiceId || isWaiting || patient);
          const showVisitFormPill = visit.status === VisitStatus.Arrived || visit.status === VisitStatus.InRoom || visit.status === VisitStatus.Completed;
          const openVisitForm = onOpenVisitForm ? () => onOpenVisitForm(visit) : undefined;
          const isCompleted = visit.status === VisitStatus.Completed;

          // Cancelled/no_show never reach the queue's own current/next/done
          // rule (visitActions.ts's isQueueWaiting excludes them), but a row
          // still exists for them — "done" (settled, nothing left to do) is
          // the closest of the four kinds, same reasoning as SlotRow.tsx's
          // own completed treatment.
          const isSettledButNotCompleted =
            visit.status === VisitStatus.Cancelled || visit.status === VisitStatus.NoShow;
          const kind: QueueRowKind =
            visit.status === VisitStatus.InRoom
              ? "current"
              : isCompleted || isSettledButNotCompleted
                ? "done"
                : isNext
                  ? "next"
                  : "waiting";

          // `.qwho .meta`'s state phrase ("خلصت 12:04", "وصل 12:28"), its verb
          // following the patient's gender — "{service} · {phrase}" is
          // QueueRow.tsx's own concern, this only ever builds the phrase half.
          let metaPhrase: ReactNode = null;
          if (visit.status === VisitStatus.Completed && visit.ended_at) {
            const finished =
              patient?.gender === "female" ? dayScreenStrings.queueFinishedMetaFemale : dayScreenStrings.queueFinishedMeta;
            metaPhrase = `${finished} ${clockTimeInCairo(visit.ended_at)}`;
          } else if (visit.status === VisitStatus.InRoom && visit.started_at) {
            metaPhrase = queueInRoomMeta(visit.started_at, today, now);
          } else if (visit.status === VisitStatus.Arrived && visit.arrived_at) {
            metaPhrase = `${arrivedWord(patient?.gender)} ${clockTimeInCairo(visit.arrived_at)}`;
          } else if (visit.status === VisitStatus.Booked || visit.status === VisitStatus.Confirmed) {
            metaPhrase = visitStatusLabel(visit.status);
          }

          let waitNode: ReactNode = null;
          if (isSettledButNotCompleted) {
            // The slots list's own Badge pill, in place of a bare bold word
            // — same statusVisual.ts tones/appearances SlotRow.tsx uses.
            const visual = statusVisual(visit.status);
            waitNode = visual ? (
              <Badge {...visual.badge} shape="pill">
                {visitStatusLabel(visit.status)}
              </Badge>
            ) : (
              <b>{visitStatusLabel(visit.status)}</b>
            );
          } else if (isCompleted && visit.started_at && visit.ended_at) {
            const minutes = Math.round(
              (new Date(visit.ended_at).getTime() - new Date(visit.started_at).getTime()) / 60_000,
            );
            waitNode = (
              <>
                {dayScreenStrings.queueWaitCompletedPrefix}
                <b>
                  <Ltr>{minutes}</Ltr>
                  {dayScreenStrings.minutesShortUnit}
                </b>
              </>
            );
          } else if (visit.status === VisitStatus.InRoom) {
            waitNode = (
              <>
                {dayScreenStrings.queueInRoomCellLabel}
                <b>{dayScreenStrings.queueWaitInRoomDash}</b>
              </>
            );
          } else if (isWaiting) {
            // `.qwait`: "متوقع" over the expected call time, the live turn's rule (the patient's page reads the same).
            const estimate = computeQueueRowEstimate(sortedVisits, visit.id, turnContext, now);
            if (estimate === null) {
              waitNode = dayScreenStrings.queueExpectedWaitUnknown;
            } else {
              waitNode = (
                <>
                  {dayScreenStrings.queueExpectedCallPrefix}
                  <b>
                    <Ltr>{estimate.from === estimate.to ? estimate.from : `${estimate.from}–${estimate.to}`}</Ltr>
                  </b>
                </>
              );
            }
          }

          return (
            <QueueRow
              key={visit.id}
              visit={visit}
              patient={patient}
              service={service}
              kind={kind}
              metaPhrase={metaPhrase}
              waitNode={waitNode}
              actorLabel={actorLabelByVisitId.get(visit.id)}
              onPrimaryAction={advanceTarget ? () => onAdvance(visit, advanceTarget) : isCompleted ? openVisitForm : undefined}
              disablePrimaryAction={advancingVisitIds.has(visit.id)}
              onOpenVisitForm={showVisitFormPill ? openVisitForm : undefined}
              showEmptyFormHint={isCompleted && !formDataVisitIds.has(visit.id)}
              response={responseByVisitId?.get(visit.id)}
              isOutsideHours={isClosedDate && ACTIVE_VISIT_STATUSES.has(visit.status)}
              reorder={
                onMoveWaiting && waitingIds.includes(visit.id)
                  ? {
                      onMoveUp: waitingIds.indexOf(visit.id) > 0 ? () => onMoveWaiting(visit, "up") : undefined,
                      onMoveDown:
                        waitingIds.indexOf(visit.id) < waitingIds.length - 1 ? () => onMoveWaiting(visit, "down") : undefined,
                    }
                  : undefined
              }
              menu={
                menuEligible
                  ? {
                      isOpen: openMenuVisitId === visit.id,
                      onOpen: () => onOpenMenu(visit.id),
                      onClose: onCloseMenu,
                      onSendToEnd: isWaiting ? () => onSendToEnd(visit) : undefined,
                      onCancel: isMenuEligible(visit.status) ? () => onRequestCancel(visit) : undefined,
                      onNoShow: isMenuEligible(visit.status) ? () => onMarkNoShow(visit) : undefined,
                      onInvoice: invoiceId ? () => onOpenInvoice(invoiceId) : undefined,
                      onSendMessage: patient && onSendMessage ? () => onSendMessage(visit) : undefined,
                      onOpenProfile: patient ? () => onOpenProfile(visit) : undefined,
                    }
                  : undefined
              }
            />
          );
        })}
      </ul>
      <CardFooter
        count={
          <>
            <Ltr>{sortedVisits.length}</Ltr> {dayScreenStrings.queueFooterCountInQueueSuffix}
            {" · "}
            <Ltr>{completedCount}</Ltr> {dayScreenStrings.queueFooterCountCompletedSuffix}
          </>
        }
      >
        {onOpenBooking && (
          <Button variant="primary" size="sm" onClick={onOpenBooking}>
            {dayScreenStrings.addToQueueButtonLabel}
          </Button>
        )}
        {onWalkIn && (
          <Button variant="secondary" size="sm" onClick={onWalkIn}>
            {dayScreenStrings.walkInButtonLabel}
          </Button>
        )}
      </CardFooter>
    </Card>
  );
}
