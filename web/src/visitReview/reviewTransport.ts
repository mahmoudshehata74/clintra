import { getApiBaseUrl } from "../config/apiBaseUrl";
import { deviceProofHeaders, type ProofHeaders } from "../auth/deviceProofs";
import type { ClintraDatabase } from "../db/database";

/** The clinic's review mode (clinic_review_settings; off under the server's kill switch). */
export type ReviewMode = "off" | "silent" | "visible";

export type ReviewStatus = "queued" | "running" | "done" | "failed" | "cancelled" | "expired";

export type ReviewRank = "must_exclude" | "likely" | "possible";

export type ReviewMarkKind = "added" | "dismissed" | "useful" | "neutral" | "wrong";

/** Schema v1's answer, as the server's ReviewResultChecker kept it (must_exclude first). */
export interface ReviewResult {
  enough_info: boolean;
  red_flags: { text: string; why: string }[];
  suggestions: { diagnosis: string; rank: ReviewRank; for: string[]; against: string[] }[];
  ask_or_check: string[];
  tests: string[];
}

export interface ReviewMark {
  id: string;
  item: number | null;
  mark: ReviewMarkKind;
  marked_by: string;
  marked_at: string;
}

/** A review as GET /api/reviews/{id} answers it (ReviewController::view): never its input. */
export interface VisitReview {
  id: string;
  visit_id: string;
  mode: "silent" | "visible";
  status: ReviewStatus;
  failure: string | null;
  /** Null until done, and while a silent review waits for the visit to be completed. */
  result: ReviewResult | null;
  held_until_completed: boolean;
  /** The visit's input on the server is no longer what was reviewed. */
  changed: boolean;
  created_at: string;
  finished_at: string | null;
  marks: ReviewMark[];
}

export interface ReviewSettings {
  mode: ReviewMode;
  /** Whether the feature can answer at all (the kill switch, a provider without a model). */
  available: boolean;
  remaining: number;
  /** YYYY-MM-DD: the first day of next month in Cairo, when the count starts again. */
  resets_on: string;
}

/**
 * What a call came to: the server's answer, its named refusal (`error`,
 * with `resets_on` for a reached cap), or `offline` when it was not reached.
 */
export type ReviewCall<T> = { kind: "ok"; value: T } | { kind: "refused"; error: string; resetsOn?: string } | { kind: "offline" };

/** The review endpoints (ReviewController), online only: nothing here is queued or synced. */
export interface ReviewTransport {
  /** True for the demo clinic: the canned answer, "مثال جاهز". */
  readonly demo: boolean;
  settings(): Promise<ReviewCall<ReviewSettings>>;
  request(visitId: string, id: string, requestedBy: string): Promise<ReviewCall<VisitReview>>;
  get(id: string): Promise<ReviewCall<VisitReview>>;
  list(visitId: string): Promise<ReviewCall<VisitReview[]>>;
  cancel(id: string, by: string): Promise<ReviewCall<VisitReview>>;
  mark(id: string, mark: { id: string; item: number | null; mark: ReviewMarkKind; marked_by: string }): Promise<ReviewCall<VisitReview>>;
}

export class HttpReviewTransport implements ReviewTransport {
  readonly demo = false;
  private readonly token: string;
  private readonly baseUrl: string;
  private readonly fetchImpl: typeof fetch;
  private readonly proofs?: ProofHeaders;

  // The default calls the global fetch as a plain function (staffServer.ts says why).
  constructor(token: string, baseUrl: string = getApiBaseUrl(), fetchImpl: typeof fetch = (input, init) => fetch(input, init), proofs?: ProofHeaders) {
    this.token = token;
    this.baseUrl = baseUrl;
    this.fetchImpl = fetchImpl;
    this.proofs = proofs;
  }

  settings() {
    return this.call<ReviewSettings>("GET", "/reviews/settings", null, (json) => json as ReviewSettings);
  }

  request(visitId: string, id: string, requestedBy: string) {
    return this.call("POST", `/visits/${encodeURIComponent(visitId)}/reviews`, { id, requested_by: requestedBy }, reviewOf);
  }

  get(id: string) {
    return this.call("GET", `/reviews/${encodeURIComponent(id)}`, null, reviewOf);
  }

  list(visitId: string) {
    return this.call("GET", `/visits/${encodeURIComponent(visitId)}/reviews`, null, (json) => (json as { reviews: VisitReview[] }).reviews);
  }

