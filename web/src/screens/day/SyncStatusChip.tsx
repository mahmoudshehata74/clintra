import { useEffect, useState } from "react";
import { createPortal } from "react-dom";
import { useGuardedActingMembership } from "../../auth/useActingMembership";
import { attemptSave } from "../../components/ui/attemptSave";
import SaveFailedLine from "../../components/ui/SaveFailedLine";
import { db, type ClintraDatabase } from "../../db/database";
import { markVisitCompleted } from "../../db/visitAttendance";
import { CLINICAL_ENTITIES, readsClinicalText } from "../../domain/clinicalAccess";
import { useLiveQuery } from "../../db/useLiveQuery";
import { DISPLACED_BY_SERVER_REASON, SERVER_UNIQUE_CONFLICT_REASON, type DisplacedPayload } from "../../sync/pullCollisions";
import { isRefusedGroupReview } from "../../sync/syncGroups";
import { acknowledgeReview, discardMine, getReviewComparison, keepMine, type ReviewComparison } from "../../sync/reviewActions";
import { isUploadReview, UPLOAD_REVIEW_PREFIX } from "../../sync/attachmentUploader";
import {
  describeDisplacedContent,
  describeLostBooking,
  refusedSessionBooking,
  describeReviewFieldDiffs,
  describeSupersededReviews,
  describeSyncReview,
  lostCorrectionOf,
  SLOT_TAKEN_REASON,
  type LostCorrection,
} from "../../sync/reviewSummary";
import { useConnectionStatus } from "../../sync/useOnlineStatus";
import type { SyncReview } from "../../db/types";
import { useVisitAdvance } from "../doctor/useVisitAdvance";
import { visitCorrectionStrings, visitWorkspaceStrings } from "../visit/strings";
import Sheet from "./Sheet";
import { dayScreenStrings } from "./strings";
import VisitFormSheet from "./VisitFormSheet";

type ChipState = "online" | "local" | "server_unreachable" | "needs_review";

// Restyled for the dark app bar it now lives in (AppShell.tsx) — a soft
// `.app-btn`-sized chip whose border/fill tint carries the meaning (green for
// "everything is fine", danger for "needs attention", plain on-dark otherwise)
// while the text itself stays on-dark for contrast against the ink gradient.
const CHIP_BASE = "rounded-control border px-[11px] py-[5px] text-[11.5px] font-medium text-on-dark";
function chipClassName(state: ChipState): string {
  if (state === "needs_review") {
    return `${CHIP_BASE} border-danger-line bg-[color-mix(in_srgb,var(--color-danger)_26%,transparent)]`;
  }
  if (state === "online") {
    return `${CHIP_BASE} border-green-line bg-[color-mix(in_srgb,var(--color-green)_20%,transparent)]`;
  }
  return `${CHIP_BASE} border-glass/[0.14] bg-glass/[0.08]`;
}

interface ReviewRow {
  review: SyncReview;
  comparison: ReviewComparison;
  /** What a displaced_by_server row held (reviewSummary.ts's describeDisplacedContent); null for every other row. */
  displacedContent: string | null;
  /** The reviews a displacement closed and folded in (describeSupersededReviews); null for every other row. */
  supersededSummary: string | null;
  /** Which booking a slot conflict is about (describeLostBooking); null for every other row. */
  lostBooking: string | null;
  /** A refused correction or late form write: its visit and lost text (lostCorrectionOf); null for every other row. */
  lostCorrection: LostCorrection | null;
}

/** The patient behind a displaced visit or a lost booking, so its summary can name them; null for any other row. */
function displacedPatientId(review: SyncReview): string | null {
  const session = refusedSessionBooking(review);
  if (session) {
    return (session.visit.patient_id as string | undefined) ?? null;
  }
  if (review.entity !== "visits" || review.payload === null) {
    return null;
  }
  if (review.reason === DISPLACED_BY_SERVER_REASON) {
    return ((review.payload as DisplacedPayload).row.patient_id as string | undefined) ?? null;
  }
  return review.reason === SLOT_TAKEN_REASON ? (((review.payload as Record<string, unknown>).patient_id as string | undefined) ?? null) : null;
}

/** Asks the chip to open its review list from elsewhere (the morning summary's "راجعها"). */
export const OPEN_SYNC_REVIEW_EVENT = "clintra:open-sync-review";

