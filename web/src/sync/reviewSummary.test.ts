import { describe, expect, it } from "vitest";
import { AuditAction, type SyncReview } from "../db/types";
import { DISPLACED_BY_SERVER_REASON, SERVER_UNIQUE_CONFLICT_REASON, type DisplacedPayload } from "./pullCollisions";
import {
  CORRECTION_STALE_LABEL,
  describeDisplacedContent,
  describeLostBooking,
  describeReviewFieldDiffs,
  describeSupersededReviews,
  describeSyncReview,
  displacedPayments,
  lostCorrectionOf,
} from "./reviewSummary";
import { SYNCABLE_TABLES } from "./syncableTables";

function makeReview(overrides: Partial<SyncReview> = {}): SyncReview {
  return {
    id: "review-1",
    op_id: "op-1",
    entity: "visits",
    entity_id: "visit-1",
    reason: "conflict_slot_taken",
    payload: {},
    needs_review: true,
    created_at: "2026-09-07T06:00:00.000Z",
    action: AuditAction.Create,
    base_rev: null,
    ...overrides,
  };
}

describe("describeSyncReview", () => {
  it("reads a refused queue reorder as one line for the whole change", () => {
    const review = makeReview({ entity: "visits", reason: "conflict_stale_rev", payload: { group: [{ entity: "visits", entity_id: "v-1", payload: {} }] } });
    expect(describeSyncReview(review)).toBe("ترتيب الدور — اتغيّر من جهاز تاني قبل ما ترتيبك يوصل، فرجع زي ما اتعمل هناك");
  });

  it("labels a known entity and reason in Arabic", () => {
    expect(describeSyncReview(makeReview())).toBe("زيارة — الميعاد ده اتحجز من جهاز تاني");
  });

  it("falls back to the raw entity name when unrecognised", () => {
    expect(describeSyncReview(makeReview({ entity: "some_future_table" }))).toContain("some_future_table");
  });

  it.each(SYNCABLE_TABLES)("labels the syncable table %s in Arabic, never by its raw name", (entity) => {
    const description = describeSyncReview(makeReview({ entity }));
    expect(description).not.toContain(entity);
    expect(description.split(" — ")[0]).toMatch(/^[\u0600-\u06FF ]+$/);
  });

  it.each([
    ["series_mismatch", "الرقم ده مش من سلسلة أرقام الجهاز ده"],
    ["number_immutable", "الرقم ده اتطبع، مينفعش يتغيّر"],
    ["conflict_number_taken", "الرقم ده متسجّل قبل كده على السيرفر"],
    ["conflict_visit_has_prescription", "الزيارة دي ليها وصفة بالفعل من جهاز تاني"],
    ["prescription_printed", "الوصفة دي اتطبعت، مينفعش تتعدّل"],
    ["invoice_has_payment", "الفاتورة دي اتدفع فيها، مينفعش تتعدّل"],
    ["op_id_reused", "العملية دي اتبعتت قبل كده بمحتوى مختلف"],
    ["doctor_taken", "الدكتور ده مربوط بحساب تاني بالفعل"],
    ["pin_change_not_allowed", "الرقم السري متغيّرش — لازم يتعمل من الجهاز الأساسي وانت متصل"],
    ["proof_invalid", "لم يُحفظ التغيير لأن توقيعه غير صالح على هذا الجهاز. سجّل الدخول مرة أخرى باستخدام كلمة المرور."],
    ["proof_missing", "أُجري التغيير قبل تسجيل الدخول بكلمة المرور. على من أجراه تسجيل الدخول على هذا الجهاز."],
    ["actor_deactivated", "لم يُحفظ التغيير لأن حساب من أجراه عُطّل قبل وصوله إلى الخادم."],
    ["actor_mismatch", "لم يُحفظ التغيير لأن الموظف المسجَّل عليه ليس من أجراه."],
    ["permission_denied", "لم يُحفظ التغيير لأن من أجراه لا يملك الصلاحية اللازمة."],
    ["permission_escalation", "لا يمكنك منح صلاحية لا تملكها أو سحبها، أو تغيير صلاحياتك بنفسك."],
  ])("labels %s in Arabic", (reason, label) => {
    expect(describeSyncReview(makeReview({ entity: "prescriptions", reason }))).toBe(`وصفة — ${label}`);
  });

  it("labels refused turn settings in Arabic", () => {
    expect(describeSyncReview(makeReview({ entity: "turn_settings", reason: "turn_settings_invalid" }))).toContain("إعدادات الدور مش صح");
    expect(describeSyncReview(makeReview({ entity: "turn_settings", reason: "turn_settings_immutable" }))).toContain("ماتتمسحش");
  });

  it("labels a refused sex or birth year in Arabic", () => {
    expect(describeSyncReview(makeReview({ entity: "patients", reason: "patient_invalid" }))).toContain("النوع أو سنة الميلاد مش صح");
  });

  it("labels the removal of a clinic's last owner in Arabic", () => {
    expect(describeSyncReview(makeReview({ entity: "memberships", reason: "last_owner" })))
      .toMatch(/ — لازم يفضل للعيادة صاحب واحد على الأقل شغّال$/);
  });

  it("labels a payment of zero or less in Arabic", () => {
    expect(describeSyncReview(makeReview({ entity: "payments", reason: "payment_amount_invalid" })))
      .toMatch(/ — مبلغ الدفعة لازم يكون أكبر من صفر$/);
  });

  it("labels a payment at another branch than its invoice in Arabic", () => {
    expect(describeSyncReview(makeReview({ entity: "payments", reason: "payment_location_mismatch" })))
      .toMatch(/ — الدفعة دي لازم تتسجّل في نفس فرع الفاتورة$/);
  });

  it("labels a change to a column the device may not write in Arabic", () => {
    expect(describeSyncReview(makeReview({ entity: "memberships", reason: "column_not_writable" })))
      .toMatch(/ — الجزء ده من البيانات مينفعش يتغيّر من الجهاز، فالتغيير ده مش هيوصل$/);
  });

  it("labels unknown_entity in Arabic, without the raw table name", () => {
    expect(describeSyncReview(makeReview({ entity: "users", reason: "unknown_entity" }))).toBe(
      "بيانات — السيرفر مبيستقبلش النوع ده من البيانات، فالتغيير ده مش هيوصل",
    );
    expect(describeSyncReview(makeReview({ entity: "memberships", reason: "unknown_entity" }))).toBe(
      "موظف — السيرفر مبيستقبلش النوع ده من البيانات، فالتغيير ده مش هيوصل",
    );
  });

  it("never shows the raw reason code when unrecognised — a stable reference code instead", () => {
    const description = describeSyncReview(makeReview({ reason: "some_new_reason" }));
    expect(description).not.toContain("some_new_reason");
    expect(description).toContain("كود المرجع");
    // The reference code is derived from the review's own id, stable and reproducible.
    expect(description).toContain("REVIEW-1");
  });
});