  cancel(id: string, by: string) {
    return this.call("POST", `/reviews/${encodeURIComponent(id)}/cancel`, { by }, reviewOf);
  }

  mark(id: string, mark: { id: string; item: number | null; mark: ReviewMarkKind; marked_by: string }) {
    return this.call("POST", `/reviews/${encodeURIComponent(id)}/marks`, mark, reviewOf);
  }

  private async call<T>(method: "GET" | "POST", path: string, body: object | null, read: (json: unknown) => T): Promise<ReviewCall<T>> {
    const url = `${this.baseUrl}${path}`;
    const text = body === null ? "" : JSON.stringify(body);
    let response: Response;
    try {
      response = await this.fetchImpl(url, {
        method,
        ...(body === null ? {} : { body: text }),
        headers: {
          Authorization: `Bearer ${this.token}`,
          Accept: "application/json",
          ...(body === null ? {} : { "Content-Type": "application/json" }),
          ...(await this.proofs?.(url, text, method)),
        },
      });
    } catch {
      return { kind: "offline" };
    }
    const json: unknown = await response.json().catch(() => null);
    if (response.ok) {
      return { kind: "ok", value: read(json) };
    }
    if (response.status >= 500 && response.status !== 503) {
      return { kind: "offline" };
    }
    const refusal = (json ?? {}) as { error?: unknown; resets_on?: unknown };
    return {
      kind: "refused",
      error: typeof refusal.error === "string" ? refusal.error : "unknown",
      ...(typeof refusal.resets_on === "string" ? { resetsOn: refusal.resets_on } : {}),
    };
  }
}

function reviewOf(json: unknown): VisitReview {
  return (json as { review: VisitReview }).review;
}

/** The demo's answer: invented, so a doctor sees the panel's shape (screen 30, "بيانات تجريبية"). */
export const DEMO_RESULT: ReviewResult = {
  enough_info: true,
  red_flags: [],
  suggestions: [
    { diagnosis: "قصور الغدة الدرقية", rank: "likely", for: ["تعب، وزيادة وزن، ونبض بطيء"], against: ["مفيش إمساك ولا إحساس بالبرد مكتوبين"] },
    { diagnosis: "أنيميا", rank: "possible", for: ["التعب، وده تشخيصك المبدئي"], against: ["مابتفسّرش زيادة الوزن ولا بطء النبض"] },
  ],
  ask_or_check: ["بتحس بالبرد أكتر من اللي حواليها؟", "فيه تضخم في الرقبة؟"],
  tests: ["TSH", "Free T4", "CBC"],
};

/** A red flag first: what the panel shows when something must be excluded (screen 30, "علامة خطر"). */
const DEMO_RED_FLAG: ReviewResult = {
  ...DEMO_RESULT,
  red_flags: [{ text: "متلازمة شريانية حادة", why: "ألم في الصدر واصل للدراع الشمال مع عرق. الحالة دي ممكن تحتاج طوارئ فورًا." }],
  suggestions: [{ diagnosis: "متلازمة شريانية حادة", rank: "must_exclude", for: ["ألم في الصدر مع عرق"], against: [] }, ...DEMO_RESULT.suggestions],
};

/** Too little written to say anything: the questions only (screen 30, "المعلومات مش كفاية"). */
const DEMO_THIN: ReviewResult = {
  enough_info: false, red_flags: [], suggestions: [], tests: [], ask_or_check: ["الكحة من إمتى؟ فيها بلغم؟", "فيه حرارة أو ضيق نفس؟"],
};

/**
 * Which of screen 30's states the demo plays (sessionStorage
 * "clintra.demoReview"), so each can be seen without a server: "offline",
 * "unavailable", "cap", "silent", "slow" (never finishes), "poll_offline"
 * (no poll is answered), "failed", "red_flag", "thin", "changed". None is the canned answer. Read only by the
 * demo transport, which only a device without a token uses.
 */
function demoScenario(): string | null {
  try {
    return globalThis.sessionStorage?.getItem("clintra.demoReview") ?? null;
  } catch {
    return null;
  }
}

/** Whether the demo plays a named state (then its panel shows on any open visit, not only the consented one). */
export function demoScenarioActive(): boolean {
  return demoScenario() !== null;
}

/**
 * The demo clinic's review server (no device token: ?demo=1 and the e2e
 * runs): the canned answer, kept in this page's memory, no network call.
 * A review is done on its first read after the request.
 */
export class DemoReviewTransport implements ReviewTransport {
  readonly demo = true;
  private readonly reviews = new Map<string, VisitReview>();

