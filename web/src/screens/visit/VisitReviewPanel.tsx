import { useState } from "react";
import Ltr from "../../components/Ltr";
import Button from "../../components/ui/Button";
import { saveReviewConsent } from "../../db/clinicalProfiles";
import { db } from "../../db/database";
import { useLiveQuery } from "../../db/useLiveQuery";
import { findGeneralFormDefinition, findVisitFormData, readVisitFormValues, saveVisitFormField } from "../../db/visitForm";
import type { Visit } from "../../db/types";
import { appendDiagnosis, reviewPanelState, reviewStrings as S, suggestionMarks, type ReviewPanelState } from "../../visitReview/reviewModel";
import { demoScenarioActive, type ReviewResult, type VisitReview } from "../../visitReview/reviewTransport";
import { useVisitReview } from "../../visitReview/useVisitReview";

interface VisitReviewPanelProps {
  visit: Pick<Visit, "id" | "patient_id" | "practitioner_id" | "status">;
  /** The acting member's id when they are this visit's practitioner (and read clinical text); null otherwise. */
  practitionerMemberId: string | null;
  readsClinical: boolean;
  visitOpen: boolean;
  /** What the form holds now: the button is live once both are written. */
  complaint: string;
  diagnosis: string;
  /** The form's saves still in flight: "أضف للتشخيص" waits for them, so it appends to what was typed. */
  pendingSaves: Set<Promise<boolean>>;
}

/**
 * `.visit-aside` (screens 23 and 30): the doctor may ask for a second look
 * at the visit. It never writes into the visit by itself — "أضف للتشخيص"
 * appends the name to the diagnosis through the normal form write on the
 * doctor's tap — and every failure leaves the form, the prescription and
 * "إنهاء الزيارة" working. Nothing shows while the clinic's mode is off.
 */
export default function VisitReviewPanel({ visit, practitionerMemberId, readsClinical, visitOpen, complaint, diagnosis, pendingSaves }: VisitReviewPanelProps) {
  const enabled = readsClinical && (practitionerMemberId !== null || !visitOpen);
  const handle = useVisitReview(visit.id, practitionerMemberId, enabled, visitOpen);
  const consent = useLiveQuery(async () => (await db.patient_clinical_profiles.where("patient_id").equals(visit.patient_id).first())?.review_consent ?? null,
    [visit.patient_id]);
  const [consentError, setConsentError] = useState(false);
  if (!enabled) {
    return null;
  }
  const state = reviewPanelState({
    settings: handle.settings,
    isVisitPractitioner: practitionerMemberId !== null,
    readsClinical,
    visitOpen,
    consent: consent ?? null,
    formReady: complaint.trim() !== "" && diagnosis.trim() !== "",
    review: handle.review,
    requestError: handle.requestError,
    changedLocally: handle.changedLocally,
    timedOut: handle.timedOut,
  });
  // The demo shows the panel on its one invented visit: the patient who agreed (db/demoPhaseTwo.ts).
  if (state.kind === "hidden" || (handle.transport?.demo && consent !== "yes" && handle.review === null && !demoScenarioActive())) {
    return null;
  }

  async function recordConsent(answer: "yes" | "no") {
    setConsentError(false);
    try {
      await saveReviewConsent(db, visit.patient_id, answer);
    } catch {
      setConsentError(true);
      return;
    }
    if (answer === "yes") {
      await handle.request();
    }
  }

  async function addToDiagnosis(index: number, name: string) {
    // The diagnosis field's own save (its blur, from this very tap) lands first; the name is appended to what it stored.
    await Promise.all(pendingSaves);
    const stored = readVisitFormValues(await findVisitFormData(db, visit.id, (await findGeneralFormDefinition(db)).id)).diagnosis ?? "";
    await saveVisitFormField(db, visit.id, "diagnosis", appendDiagnosis(stored, name));
    await handle.mark(index, "added");
  }

  return (
    // `.visit-aside`: the copper wash, its `.ai-h` heading.
    <aside
      aria-label={S.title}
      data-review-panel={state.kind}
      className="rounded-card border border-rule bg-[linear-gradient(180deg,color-mix(in_srgb,var(--color-copper)_6%,var(--color-paper-2))_0%,var(--color-paper-2)_100%)] p-4"
    >
      <div className="mb-3 flex items-center gap-2 border-b border-dashed border-copper-line pb-2.5">
        <span aria-hidden="true" className="flex h-[26px] w-[26px] flex-none items-center justify-center rounded-control bg-[linear-gradient(135deg,var(--color-copper)_0%,var(--color-copper-2)_100%)] text-xs font-bold text-on-copper">
          ✦
        </span>
        <div>
          <h2 className="text-xs font-bold tracking-[-0.005em] text-text">{S.title}</h2>
          <p className="mt-px text-[10px] text-muted">{S.subtitle}</p>
        </div>
      </div>
      {handle.transport?.demo && (
        <div className="mb-2">
          <span className="inline-block rounded-chip bg-copper-wash px-2 py-0.5 text-[10.5px] font-bold text-copper-ink">{S.demoTag}</span>
          <p className="mt-1 text-[11px] text-muted">{S.demoNote}</p>
        </div>
      )}
      <PanelBody state={state} handle={handle} onConsent={recordConsent} onAdd={addToDiagnosis} />
      {consentError && <p role="alert" className="mt-2 text-[11.5px] font-semibold text-danger">{S.failed}</p>}
    </aside>
  );
}