/**
 * The day header's sync indicator: "متصل" while the network is up and
 * nothing needs attention, "شغّال محلي" once the network interface drops
 * (the app keeps working, purely locally), "السيرفر مش راد" when the
 * interface is up but the transport itself keeps failing outright
 * (docs/sync-plan.md's Q10 — sync/engine.ts's consecutive-transport-failure
 * counter, not an ordinary per-op rejection), and — regardless of any of
 * those — "فيه حاجة محتاجة مراجعة" the moment sync_review has any open row,
 * since a standing conflict matters more than plain connectivity. Tapping
 * the chip only opens something in that last state.
 *
 * Two kinds of row offer no choice between versions (sync/pullCollisions.ts):
 * a row the server's version displaced shows what it held and only "تمام",
 * and a server_unique_conflict shows its reference code (in its description)
 * and nothing to press — it needs support. A displacement also lists the
 * payments it removed (in its description) and the reviews it closed for
 * the same rows; a create conflict whose local row is already gone offers
 * only "تمام", never keep/discard (sync/reviewActions.ts's REVIEW_ROW_GONE).
 * A refused queue reorder (sync/syncGroups.ts) is already put back and the
 * other device's order already kept, so it offers only "تمام" too.
 */
export default function SyncStatusChip() {
  const connection = useConnectionStatus();
  const [isListOpen, setIsListOpen] = useState(false);
  useEffect(() => {
    const openList = () => setIsListOpen(true);
    window.addEventListener(OPEN_SYNC_REVIEW_EVENT, openList);
    return () => window.removeEventListener(OPEN_SYNC_REVIEW_EVENT, openList);
  }, []);
  const [openVisitId, setOpenVisitId] = useState<string | null>(null);
  const access = useIdentityAccess();
  const actingMembership = useGuardedActingMembership();
  const clinical = access.allows("clinical.view", readsClinicalText(actingMembership));
  const { advance, isCoolingDown, advanceError } = useVisitAdvance();

  const reviewRows =
    useLiveQuery<ReviewRow[]>(async () => {
      const allReviews = await db.sync_review.toArray();
      const openReviews = allReviews.filter((review) => review.needs_review);
      return Promise.all(
        openReviews.map(async (review) => {
          const patientId = displacedPatientId(review);
          const patient = patientId === null ? undefined : await db.patients.get(patientId);
          const patientNames = new Map(patient ? [[patient.id, patient.full_name]] : []);
          return {
            review,
            comparison: await getReviewComparison(db, review),
            displacedContent: describeDisplacedContent(review, patientNames),
            supersededSummary: describeSupersededReviews(review),
            lostBooking: describeLostBooking(review, patientNames),
            lostCorrection: lostCorrectionOf(review),
          };
        }),
      );
    }, []) ?? [];

  const state: ChipState =
    reviewRows.length > 0 ? "needs_review" : connection === "offline" ? "local" : connection;
  const label = {
    needs_review: dayScreenStrings.syncNeedsReview,
    local: dayScreenStrings.syncLocal,
    server_unreachable: dayScreenStrings.syncServerUnreachable,
    online: dayScreenStrings.syncOnline,
  }[state];

  // Gated on reviewRows.length too, not just isListOpen: if the last open
  // review resolves while the list is up, it disappears on its own rather
  // than leaving an empty sheet open.
  const showList = isListOpen && reviewRows.length > 0;

  // The review row whose last action failed: it stays open, with the shared line under it.
  const [failedReviewId, setFailedReviewId] = useState<string | null>(null);

  async function resolve(reviewId: string, action: (db: ClintraDatabase, reviewId: string) => Promise<void>) {
    const saved = await attemptSave(() => action(db, reviewId));
    setFailedReviewId(saved ? null : reviewId);
  }

  return (
    <>
      <button
        type="button"
        onClick={() => {
          if (state === "needs_review") {
            setIsListOpen(true);
          }
        }}
        className={chipClassName(state)}
      >
        {label}
      </button>

      {showList && (
        <Sheet onDismiss={() => setIsListOpen(false)}>
          <p className="p-3 pb-1 text-sm font-medium">{dayScreenStrings.syncReviewListTitle}</p>
          <div className="flex flex-col overflow-y-auto">
            {reviewRows.map(({ review, comparison, displacedContent, supersededSummary, lostBooking, lostCorrection }) => (
              <div key={review.id} className="flex flex-col gap-2 border-t border-rule p-3">
                <p className="text-sm">{describeSyncReview(review)}</p>
                {lostBooking && <p className="rounded-control bg-field p-2 text-xs">{lostBooking}</p>}

                {access.enforced && !clinical && (lostCorrection || CLINICAL_ENTITIES.includes(review.entity)) ? (
                  <div className="flex shrink-0 gap-2">
                    <button type="button" onClick={() => void resolve(review.id, acknowledgeReview)} className="rounded-control border border-rule px-2 py-1 text-sm">
                      {dayScreenStrings.syncReviewAcknowledgeAction}
                    </button>
                  </div>
                ) : lostCorrection ? (
                  // Already settled (sync/correctionReview.ts, sync/syncGroups.ts):
                  // the server's version stays; nothing is merged.
                  <>
                    {clinical && <LostCorrectionText lost={lostCorrection} />}
                    <div className="flex shrink-0 gap-2">
                      <button
                        type="button"
                        onClick={() => setOpenVisitId(lostCorrection.visitId)}
                        className="rounded-control border border-rule px-2 py-1 text-sm"
                      >
                        {dayScreenStrings.syncReviewOpenVisit}
                      </button>
                      <button
                        type="button"
                        onClick={() => void resolve(review.id, acknowledgeReview)}
                        className="rounded-control border border-rule px-2 py-1 text-sm"
                      >
                        {dayScreenStrings.syncReviewAcknowledgeAction}
                      </button>
                    </div>
                  </>
                ) : isUploadReview(review) ? (
                  <RefusedUploadActions
                    blobId={review.op_id.slice(UPLOAD_REVIEW_PREFIX.length)}
                    // The content is clinical: who reads clinical text, or who added it, opens it; others close the line only.
                    canOpen={clinical || (review.payload as { created_by?: string } | null)?.created_by === actingMembership?.id}
                    onDone={() => void resolve(review.id, acknowledgeReview)}
                  />
                ) : isRefusedGroupReview(review) ? (
                  <div className="flex shrink-0 gap-2">
                    <button
                      type="button"
                      onClick={() => void resolve(review.id, acknowledgeReview)}
                      className="rounded-control border border-rule px-2 py-1 text-sm"
                    >
                      {dayScreenStrings.syncReviewAcknowledgeAction}
                    </button>
                  </div>
                ) : review.reason === DISPLACED_BY_SERVER_REASON ? (
                  <>
                    {displacedContent && (
                      <p className="rounded-control bg-field p-2 text-xs">{displacedContent}</p>
                    )}
                    {supersededSummary && <p className="text-xs text-muted">{supersededSummary}</p>}
                    <div className="flex shrink-0 gap-2">
                      <button
                        type="button"
                        onClick={() => void resolve(review.id, acknowledgeReview)}
                        className="rounded-control border border-rule px-2 py-1 text-sm"
                      >
                        {dayScreenStrings.syncReviewAcknowledgeAction}
                      </button>
                    </div>
                  </>
                ) : review.reason === SERVER_UNIQUE_CONFLICT_REASON ? null : comparison.rowGone ? (
                  <>
                    <p className="text-xs text-muted">{dayScreenStrings.syncReviewRowGone}</p>
                    <div className="flex shrink-0 gap-2">
                      <button
                        type="button"
                        onClick={() => void resolve(review.id, acknowledgeReview)}
                        className="rounded-control border border-rule px-2 py-1 text-sm"
                      >
                        {dayScreenStrings.syncReviewAcknowledgeAction}
                      </button>
                    </div>
                  </>
                ) : comparison.ready ? (
                  <>
                    <ReviewComparisonTable comparison={comparison} />
                    <div className="flex shrink-0 gap-2">
                      <button
                        type="button"
                        onClick={() => void resolve(review.id, keepMine)}
                        className="rounded-control border border-rule px-2 py-1 text-sm"
                      >
                        {dayScreenStrings.syncReviewKeepAction}
                      </button>
                      <button
                        type="button"
                        onClick={() => void resolve(review.id, discardMine)}
                        className="rounded-control border border-rule px-2 py-1 text-sm"
                      >
                        {dayScreenStrings.syncReviewRemoveAction}
                      </button>
                    </div>
                  </>
                ) : (
                  <p className="text-xs text-muted">{dayScreenStrings.syncReviewWaitingForServer}</p>
                )}
                {failedReviewId === review.id && <SaveFailedLine />}
              </div>
            ))}
          </div>
        </Sheet>
      )}

      {openVisitId &&
        createPortal(
          <VisitFormSheet
            visitId={openVisitId}
            onDismiss={() => setOpenVisitId(null)}
            completion={{
              onComplete: (visit) => void advance(visit, (visitId) => markVisitCompleted(db, visitId)),
              isCoolingDown,
              error: advanceError,
            }}
          />,
          document.body,
        )}
    </>
  );
}