  async settings(): Promise<ReviewCall<ReviewSettings>> {
    const scenario = demoScenario();
    if (scenario === "offline") {
      return { kind: "offline" };
    }
    return { kind: "ok", value: {
      mode: scenario === "silent" ? "silent" : "visible", available: scenario !== "unavailable",
      remaining: scenario === "cap" ? 0 : 412, resets_on: nextMonthStart(new Date()),
    } };
  }

  async request(visitId: string, id: string): Promise<ReviewCall<VisitReview>> {
    const existing = this.reviews.get(id);
    if (existing) {
      return { kind: "ok", value: existing };
    }
    const review: VisitReview = {
      id, visit_id: visitId, mode: demoScenario() === "silent" ? "silent" : "visible", status: "queued", failure: null, result: null, held_until_completed: false,
      changed: false, created_at: new Date().toISOString(), finished_at: null, marks: [],
    };
    this.reviews.set(id, review);
    return { kind: "ok", value: review };
  }

  async get(id: string): Promise<ReviewCall<VisitReview>> {
    // The connection dropping while a review runs: every poll goes unanswered.
    if (demoScenario() === "poll_offline") {
      return { kind: "offline" };
    }
    const review = this.reviews.get(id);
    if (!review) {
      return { kind: "refused", error: "not_found" };
    }
    const scenario = demoScenario();
    if (review.status === "queued" && scenario !== "slow") {
      Object.assign(review, scenario === "failed"
        ? { status: "failed", failure: "malformed", finished_at: new Date().toISOString() }
        : { status: "done", result: scenario === "red_flag" ? DEMO_RED_FLAG : scenario === "thin" ? DEMO_THIN : DEMO_RESULT,
            changed: scenario === "changed", finished_at: new Date().toISOString() });
    }
    // A silent review's answer waits for the visit to be completed: the demo holds it while the row is held.
    const held = review.mode === "silent" && this.openVisits.has(review.visit_id);
    return { kind: "ok", value: { ...review, result: held ? null : review.result, held_until_completed: held && review.status === "done" } };
  }

  async list(visitId: string): Promise<ReviewCall<VisitReview[]>> {
    const latest = [...this.reviews.values()].filter((review) => review.visit_id === visitId).reverse();
    const answers = await Promise.all(latest.map((review) => this.get(review.id)));
    return { kind: "ok", value: answers.flatMap((answer) => (answer.kind === "ok" ? [answer.value] : [])) };
  }

  /** The visits the page shows as still open: a silent answer is held for them (the server reads the visit itself). */
  readonly openVisits = new Set<string>();

  async cancel(id: string): Promise<ReviewCall<VisitReview>> {
    const review = this.reviews.get(id);
    if (!review) {
      return { kind: "refused", error: "not_found" };
    }
    if (review.status === "queued" || review.status === "running") {
      Object.assign(review, { status: "cancelled", finished_at: new Date().toISOString() });
    }
    return { kind: "ok", value: { ...review } };
  }

  async mark(id: string, mark: { id: string; item: number | null; mark: ReviewMarkKind; marked_by: string }): Promise<ReviewCall<VisitReview>> {
    const review = this.reviews.get(id);
    if (!review) {
      return { kind: "refused", error: "not_found" };
    }
    if (!review.marks.some((existing) => existing.id === mark.id)) {
      review.marks.push({ ...mark, marked_at: new Date().toISOString() });
    }
    return { kind: "ok", value: { ...review, marks: [...review.marks] } };
  }
}

/** YYYY-MM-DD of the first day of the month after `now`, in Cairo. */
export function nextMonthStart(now: Date): string {
  const [year, month] = new Intl.DateTimeFormat("en-CA", { timeZone: "Africa/Cairo", year: "numeric", month: "2-digit" })
    .format(now).split("-").map(Number);
  return month === 12 ? `${year + 1}-01-01` : `${year}-${String(month + 1).padStart(2, "0")}-01`;
}

const demo = new DemoReviewTransport();

/** The review transport for this device: the real endpoints once it holds a token, the demo's canned answer otherwise. */
export async function resolveReviewTransport(db: ClintraDatabase): Promise<ReviewTransport> {
  const device = (await db.device.toArray()).find((row) => row.token !== null);
  if (!device?.token) {
    return demo;
  }
  const baseUrl = getApiBaseUrl();
  return new HttpReviewTransport(device.token, baseUrl, undefined, deviceProofHeaders(db, device.id, baseUrl));
}
