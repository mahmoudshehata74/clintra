import type { VisitResponseKind } from "../../db/types";
import type { ReactNode } from "react";
import { isSupportMode } from "../../auth/supportMode";
import Badge from "../../components/ui/Badge";
import Ltr from "../../components/Ltr";
import Button from "../../components/ui/Button";
import type { Patient, Service, Visit } from "../../db/types";
import { dayScreenStrings } from "./strings";
import VisitMenu, { type VisitMenuActions } from "./VisitMenu";

export type QueueRowKind = "current" | "next" | "done" | "waiting";

interface QueueRowProps {
  visit: Visit;
  patient?: Patient;
  service?: Service;
  kind: QueueRowKind;
  /** The `.qwho .meta` state phrase, composed by the caller (QueueColumn) — "خلص HH:MM", "دخل من …", "وصل HH:MM", or the plain booked/confirmed status text. Combined with `service` into one "{service} · {phrase}" line. */
  metaPhrase?: ReactNode;
  /** The `.qwait` column's content — composed by the caller (QueueColumn), since it varies by kind: a duration, a plain dash, the existing expected-wait label, or (cancelled/no_show) the slots list's own Badge pill. */
  waitNode: ReactNode;
  onPrimaryAction?: () => void;
  /** True while this visit is in its post-tap cooldown — see advanceCooldown.ts. */
  disablePrimaryAction?: boolean;
  menu?: VisitMenuActions;
  /** Resolved "recorded by" label for the visit's created_by membership — see actorLabel.ts. */
  actorLabel?: string;
  /** Present only when this row's visit is in_room or completed — opens the visit form sheet (see VisitFormSheet.tsx). */
  onOpenVisitForm?: () => void;
  /** True for a completed visit with no visit_form_data row at all — a passive note, never a warning. */
  showEmptyFormHint?: boolean;
  /**
   * A waiting row's two reorder buttons (domain/queueReorder.ts), shown when
   * present: each moves the visit one place among the waiting visits, and is
   * disabled where there is no place to move to (left undefined).
   */
  reorder?: { onMoveUp?: () => void; onMoveDown?: () => void };
  /** A still-active visit on a date the doctor closed (domain/scheduleExceptions.ts): kept, flagged. */
  isOutsideHours?: boolean;
  /** The visit's latest answer to its confirmation link (P9). */
  response?: VisitResponseKind;
}