describe("clinical corrections", () => {
  const group = (reason: string) =>
    makeReview({
      entity: "visit_form_revisions",
      entity_id: "revision-1",
      reason,
      payload: {
        group: [
          { entity: "visit_form_revisions", entity_id: "revision-1", payload: { visit_id: "visit-1", new_data: { complaint: "ألم", diagnosis: "التهاب" }, reason: "خطأ في الكتابة" } },
          { entity: "visit_form_data", entity_id: "form-1", payload: { visit_id: "visit-1", data: { complaint: "ألم", diagnosis: "التهاب" } } },
        ],
      },
    });

  it.each([
    ["conflict_stale_rev", CORRECTION_STALE_LABEL],
    ["correction_not_allowed", "تعديل الزيارة بعد ما تتقفل لطبيب الزيارة أو صاحب العيادة بس"],
    ["correction_invalid", "التعديل ده مش مطابق لآخر نسخة من نموذج الزيارة، أو معاه تغييرات تانية، فماتحفظش"],
    ["revision_immutable", "سجل التعديلات مينفعش يتغيّر أو يتمسح"],
  ])("reads a refused correction group (%s) as one line", (reason, line) => {
    expect(describeSyncReview(group(reason))).toBe(`تعديل نموذج زيارة — ${line}`);
  });

  it("reads a refused late write of a completed visit's form as correction_required", () => {
    expect(describeSyncReview(makeReview({ entity: "visit_form_data", reason: "correction_required", action: AuditAction.Update }))).toBe(
      "نموذج الزيارة — الزيارة دي اتقفلت قبل ما التعديل ده يوصل، والتعديل بعد القفل محتاج سبب. افتح الزيارة واعمل «تعديل»",
    );
  });

  it("names the visit and the lost text of a correction review, and of nothing else", () => {
    expect(lostCorrectionOf(group("conflict_stale_rev"))).toEqual({ visitId: "visit-1", complaint: "ألم", diagnosis: "التهاب", reason: "خطأ في الكتابة" });
    const late = makeReview({ entity: "visit_form_data", reason: "correction_required", payload: { visit_id: "visit-2", data: { complaint: null, diagnosis: "نص" } } });
    expect(lostCorrectionOf(late)).toEqual({ visitId: "visit-2", complaint: "", diagnosis: "نص", reason: null });
    const withExam = makeReview({ entity: "visit_form_data", reason: "correction_required",
      payload: { visit_id: "visit-3", data: { complaint: "تعب", exam: "شحوب", investigations: "Hb 9", diagnosis: "" } } });
    expect(lostCorrectionOf(withExam)).toEqual({ visitId: "visit-3", complaint: "تعب", diagnosis: "", exam: "شحوب", investigations: "Hb 9", reason: null });
    expect(lostCorrectionOf(makeReview())).toBeNull();
    expect(lostCorrectionOf(makeReview({ payload: { group: [{ entity: "visits", entity_id: "visit-1", payload: {} }] } }))).toBeNull();
  });
});

