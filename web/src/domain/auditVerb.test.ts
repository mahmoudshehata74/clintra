import { describe, expect, it } from "vitest";
import { describeAuditVerb, describeVisitFormChange } from "./auditVerb";
import { AuditAction, InvoiceStatus } from "../db/types";
import { VISIT_TRANSITIONS } from "./transitions";
import { VisitStatus } from "./visitStatus";

function visitFormData(data: Record<string, string>) {
  return { id: "form-1", visit_id: "visit-1", form_definition_id: "def-1", data };
}

function visit(overrides: Record<string, unknown>) {
  return { id: "visit-1", position: 1, ...overrides };
}

describe("describeAuditVerb", () => {
  describe("visits: every reachable status transition maps to a specific verb, never the generic fallback", () => {
    const fallback = describeAuditVerb({
      entity: "visits",
      action: AuditAction.Update,
      before: visit({ status: "x" }),
      after: visit({ status: "x" }),
    });

    for (const [from, targets] of Object.entries(VISIT_TRANSITIONS)) {
      for (const to of targets) {
        it(`${from} -> ${to}`, () => {
          const verb = describeAuditVerb({
            entity: "visits",
            action: AuditAction.Update,
            before: visit({ status: from }),
            after: visit({ status: to }),
          });
          expect(verb).not.toBe(fallback);
          expect(verb).not.toMatch(/^عدّل/);
        });
      }
    }
  });

  it.each([
    [VisitStatus.Booked, VisitStatus.Confirmed, "أكّد الحجز"],
    [VisitStatus.Booked, VisitStatus.Arrived, "علّم وصول"],
    [VisitStatus.Confirmed, VisitStatus.Arrived, "علّم وصول"],
    [VisitStatus.Arrived, VisitStatus.InRoom, "حوّل للكشف"],
    [VisitStatus.InRoom, VisitStatus.Completed, "قفل الزيارة"],
  ])("names the exact verb for %s -> %s", (from, to, expected) => {
    const verb = describeAuditVerb({
      entity: "visits",
      action: AuditAction.Update,
      before: visit({ status: from }),
      after: visit({ status: to }),
    });
    expect(verb).toBe(expected);
  });

  it.each([
    [VisitStatus.Booked, VisitStatus.Cancelled, "ألغى الحجز"],
    [VisitStatus.Arrived, VisitStatus.Cancelled, "ألغى الحجز"],
    [VisitStatus.Booked, VisitStatus.NoShow, "علّم لم يحضر"],
    [VisitStatus.InRoom, VisitStatus.NoShow, "علّم لم يحضر"],
    [VisitStatus.Confirmed, VisitStatus.Rescheduled, "نقل الميعاد"],
  ])("the same terminal verb applies regardless of the starting status: %s -> %s", (from, to, expected) => {
    const verb = describeAuditVerb({
      entity: "visits",
      action: AuditAction.Update,
      before: visit({ status: from }),
      after: visit({ status: to }),
    });
    expect(verb).toBe(expected);
  });

  it("reports a queue reorder when status is unchanged but position moved", () => {
    const verb = describeAuditVerb({
      entity: "visits",
      action: AuditAction.Update,
      before: visit({ status: VisitStatus.Booked, position: 2 }),
      after: visit({ status: VisitStatus.Booked, position: 5 }),
    });
    expect(verb).toBe("غيّر ترتيب الدور");
  });

  it("reports a note edit on a visit, without the note's text", () => {
    const verb = describeAuditVerb({
      entity: "visits",
      action: AuditAction.Update,
      before: visit({ status: VisitStatus.InRoom, note: null }),
      after: visit({ status: VisitStatus.InRoom, note: "ضغط مرتفع" }),
    });
    expect(verb).toBe("عدّل ملاحظة الزيارة");
    expect(verb).not.toContain("ضغط مرتفع");
  });

  it("reports clearing a visit's note as a note edit too", () => {
    const verb = describeAuditVerb({
      entity: "visits",
      action: AuditAction.Update,
      before: visit({ status: VisitStatus.InRoom, note: "ضغط مرتفع" }),
      after: visit({ status: VisitStatus.InRoom, note: null }),
    });
    expect(verb).toBe("عدّل ملاحظة الزيارة");
  });

  it("does not read a missing note field (an audit row from before visits.note) as a note edit", () => {
    const verb = describeAuditVerb({
      entity: "visits",
      action: AuditAction.Update,
      before: visit({ status: VisitStatus.Booked }),
      after: visit({ status: VisitStatus.Booked, note: null }),
    });
    expect(verb).toBe("عدّل الزيارة");
  });

  it("a status change still wins over a note change in the same write", () => {
    const verb = describeAuditVerb({
      entity: "visits",
      action: AuditAction.Update,
      before: visit({ status: VisitStatus.Booked, note: null }),
      after: visit({ status: VisitStatus.Arrived, note: "وصل متأخر" }),
    });
    expect(verb).toBe("علّم وصول");
  });

  it("falls back to a plain edit verb for a genuine field edit with no status or position change", () => {
    const verb = describeAuditVerb({
      entity: "patients",
      action: AuditAction.Update,
      before: { id: "patient-1", full_name: "قديم" },
      after: { id: "patient-1", full_name: "جديد" },
    });
    expect(verb).toBe("عدّل بيانات المريض");
  });

  it("reads a patient archived or brought back from the archive as that, and any other edit to an archived one as an edit", () => {
    const patient = (archivedAt: string | null | undefined, name = "مريض") => ({ id: "patient-1", full_name: name, archived_at: archivedAt });
    const verb = (before: object, after: object) => describeAuditVerb({ entity: "patients", action: AuditAction.Update, before, after });
    expect(verb(patient(null), patient("2026-11-18T10:00:00.000Z"))).toBe("أرشف المريض");
    // A row written before archiving existed has no field: read as not archived.
    expect(verb({ id: "patient-1", full_name: "مريض" }, patient("2026-11-18T10:00:00.000Z"))).toBe("أرشف المريض");
    expect(verb(patient("2026-11-18T10:00:00.000Z"), patient(null))).toBe("رجّع المريض من الأرشيف");
    expect(verb(patient("2026-11-18T10:00:00.000Z", "قديم"), patient("2026-11-18T10:00:00.000Z", "جديد"))).toBe("عدّل بيانات المريض");
  });

  it.each([
    [InvoiceStatus.Unpaid, InvoiceStatus.Partial, "سجّل دفعة جزئية"],
    [InvoiceStatus.Unpaid, InvoiceStatus.Paid, "سجّل السداد الكامل"],
    [InvoiceStatus.Partial, InvoiceStatus.Paid, "سجّل السداد الكامل"],
    [InvoiceStatus.Unpaid, InvoiceStatus.Void, "ألغى الفاتورة"],
  ])("invoices: %s -> %s", (from, to, expected) => {
    const verb = describeAuditVerb({
      entity: "invoices",
      action: AuditAction.Update,
      before: { id: "invoice-1", status: from },
      after: { id: "invoice-1", status: to },
    });
    expect(verb).toBe(expected);
  });

  it.each([
    ["visits", "أنشأ حجز"],
    ["patients", "أضاف مريض"],
    ["invoices", "أنشأ فاتورة"],
    ["payments", "سجّل دفعة"],
    ["cash_close", "قفل اليوم"],
  ])("create verb for %s", (entity, expected) => {
    const verb = describeAuditVerb({ entity, action: AuditAction.Create, before: null, after: { id: "x" } });
    expect(verb).toBe(expected);
  });

  describe("care plans: verb only, never the goal or diagnosis", () => {
    it.each<[string, string, AuditAction, Record<string, unknown> | null, Record<string, unknown> | null, string]>([
      ["a plan created", "care_plans", AuditAction.Create, null, { status: "active", goal: "هدف" }, "بدأ خطة رعاية"],
      ["a plan stopped", "care_plans", AuditAction.Update, { status: "active" }, { status: "stopped" }, "وقّف الخطة"],
      ["a plan resumed", "care_plans", AuditAction.Update, { status: "stopped" }, { status: "active" }, "رجّع الخطة"],
      ["a goal edited", "care_plans", AuditAction.Update, { status: "active", goal: "أ" }, { status: "active", goal: "ب" }, "عدّل خطة رعاية"],
      ["totals recomputed", "care_plans", AuditAction.Update, { status: "active", planned_count: 3 }, { status: "active", planned_count: 2 }, "عدّل خطة رعاية"],
      ["a session added", "care_plan_items", AuditAction.Create, null, { status: "planned", visit_id: null }, "أضاف جلسات للخطة"],
      ["a session skipped", "care_plan_items", AuditAction.Update, { status: "planned", visit_id: null }, { status: "skipped", visit_id: null }, "أجّل جلسة"],
      ["a session brought back", "care_plan_items", AuditAction.Update, { status: "skipped", visit_id: null }, { status: "planned", visit_id: null }, "رجّع جلسة"],
      ["a session booked", "care_plan_items", AuditAction.Update, { status: "planned", visit_id: null }, { status: "planned", visit_id: "v1" }, "أنشأ حجز"],
      ["a booked session moved", "care_plan_items", AuditAction.Update, { status: "planned", visit_id: "v1" }, { status: "planned", visit_id: "v2" }, "نقل الميعاد"],
      ["a session freed by a cancel", "care_plan_items", AuditAction.Update, { status: "planned", visit_id: "v1" }, { status: "planned", visit_id: null }, "عدّل خطة رعاية"],
    ])("reads %s", (_label, entity, action, before, after, expected) => {
      expect(describeAuditVerb({ entity, action, before, after })).toBe(expected);
    });
  });

  it("falls back to a generic create verb for an entity with no specific one", () => {
    const verb = describeAuditVerb({ entity: "day_state", action: AuditAction.Create, before: null, after: { id: "x" } });
    expect(verb).toBe("أنشأ (day_state)");
  });

  describe("visit_form_data", () => {
    it.each([
      ["exam", "سجّل الفحص", "عدّل الفحص"],
      ["investigations", "سجّل نتايج التحاليل", "عدّل نتايج التحاليل"],
      ["pregnancy", "جاوب سؤال الحمل", "عدّل إجابة الحمل"],
    ])("names %s's first save and its edit (v34)", (key, created, edited) => {
      const base = { complaint: "", diagnosis: "" };
      expect(describeAuditVerb({ entity: "visit_form_data", action: AuditAction.Update, before: visitFormData(base), after: visitFormData({ ...base, [key]: "no" }) })).toBe(created);
      expect(describeAuditVerb({
        entity: "visit_form_data", action: AuditAction.Update, before: visitFormData({ ...base, [key]: "no" }), after: visitFormData({ ...base, [key]: "yes" }),
      })).toBe(edited);
    });

    it("reads a pregnancy answer in words in its excerpt, never as the English value", () => {
      const base = { complaint: "", diagnosis: "" };
      expect(describeVisitFormChange({ entity: "visit_form_data", action: AuditAction.Update, before: visitFormData(base), after: visitFormData({ ...base, pregnancy: "no" }) }))
        .toEqual({ verb: "جاوب سؤال الحمل", excerpt: "لأ" });
    });

    it("names a clinical profile's save without its content", () => {
      const profile = { patient_id: "p-1", allergies: ["بنسلين"], no_known_allergies: false, chronic_conditions: [], current_medications: [] };
      expect(describeAuditVerb({ entity: "patient_clinical_profiles", action: AuditAction.Create, before: null, after: profile })).toBe("سجّل البيانات الطبية");
      expect(describeAuditVerb({ entity: "patient_clinical_profiles", action: AuditAction.Update, before: profile, after: { ...profile, allergies: [] } })).toBe("عدّل البيانات الطبية");
    });

    it("names a vital field change without exposing its measurement", () => {
      const row = {
        entity: "visit_form_data", action: AuditAction.Update,
        before: { data: { complaint: "", diagnosis: "", pulse: 78 } },
        after: { data: { complaint: "", diagnosis: "", pulse: 82 } },
      };
      expect(describeVisitFormChange(row)).toEqual({ verb: "عدّل النبض", excerpt: "" });
    });
    it("registers a complaint on its first save (a create)", () => {
      const verb = describeAuditVerb({
        entity: "visit_form_data",
        action: AuditAction.Create,
        before: null,
        after: visitFormData({ complaint: "ألم في الحلق", diagnosis: "" }),
      });
      expect(verb).toBe("سجّل شكوى");
    });

    it("registers a diagnosis saved for the first time on an already-existing row (an update, but still 'registered')", () => {
      const verb = describeAuditVerb({
        entity: "visit_form_data",
        action: AuditAction.Update,
        before: visitFormData({ complaint: "ألم في الحلق", diagnosis: "" }),
        after: visitFormData({ complaint: "ألم في الحلق", diagnosis: "التهاب الحلق" }),
      });
      expect(verb).toBe("سجّل تشخيص");
    });

    it("edits a complaint that already had a value", () => {
      const verb = describeAuditVerb({
        entity: "visit_form_data",
        action: AuditAction.Update,
        before: visitFormData({ complaint: "ألم في الحلق", diagnosis: "" }),
        after: visitFormData({ complaint: "ألم في الحلق من ثلاثة أيام", diagnosis: "" }),
      });
      expect(verb).toBe("عدّل شكوى");
    });

    it("falls back to a generic verb when neither field's text actually changed", () => {
      const verb = describeAuditVerb({
        entity: "visit_form_data",
        action: AuditAction.Update,
        before: visitFormData({ complaint: "ألم في الحلق", diagnosis: "" }),
        after: visitFormData({ complaint: "ألم في الحلق", diagnosis: "" }),
      });
      expect(verb).toBe("عدّل النموذج");
    });

    it("truncates the excerpt to 40 characters", () => {
      const longValue = "أ".repeat(60);
      const change = describeVisitFormChange({
        entity: "visit_form_data",
        action: AuditAction.Create,
        before: null,
        after: visitFormData({ complaint: longValue, diagnosis: "" }),
      });
      expect(change?.excerpt).toHaveLength(41); // 40 characters + the ellipsis mark
      expect(change?.excerpt.startsWith("أ".repeat(40))).toBe(true);
    });
  });

  it("delete verb for visits", () => {
    const verb = describeAuditVerb({
      entity: "visits",
      action: AuditAction.Delete,
      before: visit({ status: VisitStatus.Booked }),
      after: null,
    });
    expect(verb).toBe("حذف الحجز");
  });
});

