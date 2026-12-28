import { describe, expect, it } from "vitest";
import { findingsLine, toothButtonName, toothName } from "./dentalChartModel";
import { compareLine, numberIn, sessionBadge } from "./specialtyFormModel";

describe("compareLine", () => {
  it("reads the first and the previous value, and which way this one went (lower is better for pain)", () => {
    expect(compareLine([7, 5], 4, true, "جلسة")).toEqual({ text: "كان 7 في أول جلسة، و5 المرة اللي فاتت", trend: "better" });
    expect(compareLine([7, 5], 6, true, "جلسة")?.trend).toBe("worse");
    expect(compareLine([85], 110, false, "جلسة")).toEqual({ text: "كان 85", trend: "better" });
    expect(compareLine([85], 80, false, "زيارة")?.trend).toBe("worse");
    expect(compareLine([3], 3, false, "جلسة")?.trend).toBe("same");
    expect(compareLine([3], null, false, "جلسة")).toEqual({ text: "كان 3", trend: null });
    expect(compareLine([], 3, false, "جلسة")).toBeNull();
  });

  it("finds a number in an earlier answer, a measure row by its label and side", () => {
    const rows = [
      { label: "ثني الركبة", side: "right", value: 85 },
      { label: "ثني الركبة", side: "left", value: 120 },
      { label: "فرد الركبة", side: null, value: null },
    ];
    expect(numberIn(rows, { label: "ثني الركبة", side: "left" })).toBe(120);
    expect(numberIn(rows, { label: "فرد الركبة", side: null })).toBeNull();
    expect(numberIn(rows, { label: "ثني الكتف", side: null })).toBeNull();
    expect(numberIn(7)).toBe(7);
    expect(numberIn("7")).toBeNull();
  });

  it("badges the session count", () => {
    expect(sessionBadge(5, 12)).toBe("جلسة 5 من 12");
  });
});

describe("the dental chart's words", () => {
  it("names a tooth by kind, arch and side", () => {
    expect(toothName("36")).toBe("ضرس أول سفلي شمال");
    expect(toothName("11")).toBe("قاطع أوسط علوي يمين");
    expect(toothName("48")).toBe("ضرس عقل سفلي يمين");
    expect(toothName("64")).toBe("ضرس أول لبني علوي شمال");
  });

  it("says a tooth's number and findings in its button's name, and whether this visit changed it", () => {
    const entries = [{ finding: "caries" as const, surfaces: ["O", "M"] }, { finding: "root_canal" as const }];
    expect(findingsLine(entries)).toBe("تسوس (إطباقي O، أنسي M)، علاج عصب");
    expect(toothButtonName("36", entries, true)).toBe("سن 36: تسوس (إطباقي O، أنسي M)، علاج عصب · اتغيّر في الزيارة دي");
    expect(toothButtonName("11", [], false)).toBe("سن 11: سليم");
  });
});
