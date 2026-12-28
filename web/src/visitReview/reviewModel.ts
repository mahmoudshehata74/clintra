import type { ReviewMarkKind, ReviewResult, ReviewSettings, VisitReview } from "./reviewTransport";

/** Every word of the panel (screens 23 and 30), Egyptian Arabic with Latin digits. */
export const reviewStrings = {
  title: "مراجعة الكشف",
  subtitle: "اقتراحات للدكتور، والقرار ليه",
  go: "راجع معايا",
  again: "راجع تاني",
  notReady: "اكتب الشكوى وتشخيصك المبدئي الأول.",
  remaining: (count: number) => `فاضل ${count} مراجعة الشهر ده.`,
  consentAsk: "بلّغ المريض إن مساعد ذكي هيراجع الكشف معاك، من غير اسمه ولا تليفونه.",
  consentYes: "المريض موافق، راجع",
  consentNo: "المريض مش موافق",
  consentRefused: "المريض مش موافق على المراجعة.",
  changeMind: "غيّر رأيه",
  running: "بيراجع الكشف. كمّل شغلك عادي.",
  cancel: "الغي",
  redFlags: "علامات خطر",
  noRedFlags: "مفيش علامة خطر في اللي مكتوب",
  mustExclude: "لازم يتستبعد",
  restBelow: "باقي المراجعة تحت",
  suggestions: "احتمالات",
  rank: { must_exclude: "لازم يتستبعد", likely: "الأقرب", possible: "محتمل" } as const,
  for: "مع",
  against: "ضد",
  addToDiagnosis: "أضف للتشخيص",
  added: "اتضاف للتشخيص",
  dismiss: "تجاهل",
  dismissed: "اتجاهل",
  askOrCheck: "ناقص يتسأل أو يتفحص",
  askAbout: "اسأل عن",
  thin: "المكتوب قليل عشان المساعد يقول احتمالات.",
  tests: "تحاليل تتراجع",
  changed: "غيّرت الكشف بعد المراجعة دي.",
  offline: "المساعد محتاج نت. كمّل الكشف واقفل الزيارة عادي.",
  tryAgain: "جرّب تاني",
  failed: "المراجعة ماكملتش. كمّل الكشف عادي.",
  timedOut: "المراجعة اتأخرت. كمّل الكشف عادي، أو جرّب تاني.",
  cap: (resetsOn: string) => `مراجعات الشهر خلصت. بترجع يوم ${dayMonth(resetsOn)}.`,
  visitCap: "خلصت مراجعات الزيارة دي.",
  demoTag: "مثال جاهز",
  demoNote: "في التجربة، الرد متكتب مسبقًا ومش جاي من نموذج.",
  silentWaiting: "المراجعة هتظهر بعد ما تقفل الزيارة، عشان تقيّمها.",
  judgement: "المراجعة كانت",
  judgements: { useful: "مفيدة", neutral: "مش فارقة", wrong: "غلط" } as const,
  disclaimerLead: "المساعد ممكن يغلط.",
  disclaimer: "بيراجع اللي مكتوب بس، ومابيشوفش الصور ولا الأشعة. مابيكتبش جرعات، ومابيقفلش زيارة.",
  earlierReviews: "مراجعات الزيارة",
} as const;

/** "1 / 1" from "2027-01-01": the design's day and month, Latin digits. */
function dayMonth(day: string): string {
  const [, month, date] = day.split("-").map(Number);
  return `${date} / ${month}`;
}

/** What the panel shows (screen 30), one state at a time. */
export type ReviewPanelState =
  | { kind: "hidden" }
  | { kind: "not_ready" }
  | { kind: "ready"; remaining: number | null }
  | { kind: "consent" }
  | { kind: "consent_refused" }
  | { kind: "running" }
  | { kind: "result"; review: VisitReview; result: ReviewResult; changed: boolean; readOnly: boolean }
  | { kind: "silent_waiting" }
  | { kind: "silent_done"; review: VisitReview; result: ReviewResult; judgement: ReviewMarkKind | null; canJudge: boolean }
  | { kind: "failed" }
  | { kind: "timed_out" }
  | { kind: "offline" }
  | { kind: "cap"; resetsOn: string }
  | { kind: "visit_cap" };