/** What a refused correction held: the two fields' text and its reason, as typed. */
function LostCorrectionText({ lost }: { lost: LostCorrection }) {
  return (
    <div className="rounded-control bg-field p-2 text-xs">
      <p className="font-semibold">{dayScreenStrings.syncReviewLostTextLabel}</p>
      <p>
        {visitCorrectionStrings.fieldComplaint}: {lost.complaint || visitCorrectionStrings.emptyValue}
      </p>
      {lost.exam && (
        <p>
          {visitWorkspaceStrings.examLabel}: {lost.exam}
        </p>
      )}
      {lost.investigations && (
        <p>
          {visitWorkspaceStrings.investigationsLabel}: {lost.investigations}
        </p>
      )}
      <p>
        {visitCorrectionStrings.fieldDiagnosis}: {lost.diagnosis || visitCorrectionStrings.emptyValue}
      </p>
      {lost.reason && (
        <p>
          {visitCorrectionStrings.reasonPrefix} {lost.reason}
        </p>
      )}
    </div>
  );
}

/**
 * Both versions, side by side, before either action is offered — never
 * rendered until getReviewComparison reports ready (docs/sync-plan.md's
 * Q6: a blind choice is worse than no choice). A create conflict (Q7) has
 * no server row under this entity_id at all, so this shows that
 * explicitly rather than an empty diff.
 */