describe("describeDisplacedContent: a clinical profile", () => {
  it("lists what the replaced profile held, so the doctor can enter it again", () => {
    const review = makeReview({
      entity: "patient_clinical_profiles", reason: "displaced_by_server",
      payload: { row: { allergies: ["سلفا"], chronic_conditions: [], current_medications: [{ name: "Metformin 500mg", dose: null }] }, children: [] },
    });
    expect(describeDisplacedContent(review, new Map())).toBe("حساسية: سلفا · أدوية حالية: Metformin 500mg");
  });
});

describe("describeReviewFieldDiffs", () => {
  it("returns only the fields that actually differ, formatted as strings", () => {
    const mine = { id: "1", full_name: "منى", phone: "+201000000000", note: null };
    const server = { id: "1", full_name: "منى فؤاد", phone: "+201000000000", note: "ملاحظة" };

    const diffs = describeReviewFieldDiffs(mine, server);

    expect(diffs).toEqual([
      { field: "full_name", mine: "منى", server: "منى فؤاد" },
      { field: "note", mine: "—", server: "ملاحظة" },
    ]);
  });

  it("shows a field present on only one side against an em dash, not hidden", () => {
    const diffs = describeReviewFieldDiffs({ a: 1 }, { a: 1, b: 2 });
    expect(diffs).toEqual([{ field: "b", mine: "—", server: "2" }]);
  });
});