describe("describeAuditVerb: prescriptions", () => {
  const prescription = (overrides: Record<string, unknown>) => ({
    id: "rx-1",
    visit_id: "visit-1",
    number: 1,
    diagnosis: null,
    printed_at: null,
    ...overrides,
  });
  const item = (overrides: Record<string, unknown>) => ({
    id: "item-1",
    prescription_id: "rx-1",
    name: "Diclofenac 50mg",
    instructions: "قرص مرتين يومياً",
    position: 1,
    ...overrides,
  });

  it.each([
    ["writing a prescription", { entity: "prescriptions", action: AuditAction.Create, before: null, after: prescription({}) }, "كتب وصفة"],
    ["adding a drug", { entity: "prescription_items", action: AuditAction.Create, before: null, after: item({}) }, "أضاف دواء"],
    [
      "editing a drug",
      { entity: "prescription_items", action: AuditAction.Update, before: item({}), after: item({ instructions: "قرص عند اللزوم" }) },
      "عدّل دواء",
    ],
    ["removing a drug", { entity: "prescription_items", action: AuditAction.Delete, before: item({}), after: null }, "شال دواء"],
    [
      "the first print",
      {
        entity: "prescriptions",
        action: AuditAction.Update,
        before: prescription({}),
        after: prescription({ printed_at: "2026-10-12T08:00:00.000Z", diagnosis: "التهاب وتر الرضفة" }),
      },
      "طبع الوصفة",
    ],
  ])("%s reads as a verb alone, never the drug or the diagnosis", (_label, row, expected) => {
    const verb = describeAuditVerb(row);
    expect(verb).toBe(expected);
    for (const secret of ["Diclofenac", "قرص", "التهاب"]) {
      expect(verb).not.toContain(secret);
    }
  });
});

