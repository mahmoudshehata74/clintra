import { describe, expect, it } from "vitest";
import { bmi, parseVital, readVitals, vitalSummary, VITAL_CONFIG, VITAL_FIELDS } from "./vitals";

describe("visit vitals", () => {
  it.each(VITAL_FIELDS)("accepts bounds and blank for %s", (field) => {
    const config = VITAL_CONFIG[field];
    expect(parseVital(field, "")).toBeNull();
    expect(parseVital(field, String(config.min))).toBe(config.min);
    expect(parseVital(field, String(config.max))).toBe(config.max);
    expect(() => parseVital(field, String(config.min - 1))).toThrow(config.error);
    expect(() => parseVital(field, String(config.max + 1))).toThrow(config.error);
    expect(() => parseVital(field, "١٢٠")).toThrow(config.error);
  });

  it("permits one decimal place for temperature and weight only", () => {
    expect(parseVital("temperature", "37.0")).toBe(37);
    expect(parseVital("weight", "72.5")).toBe(72.5);
    expect(() => parseVital("temperature", "37.05")).toThrow();
    expect(() => parseVital("height", "175.5")).toThrow();
  });

  it("derives BMI without persisting it and formats the history line", () => {
    const vitals = readVitals({ systolic: 120, diastolic: 80, pulse: 78, temperature: 37, weight: 72.5, height: 175 });
    expect(bmi(vitals)).toBe(23.7);
    expect(vitalSummary(vitals)).toBe("ضغط 120/80 · نبض 78 · حرارة 37.0 · وزن 72.5 · طول 175");
    expect(vitalSummary(readVitals({ diastolic: 80, height: 175 }))).toBe("ضغط انبساطي 80 · طول 175");
    expect(bmi({ weight: null, height: 175 })).toBeNull();
    expect(vitalSummary(readVitals({}))).toBeNull();
  });
});