describe("the pull side's two review reasons (sync/pullCollisions.ts)", () => {
  function displaced(entity: string, row: Record<string, unknown>, children: DisplacedPayload["children"] = []): SyncReview {
    return makeReview({ entity, reason: DISPLACED_BY_SERVER_REASON, payload: { row, children } satisfies DisplacedPayload });
  }

  it("labels displaced_by_server in Arabic", () => {
    expect(describeSyncReview(displaced("prescriptions", {}))).toBe("وصفة — النسخة دي اتشالت لأن جهاز تاني سبقها على السيرفر");
  });

  it("labels server_unique_conflict for support, with its reference code", () => {
    expect(describeSyncReview(makeReview({ entity: "message_templates", reason: SERVER_UNIQUE_CONFLICT_REASON }))).toBe(
      "قالب رسالة — تعارض محتاج مراجعة من الدعم — كود المرجع: REVIEW-1",
    );
  });

  it("summarises a displaced prescription by its drug names, in item order", () => {
    const review = displaced("prescriptions", { id: "rx-1" }, [
      { entity: "prescription_items", row: { name: "Voltaren Gel", position: 2 } },
      { entity: "prescription_items", row: { name: "Brufen 400mg", position: 1 } },
    ]);
    expect(describeDisplacedContent(review, new Map())).toBe("الأدوية: Brufen 400mg، Voltaren Gel");
    expect(describeDisplacedContent(displaced("prescriptions", { id: "rx-2" }), new Map())).toBe("وصفة من غير أدوية");
  });

  it("summarises a displaced template by its name", () => {
    expect(describeDisplacedContent(displaced("message_templates", { key: "booking_confirmation" }), new Map())).toBe("القالب: تأكيد الحجز");
  });

  it("summarises a displaced visit by its patient and its time, or its place in the queue", () => {
    const names = new Map([["patient-1", "هدى سمير"]]);
    expect(describeDisplacedContent(displaced("visits", { patient_id: "patient-1", scheduled_at: "2026-09-07T07:00:00.000Z", position: 1 }), names)).toBe(
      "هدى سمير — الساعة 10:00",
    );
    expect(describeDisplacedContent(displaced("visits", { patient_id: "patient-2", scheduled_at: null, position: 4 }), names)).toBe("مريض — دور 4");
  });

  it("summarises a displaced day's delay and a displaced cash close's total", () => {
    expect(describeDisplacedContent(displaced("day_state", { delay_minutes: 30 }), new Map())).toBe("تأخير 30 دقيقة");
    expect(describeDisplacedContent(displaced("cash_close", { total_collected: 45000 }), new Map())).toBe("المحصّل 450.00 ج.م");
  });

  it("has nothing to add for any other review", () => {
    expect(describeDisplacedContent(makeReview(), new Map())).toBeNull();
    expect(describeDisplacedContent(displaced("visit_form_data", { visit_id: "visit-1" }), new Map())).toBeNull();
  });
});