export interface ReviewPanelInput {
  /** Null while loading; "offline" when the server was not reached. */
  settings: ReviewSettings | null | "offline";
  /** The acting member is this visit's practitioner (who also reads clinical text). */
  isVisitPractitioner: boolean;
  /** Who reads clinical text: a completed visit's reviews are shown to them read-only. */
  readsClinical: boolean;
  visitOpen: boolean;
  consent: "yes" | "no" | null;
  /** Complaint and the doctor's first impression are written. */
  formReady: boolean;
  /** The latest review of this visit, if any. */
  review: VisitReview | null;
  /** The last request's refusal or failure to reach the server. */
  requestError: { error: string; resetsOn?: string } | "offline" | null;
  /** The device's own form changed after the review was asked (an edit not yet on the server). */
  changedLocally: boolean;
  /** Polling gave up after 90 s. */
  timedOut: boolean;
}

/** The panel's state from what the device knows (AI.md, "Flow"). Nothing shows when the clinic's mode is off. */
export function reviewPanelState(input: ReviewPanelInput): ReviewPanelState {
  const { settings, review } = input;
  // A completed visit: its reviews read-only, to who reads the visit; a silent one judged by its doctor.
  if (!input.visitOpen) {
    if (!input.readsClinical || !review || review.status !== "done" || !review.result) {
      return { kind: "hidden" };
    }
    if (review.mode === "silent") {
      return {
        kind: "silent_done", review, result: review.result, canJudge: input.isVisitPractitioner,
        judgement: [...review.marks].reverse().find((mark) => mark.item === null)?.mark ?? null,
      };
    }
    return { kind: "result", review, result: review.result, changed: false, readOnly: true };
  }
  if (!input.isVisitPractitioner) {
    return { kind: "hidden" };
  }
  if (settings === null) {
    return { kind: "hidden" };
  }
  if (settings === "offline") {
    return review ? reviewState(input, review) : { kind: "offline" };
  }
  if (settings.mode === "off") {
    return { kind: "hidden" };
  }
  if (review) {
    return reviewState(input, review);
  }
  const refusal = requestState(input.requestError);
  if (refusal) {
    return refusal;
  }
  if (!settings.available) {
    return { kind: "offline" };
  }
  if (input.consent === "no") {
    return { kind: "consent_refused" };
  }
  if (!input.formReady) {
    return { kind: "not_ready" };
  }
  if (settings.remaining <= 0) {
    return { kind: "cap", resetsOn: settings.resets_on };
  }
  if (input.consent === null) {
    return { kind: "consent" };
  }
  return { kind: "ready", remaining: settings.remaining };
}

function requestState(error: ReviewPanelInput["requestError"]): ReviewPanelState | null {
  if (error === null) {
    return null;
  }
  if (error === "offline") {
    return { kind: "offline" };
  }
  switch (error.error) {
    case "cap_reached":
      return { kind: "cap", resetsOn: error.resetsOn ?? "" };
    case "visit_cap_reached":
      return { kind: "visit_cap" };
    case "consent_refused":
      return { kind: "consent_refused" };
    case "no_consent":
      return { kind: "consent" };
    case "not_ready":
      return { kind: "not_ready" };
    case "review_off":
      return { kind: "hidden" };
    default:
      return { kind: "failed" };
  }
}

function reviewState(input: ReviewPanelInput, review: VisitReview): ReviewPanelState {
  const changed = review.changed || input.changedLocally;
  switch (review.status) {
    case "queued":
    case "running":
      return input.timedOut ? { kind: "timed_out" } : { kind: "running" };
    case "done":
      if (review.mode === "silent") {
        return { kind: "silent_waiting" };
      }
      return review.result ? { kind: "result", review, result: review.result, changed, readOnly: false } : { kind: "failed" };
    case "cancelled":
      // A cancelled review leaves the panel as it was before it.
      return reviewPanelState({ ...input, review: null, requestError: null, timedOut: false });
    case "expired":
      return { kind: "timed_out" };
    default:
      return { kind: "failed" };
  }
}

/** The diagnosis field after "أضف للتشخيص": the name appended to what the doctor wrote, never twice. */
export function appendDiagnosis(current: string, name: string): string {
  const trimmed = current.trim();
  if (trimmed === "") {
    return name;
  }
  if (trimmed.split(/[،,\n]/).some((part) => part.trim() === name)) {
    return trimmed;
  }
  return `${trimmed}، ${name}`;
}

/** How each suggestion was marked last ("added" or "dismissed"), by its index. */
export function suggestionMarks(review: VisitReview): Map<number, ReviewMarkKind> {
  const marks = new Map<number, ReviewMarkKind>();
  for (const mark of review.marks) {
    if (mark.item !== null) {
      marks.set(mark.item, mark.mark);
    }
  }
  return marks;
}