/** A chevron pointing up (`up`) or down; decorative — its button carries the name. */
function Chevron({ direction }: { direction: "up" | "down" }) {
  return (
    <svg aria-hidden="true" viewBox="0 0 16 16" className="h-3.5 w-3.5" fill="none" stroke="currentColor" strokeWidth="2">
      <path d={direction === "up" ? "M4 10l4-4 4 4" : "M4 6l4 4 4-4"} strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

// The row's tappable part: the whole first line below `sm`, the space the
// actions leave from `sm` up. min-w-0 lets the patient column shrink, so a
// long name truncates instead of pushing the actions out of the row.
const ROW_MAIN = "flex min-w-0 grow basis-full items-center gap-3.5 text-start sm:basis-0";

const QNUM_LOOK: Record<QueueRowKind, string> = {
  current:
    "border-transparent bg-[linear-gradient(135deg,var(--color-copper)_0%,var(--color-copper-2)_100%)] text-on-copper shadow-[0_3px_10px_color-mix(in_srgb,var(--color-copper)_40%,transparent)]",
  next: "border-green-line bg-green-wash text-green",
  done: "border-rule bg-field text-muted",
  waiting: "border-rule bg-field text-muted",
};

/**
 * One row of the queue list (prototype `.qrow`, #s3): position | patient |
 * wait column, with the position badge (`.qnum`) coloured by whether this
 * visit is the one being seen now, next in line, already done, or still
 * waiting. Everything a row can do today — advance, the overflow menu, the
 * visit-form pill — still works exactly as before this task.
 *
 * Below `sm` a row with actions takes two lines: position, patient and wait
 * column on the first (the patient gets all the width left), the actions on
 * the second, at the end, under the patient column. From `sm` up they share
 * the one line, as before.
 */
export default function QueueRow({
  visit,
  patient,
  service,
  kind,
  metaPhrase,
  waitNode,
  onPrimaryAction,
  disablePrimaryAction = false,
  menu,
  actorLabel,
  onOpenVisitForm,
  showEmptyFormHint = false,
  reorder,
  isOutsideHours = false,
  response,
}: QueueRowProps) {
  const isTappable = !isSupportMode() && Boolean(onPrimaryAction);
  const hasActions = Boolean(onOpenVisitForm || reorder || menu);

  const rowContent = (
    <>
      <span
        className={`flex h-[38px] w-[38px] flex-none items-center justify-center rounded-control border-[1.5px] text-[15px] font-bold leading-none tracking-[-0.02em] tabular-nums ${QNUM_LOOK[kind]}`}
      >
        <Ltr>{visit.position}</Ltr>
      </span>
      <span className="flex min-w-0 flex-1 flex-col">
        <span className={`truncate text-sm font-semibold ${kind === "done" ? "text-muted" : "text-text"}`}>
          {patient?.full_name}
        </span>
        {/* Outside the truncated name: an absolute box escapes a clip whose
            box is not its containing block, and would widen the page. */}
        {kind === "next" && <span className="sr-only">{dayScreenStrings.queueNextBadge}</span>}
        {(service || metaPhrase) && (
          <span className="mt-px truncate text-[11.5px] text-muted">
            {service?.name}
            {service && metaPhrase && " · "}
            {metaPhrase}
          </span>
        )}
        {actorLabel && <span className="mt-0.5 truncate text-[10px] text-muted">{dayScreenStrings.recordedByPrefix} {actorLabel}</span>}
        {showEmptyFormHint && <span className="truncate text-[10px] text-muted">{dayScreenStrings.visitFormEmptyHint}</span>}
        {isOutsideHours && (
          <span className="mt-0.5">
            <Badge appearance="soft" tone="warning">
              {dayScreenStrings.outsideHoursRowBadge}
            </Badge>
          </span>
        )}
        {response && (
          <span className="mt-0.5">
            <Badge appearance="soft" tone={response === "postpone" ? "copper" : "green"}>
              {response === "coming"
                ? dayScreenStrings.responseComingBadge
                : response === "on_way"
                  ? dayScreenStrings.responseOnWayBadge
                  : dayScreenStrings.responsePostponeBadge}
            </Badge>
          </span>
        )}
      </span>
      <span className={`flex flex-none flex-col items-end gap-0.5 text-end text-[11px] tabular-nums text-muted [&>b]:text-[13.5px] [&>b]:font-bold [&>b]:tracking-[-0.01em] [&>b]:text-text ${kind === "current" ? "[&>b]:text-copper-ink" : ""}`}>
        {waitNode}
      </span>
    </>
  );

  return (
    <li
      data-visit-row-id={visit.id}
      // A plain, non-visual hook (same precedent as SlotRow.tsx's own
      // data-slot-time): the redesigned row no longer shows a status word for
      // every state (booked and arrived now read identically — see
      // queueSummary.ts and this file's own doc comment), so e2e specs
      // asserting a specific transition need a way to read the real status.
      data-visit-status={visit.status}
      // Another non-visual hook, for the same reason: the prototype's own
      // `.qrow.next` carries no text badge at all (only the qnum's colour
      // changes), so "is this the next-in-line row" is otherwise unreadable
      // from the rendered page.
      data-queue-row-kind={kind}
      className="flex flex-wrap items-center gap-x-3.5 gap-y-2 border-b border-hair px-[18px] py-[13px] last:border-b-0"
    >
      {isTappable ? (
        <button
          type="button"
          onClick={onPrimaryAction}
          disabled={disablePrimaryAction}
          className={ROW_MAIN}
        >
          {rowContent}
        </button>
      ) : (
        <div className={ROW_MAIN}>{rowContent}</div>
      )}
      {hasActions && (
        // The 52px start inset is the position badge (38px) and its gap.
        <div className="flex basis-full items-center justify-end gap-3.5 ps-[52px] sm:flex-none sm:ps-0">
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
          {reorder && (
            <span className="flex shrink-0 gap-1">
              <Button
                variant="secondary"
                size="sm"
                aria-label={dayScreenStrings.queueMoveUpLabel(patient?.full_name ?? "")}
                disabled={!reorder.onMoveUp}
                onClick={reorder.onMoveUp}
              >
                <Chevron direction="up" />
              </Button>
              <Button
                variant="secondary"
                size="sm"
                aria-label={dayScreenStrings.queueMoveDownLabel(patient?.full_name ?? "")}
                disabled={!reorder.onMoveDown}
                onClick={reorder.onMoveDown}
              >
                <Chevron direction="down" />
              </Button>
            </span>
          )}
          {menu && <VisitMenu actions={menu} />}
        </div>
      )}
    </li>
  );
}