function PanelBody({ state, handle, onConsent, onAdd }: {
  state: Exclude<ReviewPanelState, { kind: "hidden" }>;
  handle: ReturnType<typeof useVisitReview>;
  onConsent: (answer: "yes" | "no") => Promise<void>;
  onAdd: (index: number, name: string) => Promise<void>;
}) {
  switch (state.kind) {
    case "not_ready":
      return <><GoButton disabled>{S.go}</GoButton><Note>{S.notReady}</Note></>;
    case "ready":
      return (
        <>
          <GoButton disabled={handle.busy} onClick={() => void handle.request()}>{S.go}</GoButton>
          {state.remaining !== null && <Note>{S.remaining(state.remaining)}</Note>}
        </>
      );
    case "consent":
      return (
        <>
          <p className="mb-2 text-[12.5px] text-text">{S.consentAsk}</p>
          <GoButton disabled={handle.busy} onClick={() => void onConsent("yes")}>{S.consentYes}</GoButton>
          <Button variant="plain" size="sm" className="mt-1.5 min-h-11 w-full" onClick={() => void onConsent("no")}>{S.consentNo}</Button>
        </>
      );
    case "consent_refused":
      return (
        <>
          <Box>{S.consentRefused}</Box>
          <Button variant="plain" size="sm" className="mt-2 min-h-11" onClick={() => void onConsent("yes")}>{S.changeMind}</Button>
        </>
      );
    case "running":
      return (
        <div role="status" aria-live="polite">
          <div aria-hidden="true" className="mb-1.5 h-2.5 animate-pulse rounded-chip bg-field" />
          <div aria-hidden="true" className="mb-1.5 h-2.5 w-4/5 animate-pulse rounded-chip bg-field" />
          <div aria-hidden="true" className="mb-1.5 h-2.5 w-3/5 animate-pulse rounded-chip bg-field" />
          <Note>{S.running}</Note>
          <Button variant="plain" size="sm" className="min-h-11" onClick={() => void handle.cancel()}>{S.cancel}</Button>
        </div>
      );
    case "result":
      return state.changed ? (
        <>
          <Box warning>{S.changed}</Box>
          <GoButton className="mt-2" disabled={handle.busy} onClick={() => void handle.request()}>{S.again}</GoButton>
        </>
      ) : (
        <ResultView review={state.review} result={state.result} readOnly={state.readOnly} onAdd={onAdd} onDismiss={(index) => void handle.mark(index, "dismissed")}
          onAgain={() => void handle.request()} busy={handle.busy} />
      );
    case "silent_waiting":
      return <Note>{S.silentWaiting}</Note>;
    case "silent_done":
      return (
        <>
          {state.result.suggestions.map((suggestion, index) => (
            <div key={index} className="mb-2 rounded-card border border-copper-line bg-card px-3 py-2.5">
              <span className="text-[13px] font-bold text-copper-ink">{suggestion.diagnosis}</span>
            </div>
          ))}
          <Section>{S.judgement}</Section>
          <div className="flex flex-wrap gap-1.5" role="group" aria-label={S.judgement}>
            {(["useful", "neutral", "wrong"] as const).map((kind) => (
              <button
                key={kind}
                type="button"
                aria-pressed={state.judgement === kind}
                disabled={!state.canJudge}
                onClick={() => void handle.mark(null, kind)}
                className="min-h-11 cursor-pointer appearance-none rounded-control border-[1.5px] border-rule bg-card px-3 font-[inherit] text-[12px] font-semibold text-muted aria-pressed:border-green aria-pressed:bg-green-wash aria-pressed:text-green disabled:cursor-default"
              >
                {S.judgements[kind]}
              </button>
            ))}
          </div>
        </>
      );
    case "failed":
      return <><Box>{S.failed}</Box><Button variant="plain" size="sm" className="mt-2 min-h-11" onClick={handle.retry}>{S.tryAgain}</Button></>;
    case "timed_out":
      return <><Box>{S.timedOut}</Box><Button variant="plain" size="sm" className="mt-2 min-h-11" onClick={handle.retry}>{S.tryAgain}</Button></>;
    case "offline":
      return <><Box>{S.offline}</Box><Button variant="plain" size="sm" className="mt-2 min-h-11" onClick={handle.retry}>{S.tryAgain}</Button></>;
    case "cap":
      return <Box>{S.cap(state.resetsOn)}</Box>;
    case "visit_cap":
      return <Box>{S.visitCap}</Box>;
  }
}