describe("money is never displaced silently", () => {
  const payment = (overrides: Record<string, unknown>) => ({
    id: "payment-1",
    invoice_id: "invoice-1",
    location_id: "location-1",
    amount: 20000,
    method: "cash",
    receipt_number: "12",
    series: 2,
    note: null,
    after_close: false,
    created_by: "membership-1",
    created_at: "2026-09-07T09:00:00.000Z",
    rev: 1,
    ...overrides,
  });
  const visitWithPayments = makeReview({
    entity: "visits",
    reason: DISPLACED_BY_SERVER_REASON,
    payload: {
      row: { id: "visit-1", patient_id: "patient-1", scheduled_at: null, position: 3 },
      children: [
        { entity: "invoices", row: { id: "invoice-1", visit_id: "visit-1" } },
        { entity: "payments", row: payment({ id: "payment-2", amount: 5050, method: "card", receipt_number: "13", created_at: "2026-09-07T09:05:00.000Z" }) },
        { entity: "payments", row: payment({}) },
      ],
    } satisfies DisplacedPayload,
  });

  it("a displaced visit's payments are listed by amount, method and full receipt number, in the order recorded, with what to do", () => {
    expect(describeSyncReview(visitWithPayments)).toBe(
      "زيارة — النسخة دي اتشالت لأن جهاز تاني سبقها على السيرفر. " +
        "فيه دفعات اتحصّلت عليها ومش هتوصل للسيرفر: 200.00 ج.م كاش (RCP-B-12)، 50.50 ج.م فيزا (RCP-B-13). " +
        "احجز للمريض من جديد وسجّل الدفعة تاني، واكتب رقم الإيصال القديم في ملاحظة الدفعة.",
    );
    expect(displacedPayments(visitWithPayments).map((row) => row.id)).toEqual(["payment-1", "payment-2"]);
  });

  it("a displaced invoice's payments and a displaced payment itself are listed too", () => {
    const invoice = makeReview({
      entity: "invoices",
      reason: DISPLACED_BY_SERVER_REASON,
      payload: { row: { id: "invoice-1" }, children: [{ entity: "payments", row: payment({ series: 1, receipt_number: "7" }) }] } satisfies DisplacedPayload,
    });
    expect(describeSyncReview(invoice)).toContain("فيه دفعات اتحصّلت عليها ومش هتوصل للسيرفر: 200.00 ج.م كاش (RCP-7).");
    const own = makeReview({ entity: "payments", reason: DISPLACED_BY_SERVER_REASON, payload: { row: payment({ method: "wallet" }), children: [] } satisfies DisplacedPayload });
    expect(describeSyncReview(own)).toContain("200.00 ج.م محفظة (RCP-B-12)");
  });

  it("an invoice without payments and a prescription keep the plain text", () => {
    const invoice = makeReview({ entity: "invoices", reason: DISPLACED_BY_SERVER_REASON, payload: { row: { id: "invoice-1" }, children: [] } satisfies DisplacedPayload });
    expect(describeSyncReview(invoice)).toBe("فاتورة — النسخة دي اتشالت لأن جهاز تاني سبقها على السيرفر");
    const rx = makeReview({ entity: "prescriptions", reason: DISPLACED_BY_SERVER_REASON, payload: { row: { id: "rx-1" }, children: [] } satisfies DisplacedPayload });
    expect(describeSyncReview(rx)).toBe("وصفة — النسخة دي اتشالت لأن جهاز تاني سبقها على السيرفر");
    expect(displacedPayments(makeReview())).toEqual([]);
  });

  it("names the reviews a displacement closed, and nothing when it closed none", () => {
    const folded = makeReview({
      reason: DISPLACED_BY_SERVER_REASON,
      payload: {
        row: { id: "visit-1" },
        children: [],
        superseded: [{ entity: "visits", entity_id: "visit-1", reason: "conflict_slot_taken", action: AuditAction.Create, payload: {} }],
      } satisfies DisplacedPayload,
    });
    expect(describeSupersededReviews(folded)).toBe("كانت مستنية مراجعة قبل كده: الميعاد ده اتحجز من جهاز تاني");
    expect(describeSupersededReviews(visitWithPayments)).toBeNull();
    expect(describeSupersededReviews(makeReview())).toBeNull();
  });
});

describe("describeLostBooking", () => {
  it("names a slot conflict's booking by its patient and its time", () => {
    const names = new Map([["patient-1", "هدى سمير"]]);
    const review = makeReview({ payload: { patient_id: "patient-1", scheduled_at: "2026-09-07T07:00:00.000Z", position: 1 } });
    expect(describeLostBooking(review, names)).toBe("هدى سمير — الساعة 10:00");
  });

  it("falls back to a plain patient word when the name is not on the device", () => {
    const review = makeReview({ payload: { patient_id: "patient-9", scheduled_at: "2026-09-07T07:00:00.000Z", position: 1 } });
    expect(describeLostBooking(review, new Map())).toBe("مريض — الساعة 10:00");
  });

  it("has nothing to say for any other review", () => {
    expect(describeLostBooking(makeReview({ reason: "conflict", payload: { patient_id: "patient-1" } }), new Map())).toBeNull();
    expect(describeLostBooking(makeReview({ entity: "patients" }), new Map())).toBeNull();
  });
});