function ReviewComparisonTable({ comparison }: { comparison: ReviewComparison }) {
  if (comparison.server === null) {
    return <p className="rounded-control bg-field p-2 text-xs text-muted">{dayScreenStrings.syncReviewNoServerRow}</p>;
  }

  const diffs = describeReviewFieldDiffs(comparison.mine, comparison.server);
  if (diffs.length === 0) {
    return null;
  }

  return (
    <table className="w-full text-xs">
      <thead>
        <tr className="text-muted">
          <th className="text-start font-normal" />
          <th className="text-start font-normal">{dayScreenStrings.syncReviewMineLabel}</th>
          <th className="text-start font-normal">{dayScreenStrings.syncReviewServerLabel}</th>
        </tr>
      </thead>
      <tbody>
        {diffs.map((diff) => (
          <tr key={diff.field}>
            <td className="pe-2 text-muted">{diff.field}</td>
            <td className="pe-2">{diff.mine}</td>
            <td>{diff.server}</td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}
import { useIdentityAccess } from "../../auth/permissions";

/**
 * An attachment the server would not take: its file is still on this device
 * (sync/attachmentUploader.ts keeps it, refused, never dropped) — "افتح الملف"
 * saves a copy, "تمام" closes the line and keeps the file.
 */
function RefusedUploadActions({ blobId, canOpen, onDone }: { blobId: string; canOpen: boolean; onDone: () => void }) {
  const blob = useLiveQuery(() => db.attachment_blobs.get(blobId), [blobId]);

  function save() {
    if (!blob) return;
    const url = URL.createObjectURL(blob.blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = blobId;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  return (
    <div className="flex shrink-0 gap-2">
      {blob && canOpen && (
        <button type="button" onClick={save} className="rounded-control border border-rule px-2 py-1 text-sm">
          {dayScreenStrings.syncReviewOpenFile}
        </button>
      )}
      <button type="button" onClick={onDone} className="rounded-control border border-rule px-2 py-1 text-sm">
        {dayScreenStrings.syncReviewAcknowledgeAction}
      </button>
    </div>
  );
}