function ResultView({ review, result, readOnly, onAdd, onDismiss, onAgain, busy }: {
  review: VisitReview;
  result: ReviewResult;
  readOnly: boolean;
  onAdd: (index: number, name: string) => Promise<void>;
  onDismiss: (index: number) => void;
  onAgain: () => void;
  busy: boolean;
}) {
  const marks = suggestionMarks(review);
  const thin = !result.enough_info && result.suggestions.length === 0;
  return (
    <>
      {/* Danger first: what must be excluded. */}
      {result.red_flags.map((flag, index) => (
        <div key={index} role="alert" className="mb-2 rounded-card border border-danger-line bg-danger-wash px-3 py-2.5 text-xs text-text">
          <b className="text-danger">{S.mustExclude}: {flag.text}</b>
          <br />
          {flag.why}
        </div>
      ))}
      {result.red_flags.length > 0 && <Box>{S.restBelow}</Box>}
      {result.red_flags.length === 0 && !thin && (
        <>
          <Section>{S.redFlags}</Section>
          <Box>{S.noRedFlags}</Box>
        </>
      )}
      {thin && <Box>{S.thin}</Box>}
      {result.suggestions.length > 0 && <Section>{S.suggestions}</Section>}
      {result.suggestions.map((suggestion, index) => {
        const marked = marks.get(index);
        return (
          // `.ai-hint`
          <div key={index} className="mb-2 rounded-card border border-copper-line bg-card px-3 py-2.5" data-suggestion={index}>
            <div className="mb-1 flex items-baseline gap-1.5">
              <span className="text-[13px] font-bold tracking-[-0.005em] text-copper-ink">{suggestion.diagnosis}</span>
              <span className={`ms-auto rounded-chip px-[7px] py-0.5 text-[9.5px] font-bold tracking-[0.05em] ${RANK_LOOK[suggestion.rank]}`}>
                {S.rank[suggestion.rank]}
              </span>
            </div>
            <ul className="mt-1.5 text-[11.5px] leading-relaxed">
              {suggestion.for.map((line, lineIndex) => (
                <li key={`for-${lineIndex}`} className="grid grid-cols-[34px_1fr] gap-1.5"><span className="font-bold text-eligible">{S.for}</span><div>{line}</div></li>
              ))}
              {suggestion.against.map((line, lineIndex) => (
                <li key={`against-${lineIndex}`} className="grid grid-cols-[34px_1fr] gap-1.5"><span className="font-bold text-danger">{S.against}</span><div>{line}</div></li>
              ))}
            </ul>
            {!readOnly && (
              <div className="mt-2 flex gap-1.5 border-t border-dashed border-hair pt-2">
                {marked === "added" ? (
                  <span className="text-[11px] font-semibold text-green">{S.added}</span>
                ) : marked === "dismissed" ? (
                  <span className="text-[11px] font-semibold text-muted">{S.dismissed}</span>
                ) : (
                  <>
                    <button type="button" onClick={() => void onAdd(index, suggestion.diagnosis)}
                      className="min-h-11 cursor-pointer appearance-none rounded-control border-0 bg-copper px-2.5 font-[inherit] text-[11px] font-bold text-on-copper focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-copper">
                      {S.addToDiagnosis}
                    </button>
                    <button type="button" onClick={() => onDismiss(index)}
                      className="min-h-11 cursor-pointer appearance-none rounded-control border border-rule bg-transparent px-2.5 font-[inherit] text-[11px] font-semibold text-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-copper">
                      {S.dismiss}
                    </button>
                  </>
                )}
              </div>
            )}
          </div>
        );
      })}
      {result.ask_or_check.length > 0 && (
        <>
          <Section>{thin ? S.askAbout : S.askOrCheck}</Section>
          <List items={result.ask_or_check} />
        </>
      )}
      {result.tests.length > 0 && (
        <>
          <Section>{S.tests}</Section>
          <ul className="m-0 list-none p-0 text-xs">
            <li className="mb-[5px] rounded-control border border-rule bg-card px-2.5 py-1.5 text-end"><Ltr>{result.tests.join(" · ")}</Ltr></li>
          </ul>
        </>
      )}
      {!readOnly && <Button variant="plain" size="sm" className="mt-1 min-h-11 w-full" disabled={busy} onClick={onAgain}>{S.again}</Button>}
      <p className="mt-2.5 rounded-control border border-dashed border-warning bg-[color-mix(in_srgb,var(--color-warning)_6%,transparent)] px-[11px] py-[9px] text-[10.5px] leading-normal text-warning">
        <b className="font-bold">{S.disclaimerLead}</b> {S.disclaimer}
      </p>
    </>
  );
}