describe("describeAuditVerb: settings", () => {
  it.each<[string, AuditAction, Record<string, unknown> | null, Record<string, unknown> | null, string]>([
    ["services", AuditAction.Create, null, { id: "s", name: "كشف", is_active: true }, "أضاف خدمة"],
    ["services", AuditAction.Update, { is_active: true }, { is_active: false }, "وقّف خدمة"],
    ["services", AuditAction.Update, { is_active: false }, { is_active: true }, "شغّل خدمة"],
    ["services", AuditAction.Update, { is_active: true, name: "كشف" }, { is_active: true, name: "كشف عام" }, "عدّل خدمة"],
    ["service_price_overrides", AuditAction.Create, null, { id: "o" }, "أضاف سعر خاص"],
    ["service_price_overrides", AuditAction.Update, { price: 1 }, { price: 2 }, "عدّل سعر خاص"],
    ["service_price_overrides", AuditAction.Delete, { id: "o" }, null, "شال سعر خاص"],
    ["schedules", AuditAction.Update, { start_time: "09:00" }, { start_time: "10:00" }, "عدّل مواعيد العمل"],
    ["users", AuditAction.Create, null, { id: "u", full_name: "منى" }, "أضاف موظف"],
    ["memberships", AuditAction.Create, null, { id: "m" }, "أضاف موظف"],
    ["memberships", AuditAction.Update, { is_active: true, pin_hash: "a" }, { is_active: false, pin_hash: "a" }, "وقّف موظف"],
    ["memberships", AuditAction.Update, { is_active: false, pin_hash: "a" }, { is_active: true, pin_hash: "a" }, "شغّل موظف"],
    ["memberships", AuditAction.Update, { is_active: true, pin_hash: "a" }, { is_active: true, pin_hash: "b" }, "غيّر الرقم السري"],
    ["memberships", AuditAction.Update, { is_active: true, pin_hash: "a", role: "assistant" }, { is_active: true, pin_hash: "a", role: "manager" }, "عدّل صلاحية موظف"],
    ["memberships", AuditAction.Update, { is_active: true, pin_hash: "a" }, { is_active: true, pin_hash: "a", display_name: "أ. سارة" }, "غيّر اسم موظف"],
    ["memberships", AuditAction.Update, { is_active: true, pin_hash: "a", display_name: "سارة" }, { is_active: true, pin_hash: "a", display_name: "أ. سارة" }, "غيّر اسم موظف"],
    ["memberships", AuditAction.Update, { is_active: true, pin_hash: "a" }, { is_active: true, pin_hash: "a", display_name: null }, "عدّل صلاحية موظف"],
    ["membership_locations", AuditAction.Create, null, { id: "l" }, "حدّد فروع الموظف"],
    ["membership_practitioners", AuditAction.Delete, { id: "p" }, null, "شال طبيب من نطاق الموظف"],
  ])("reads a %s %s", (entity, action, before, after, expected) => {
    expect(describeAuditVerb({ entity, action, before, after })).toBe(expected);
  });

  it("never names a PIN", () => {
    const verb = describeAuditVerb({
      entity: "memberships",
      action: AuditAction.Update,
      before: { is_active: true, pin_hash: "1234" },
      after: { is_active: true, pin_hash: "5678" },
    });
    expect(verb).not.toContain("1234");
    expect(verb).not.toContain("5678");
  });
});

describe("follow-ups", () => {
  const verb = (before: Record<string, unknown>, after: Record<string, unknown>) =>
    describeAuditVerb({ entity: "follow_ups", action: AuditAction.Update, before, after });
  const open = { status: "open", closed_reason: null, due_date: "2027-01-03" };
  const refused = { status: "closed", closed_reason: "refused", due_date: "2027-01-03" };

  it("names a date move, a close, a reopen, and a closed one's reason changed by the doctor", () => {
    expect(verb(open, { ...open, due_date: "2027-01-10" })).toBe("غيّر ميعاد المتابعة");
    expect(verb(open, refused)).toBe("قفل المتابعة");
    expect(verb(refused, open)).toBe("رجّع المتابعة");
    // "من غير متابعة" over one the front desk closed: still closed, the date unchanged.
    expect(verb(refused, { ...refused, closed_reason: "not_needed" })).toBe("قفل المتابعة");
  });
});
