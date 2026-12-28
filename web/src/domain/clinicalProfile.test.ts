import { describe, expect, it } from "vitest";
import { asksPregnancy, cleanList, clinicalStrip } from "./clinicalProfile";

describe("asksPregnancy", () => {
  it.each([
    ["female", 1990, true],
    ["female", null, true],
    ["female", 2014, true],
    ["female", 2015, false],
    ["female", 1971, true],
    ["female", 1970, false],
    ["male", 1990, false],
    [null, 1990, false],
  ] as const)("a %s patient born %s is asked: %s (in 2026)", (gender, birthYear, asked) => {
    expect(asksPregnancy({ gender, birth_year: birthYear }, "2026-12-28")).toBe(asked);
  });

  it("asks nobody when the patient is not known", () => {
    expect(asksPregnancy(undefined, "2026-12-28")).toBe(false);
  });
});

describe("cleanList", () => {
  it("trims, leaves out empties, and keeps a repeat once, case-blind", () => {
    expect(cleanList([" بنسلين ", "", "  ", "Aspirin", "aspirin", "بنسلين"])).toEqual(["بنسلين", "Aspirin"]);
    expect(cleanList([])).toEqual([]);
  });
});

describe("clinicalStrip", () => {
  const profile = (overrides = {}) => ({ allergies: [], no_known_allergies: false, chronic_conditions: [], current_medications: [], ...overrides });

  it("tells never recorded from no known allergies", () => {
    expect(clinicalStrip(undefined).state).toBe("unrecorded");
    expect(clinicalStrip(profile()).state).toBe("unrecorded");
    expect(clinicalStrip(profile({ no_known_allergies: true })).state).toBe("none_known");
    expect(clinicalStrip(profile({ allergies: ["بنسلين"] }))).toEqual({ state: "allergies", allergies: ["بنسلين"], conditions: [], medications: [] });
  });

  it("carries the conditions and medications", () => {
    const strip = clinicalStrip(profile({ chronic_conditions: ["ضغط"], current_medications: [{ name: "Amlodipine 5mg", dose: null }] }));
    expect([strip.conditions, strip.medications]).toEqual([["ضغط"], [{ name: "Amlodipine 5mg", dose: null }]]);
  });
});
