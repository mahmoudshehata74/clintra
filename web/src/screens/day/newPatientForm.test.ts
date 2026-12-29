import { describe, expect, it } from "vitest";
import {
  seedNewPatientFormFromQuery,
  validateNewPatientForm,
  type NewPatientFormState,
} from "./newPatientForm";

function state(overrides: Partial<NewPatientFormState>): NewPatientFormState {
  return { fullName: "", phone: "", phoneOmitted: false, gender: null, birthYear: "", ...overrides };
}

describe("validateNewPatientForm", () => {
  it("keeps the optional sex and birth year", () => {
    const result = validateNewPatientForm(state({ fullName: "منى", gender: "female", birthYear: " 1987 " }), 2026);
    expect(result).toEqual({ ok: true, fullName: "منى", phone: null, gender: "female", birthYear: 1987 });
  });

  it("refuses a birth year that is not four digits, before 1900 or after this year", () => {
    for (const year of ["87", "١٩٨٧x", "1899", "2027"]) {
      expect(validateNewPatientForm(state({ fullName: "منى", birthYear: year }), 2026)).toMatchObject({ ok: false, birthYearError: "اكتب سنة الميلاد بأربع أرقام، زي 1987" });
    }
    expect(validateNewPatientForm(state({ fullName: "منى", birthYear: "١٩٨٧" }), 2026)).toMatchObject({ ok: true, birthYear: 1987 });
  });

  it("accepts a name with no phone", () => {
    const result = validateNewPatientForm(state({ fullName: "أحمد محمود" }));
    expect(result).toEqual({ ok: true, fullName: "أحمد محمود", phone: null, gender: null, birthYear: null });
  });

  it("accepts a name with a valid phone, normalising it to E.164", () => {
    const result = validateNewPatientForm(state({ fullName: "أحمد محمود", phone: "01001234567" }));
    expect(result).toEqual({ ok: true, fullName: "أحمد محمود", phone: "+201001234567", gender: null, birthYear: null });
  });

  it("trims the name before validating and storing it", () => {
    const result = validateNewPatientForm(state({ fullName: "  أحمد محمود  " }));
    expect(result).toEqual({ ok: true, fullName: "أحمد محمود", phone: null, gender: null, birthYear: null });
  });

  it("writes a null phone when 'من غير رقم' is active, even if the phone field has text", () => {
    const result = validateNewPatientForm(
      state({ fullName: "أحمد محمود", phone: "01001234567", phoneOmitted: true }),
    );
    expect(result).toEqual({ ok: true, fullName: "أحمد محمود", phone: null, gender: null, birthYear: null });
  });

  it("rejects an empty name", () => {
    const result = validateNewPatientForm(state({ fullName: "   " }));
    expect(result.ok).toBe(false);
    if (result.ok) throw new Error("expected failure");
    expect(result.nameError).toBeTruthy();
    expect(result.phoneError).toBeNull();
  });

  it("rejects a malformed phone and does not report a name error for an otherwise valid name", () => {
    const result = validateNewPatientForm(state({ fullName: "أحمد محمود", phone: "123" }));
    expect(result.ok).toBe(false);
    if (result.ok) throw new Error("expected failure");
    expect(result.nameError).toBeNull();
    expect(result.phoneError).toBeTruthy();
  });

  it("does not validate the phone at all when 'من غير رقم' is active", () => {
    const result = validateNewPatientForm(state({ fullName: "أحمد محمود", phone: "not a phone", phoneOmitted: true }));
    expect(result).toEqual({ ok: true, fullName: "أحمد محمود", phone: null, gender: null, birthYear: null });
  });
});

describe("seedNewPatientFormFromQuery", () => {
  it("seeds the name field when the query looks like a name", () => {
    expect(seedNewPatientFormFromQuery("أحمد محمود")).toEqual({ fullName: "أحمد محمود", phone: "" });
  });

  it("seeds the phone field when the query looks like a phone number", () => {
    expect(seedNewPatientFormFromQuery("01001234567")).toEqual({ fullName: "", phone: "01001234567" });
  });

  it("seeds the name field when the query looks like neither", () => {
    expect(seedNewPatientFormFromQuery("123")).toEqual({ fullName: "123", phone: "" });
  });

  it("seeds nothing for an empty query", () => {
    expect(seedNewPatientFormFromQuery("   ")).toEqual({ fullName: "", phone: "" });
  });
});
