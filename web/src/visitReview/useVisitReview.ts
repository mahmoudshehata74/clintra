import { useCallback, useEffect, useRef, useState } from "react";
import { db } from "../db/database";
import { id } from "../domain/id";
import { useLiveQuery } from "../db/useLiveQuery";
import { DemoReviewTransport, resolveReviewTransport, type ReviewMarkKind, type ReviewSettings, type ReviewTransport, type VisitReview } from "./reviewTransport";

/** AI.md, "Flow" 5: every 2 s for up to 90 s. */
export const POLL_MS = 2_000;
export const POLL_LIMIT_MS = 90_000;
/** How long a request waits for this device's own pending changes to reach the server first. */
const PUSH_WAIT_MS = 8_000;

export interface VisitReviewHandle {
  transport: ReviewTransport | null;
  settings: ReviewSettings | null | "offline";
  review: VisitReview | null;
  requestError: { error: string; resetsOn?: string } | "offline" | null;
  timedOut: boolean;
  /** The visit's form, as this device holds it, is no longer what the finished review answered. */
  changedLocally: boolean;
  busy: boolean;
  request: () => Promise<void>;
  cancel: () => Promise<void>;
  mark: (item: number | null, mark: ReviewMarkKind) => Promise<void>;
  retry: () => void;
}

/**
 * The review of one visit, online only (AI.md, "Flow"): the clinic's
 * settings, the visit's latest review (so leaving the visit and coming back
 * finds it), a request after this device's pending changes are pushed, and
 * polling while it runs. Nothing here is stored on the device.
 */
