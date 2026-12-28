import { describe, expect, it } from "vitest";
import { DURATION_CHIPS, durationChipOf, parseRxDuration } from "./rxDuration";

describe("parseRxDuration", () => {
  it.each([
    ["7 أيام", 7],
    ["3 ايام", 3],
    ["10 يوم", 10],
    ["يوم", 1],
    ["يومين", 2],
    ["أسبوع", 7],
    ["اسبوع", 7],
    ["أسبوعين", 14],
    ["3 أسابيع", 21],
    ["شهر", 30],
    ["شهرين", 60],
    ["3 شهور", 90],
    ["2 أشهر", 60],
    ["10 days", 10],
    ["1 day", 1],
    ["2 weeks", 14],
    ["1 month", 30],
    ["6 Months", 180],
    ["  ٧ أيام  ", 7],
    ["لمدة 5 أيام", 5],
    ["730 يوم", 730],
  ])("reads %s as %i days", (text, days) => {
    expect(parseRxDuration(text)).toEqual({ days, ongoing: false });
  });

  it.each(["مستمر", "مستمرة", "Ongoing", "continuous"])("reads %s as ongoing, with no days", (text) => {
    expect(parseRxDuration(text)).toEqual({ days: null, ongoing: true });
  });

  it.each(["", "  ", "عند اللزوم", "شهر ونص", "0 يوم", "731 يوم", "25 شهر", "7", "أيام", "حتى الشفاء", "7 أيام ثم 3 أيام"])(
    "leaves %s with no number",
    (text) => {
      expect(parseRxDuration(text)).toEqual({ days: null, ongoing: false });
    },
  );

  it("reads null as nothing", () => {
    expect(parseRxDuration(null)).toEqual({ days: null, ongoing: false });
  });
});

describe("duration chips", () => {
  it("are the design's six, each read back as its own number", () => {
    expect(DURATION_CHIPS.map((chip) => chip.label)).toEqual(["3 أيام", "5 أيام", "أسبوع", "أسبوعين", "شهر", "مستمر"]);
    for (const chip of DURATION_CHIPS) {
      expect(parseRxDuration(chip.label)).toEqual({ days: chip.days, ongoing: chip.ongoing });
    }
  });

  it("presses the chip whose text the field holds, trimmed", () => {
    expect(durationChipOf(" شهر ")).toBe("شهر");
    expect(durationChipOf("30 يوم")).toBeNull();
    expect(durationChipOf("")).toBeNull();
  });
});