const RANK_LOOK = {
  must_exclude: "bg-danger-wash text-danger",
  likely: "bg-copper-wash text-copper-ink",
  possible: "bg-field text-faint",
} as const;

function GoButton({ children, className = "", ...props }: React.ButtonHTMLAttributes<HTMLButtonElement>) {
  return (
    <button type="button" {...props}
      className={`min-h-11 w-full cursor-pointer appearance-none rounded-card border-0 bg-copper p-2.5 font-[inherit] text-[13px] font-bold text-on-copper focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-copper disabled:cursor-default disabled:border disabled:border-rule disabled:bg-field disabled:text-faint ${className}`}>
      {children}
    </button>
  );
}

function Note({ children }: { children: React.ReactNode }) {
  return <p className="my-2 text-[11.5px] text-muted">{children}</p>;
}

function Box({ children, warning = false }: { children: React.ReactNode; warning?: boolean }) {
  return (
    <div className={`rounded-control border bg-card px-2.5 py-2 text-[11.5px] ${warning ? "border-warning text-warning" : "border-rule text-muted"}`}>
      {children}
    </div>
  );
}

function Section({ children }: { children: React.ReactNode }) {
  return <h3 className="mb-1.5 mt-3 text-[11px] font-bold text-muted">{children}</h3>;
}

function List({ items }: { items: readonly string[] }) {
  return (
    <ul className="m-0 list-none p-0 text-xs">
      {items.map((item, index) => <li key={index} className="mb-[5px] rounded-control border border-rule bg-card px-2.5 py-1.5">{item}</li>)}
    </ul>
  );
}