export function useVisitReview(visitId: string, memberId: string | null, enabled: boolean, visitOpen: boolean): VisitReviewHandle {
  const [transport, setTransport] = useState<ReviewTransport | null>(null);
  const [settings, setSettings] = useState<ReviewSettings | null | "offline">(null);
  const [review, setReview] = useState<VisitReview | null>(null);
  const [requestError, setRequestError] = useState<VisitReviewHandle["requestError"]>(null);
  const [timedOut, setTimedOut] = useState(false);
  const [busy, setBusy] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const pollStart = useRef<number | null>(null);

  const formRowIds = useLiveQuery(async () => (await db.visit_form_data.where("visit_id").equals(visitId).toArray()).map((row) => row.id), [visitId]);
  // The facts reviewed, as this device holds them: every form row of the visit without the doctor's own first
  // impression (adding a suggestion to the diagnosis is not a change; the server's input hash leaves it out too).
  const facts = useLiveQuery(() => formFacts(visitId), [visitId]);
  const [reviewedFacts, setReviewedFacts] = useState<{ reviewId: string; facts: string } | null>(null);

  // The transport, the settings and the visit's latest review, again on "جرّب تاني".
  useEffect(() => {
    if (!enabled) return;
    let cancelled = false;
    void (async () => {
      const resolved = await resolveReviewTransport(db);
      if (cancelled) return;
      if (resolved instanceof DemoReviewTransport) {
        if (visitOpen) resolved.openVisits.add(visitId);
        else resolved.openVisits.delete(visitId);
      }
      setTransport(resolved);
      const [loaded, listed] = await Promise.all([resolved.settings(), resolved.list(visitId)]);
      if (cancelled) return;
      setSettings(loaded.kind === "ok" ? loaded.value : loaded.kind === "offline" ? "offline" : null);
      if (listed.kind === "ok") {
        const latest = listed.value[0] ?? null;
        // A review found again (after a reload, or on another visit of the page): the facts it answered are taken as
        // they are now, since the server says nothing changed until then.
        if (latest?.status === "done" && !latest.changed) {
          const now = await formFacts(visitId);
          if (cancelled) return;
          setReviewedFacts((held) => (held?.reviewId === latest.id ? held : { reviewId: latest.id, facts: now }));
        }
        setReview(latest);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [enabled, visitId, attempt, visitOpen]);

  // A silent answer is asked again from the moment the visit is closed on this device (before the polling below runs).
  useEffect(() => {
    if (!visitOpen) pollStart.current = null;
  }, [visitOpen]);

  // Polling while it runs, and while a silent answer waits for the closed visit to reach the server: every 2 s
  // whatever each poll answers, until 90 s have passed. A review the server no longer shows has failed.
  const reviewId = review?.id ?? null;
  const running = review !== null && (review.status === "queued" || review.status === "running");
  const awaitingRelease = review !== null && !visitOpen && review.held_until_completed;
  useEffect(() => {
    if (!transport || reviewId === null || (!running && !awaitingRelease) || timedOut) return;
    pollStart.current ??= Date.now();
    const timer = setInterval(async () => {
      if (pollStart.current !== null && Date.now() - pollStart.current >= POLL_LIMIT_MS) {
        clearInterval(timer);
        if (running) setTimedOut(true);
        return;
      }
      const next = await transport.get(reviewId);
      if (next.kind === "ok") {
        setReview(next.value);
      } else if (next.kind === "refused") {
        setReview((current) => (current && current.id === reviewId ? { ...current, status: "failed", failure: next.error } : current));
      }
    }, POLL_MS);
    return () => clearInterval(timer);
  }, [transport, reviewId, running, awaitingRelease, timedOut]);

  const request = useCallback(async () => {
    if (!transport || !memberId || busy) return;
    setBusy(true);
    setRequestError(null);
    setTimedOut(false);
    pollStart.current = null;
    try {
      // A real server reads the visit from its own rows: this device's last edits go first. The demo has no server.
      if (!transport.demo) {
        await waitForPush(formRowIds ?? []);
      }
      const asked = await formFacts(visitId);
      const answer = await transport.request(visitId, id(), memberId);
      if (answer.kind === "ok") {
        setReviewedFacts({ reviewId: answer.value.id, facts: asked });
        setReview(answer.value);
        pollStart.current = Date.now();
      } else {
        setRequestError(answer.kind === "offline" ? "offline" : { error: answer.error, resetsOn: answer.resetsOn });
        if (answer.kind === "refused" && answer.error === "review_running") {
          const listed = await transport.list(visitId);
          if (listed.kind === "ok" && listed.value[0]) {
            setReview(listed.value[0]);
            setRequestError(null);
          }
        }
      }
    } finally {
      setBusy(false);
    }
  }, [transport, memberId, busy, visitId, formRowIds]);

  const cancel = useCallback(async () => {
    if (!transport || !review || !memberId) return;
    const answer = await transport.cancel(review.id, memberId);
    if (answer.kind === "ok") setReview(answer.value);
  }, [transport, review, memberId]);

  const mark = useCallback(async (item: number | null, kind: ReviewMarkKind) => {
    if (!transport || !review || !memberId) return;
    const answer = await transport.mark(review.id, { id: id(), item, mark: kind, marked_by: memberId });
    if (answer.kind === "ok") setReview(answer.value);
  }, [transport, review, memberId]);

  const retry = useCallback(() => {
    setRequestError(null);
    setTimedOut(false);
    setReview((current) => (current && (current.status === "queued" || current.status === "running" || current.status === "expired") ? null : current));
    setAttempt((value) => value + 1);
  }, []);

  return {
    transport, settings, review, requestError, timedOut, busy, request, cancel, mark, retry,
    changedLocally: review?.status === "done" && facts !== undefined && reviewedFacts?.reviewId === review.id
      && reviewedFacts.facts !== facts,
  };
}

/** Waits, a short while, for this visit's form rows and every pending change of this device to reach the server. */
async function waitForPush(formRowIds: readonly string[]): Promise<void> {
  const ids = new Set(formRowIds);
  const deadline = Date.now() + PUSH_WAIT_MS;
  while (Date.now() < deadline) {
    const pending = await db.sync_ops.filter((op) => op.synced_at === null
      && (ids.has(op.entity_id) || op.entity === "patient_clinical_profiles")).count();
    if (pending === 0) return;
    await new Promise((resolve) => setTimeout(resolve, 250));
  }
}

/** A visit's form rows as compared after a review: their data without the diagnosis, in a fixed order. */
async function formFacts(visitId: string): Promise<string> {
  const rows = await db.visit_form_data.where("visit_id").equals(visitId).toArray();
  return JSON.stringify(rows.sort((a, b) => a.id.localeCompare(b.id)).map((row) => {
    const { diagnosis: _diagnosis, ...rest } = (row.data ?? {}) as Record<string, unknown>;
    void _diagnosis;
    return [row.id, Object.keys(rest).sort().map((key) => [key, rest[key]])];
  }));
}
