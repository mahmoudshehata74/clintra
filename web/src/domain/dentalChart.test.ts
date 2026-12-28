import { describe, expect, it } from "vitest";
import { changedTeeth, chartRows, clearTooth, EMPTY_CHART, moveTooth, quadrantOf, surfaceSide, toggleFinding, toggleSurface } from "./dentalChart";

describe("chartRows", () => {
  it("draws the patient's right on the left: 18…11 21…28 over 48…41 31…38", () => {
    const { upper, lower } = chartRows("permanent");
    expect(upper.join(" ")).toBe("18 17 16 15 14 13 12 11 21 22 23 24 25 26 27 28");
    expect(lower.join(" ")).toBe("48 47 46 45 44 43 42 41 31 32 33 34 35 36 37 38");
  });

  it("draws the primary teeth the same way", () => {
    const { upper, lower } = chartRows("primary");
    expect(upper.join(" ")).toBe("55 54 53 52 51 61 62 63 64 65");
    expect(lower.join(" ")).toBe("85 84 83 82 81 71 72 73 74 75");
  });
});

describe("surfaceSide", () => {
  it.each([
    // Mesial faces the midline in every quadrant.
    ["16", "M", "right"], ["26", "M", "left"], ["36", "M", "left"], ["46", "M", "right"],
    ["16", "D", "left"], ["26", "D", "right"], ["36", "D", "right"], ["46", "D", "left"],
    ["54", "M", "right"], ["64", "M", "left"], ["74", "M", "left"], ["84", "M", "right"],
    // Buccal toward the lips, lingual toward the tongue; occlusal in the middle.
    ["16", "B", "top"], ["36", "B", "bottom"], ["16", "L", "bottom"], ["36", "L", "top"], ["36", "O", "center"],
  ])("tooth %s's %s surface sits %s", (tooth, surface, side) => {
    expect(surfaceSide(tooth, surface)).toBe(side);
  });

  it("knows each tooth's quadrant, primary ones too", () => {
    expect([quadrantOf("18"), quadrantOf("21"), quadrantOf("38"), quadrantOf("41"), quadrantOf("55"), quadrantOf("75")]).toEqual([1, 2, 3, 4, 1, 3]);
  });
});

describe("editing a tooth", () => {
  it("turns findings and surfaces on and off, and clears a tooth", () => {
    let chart = toggleFinding(EMPTY_CHART, "36", "caries");
    chart = toggleSurface(chart, "36", "caries", "O");
    chart = toggleSurface(chart, "36", "caries", "M");
    chart = toggleFinding(chart, "36", "root_canal");
    expect(chart.teeth["36"]).toEqual([{ finding: "caries", surfaces: ["O", "M"] }, { finding: "root_canal" }]);
    // A finding with no surfaces takes none.
    expect(toggleSurface(chart, "36", "root_canal", "O")).toBe(chart);
    chart = toggleSurface(toggleSurface(chart, "36", "caries", "O"), "36", "caries", "M");
    expect(chart.teeth["36"]).toEqual([{ finding: "caries" }, { finding: "root_canal" }]);
    expect(clearTooth(chart, "36")).toEqual(EMPTY_CHART);
  });

  it("marks the teeth this visit changed", () => {
    const before = toggleFinding(EMPTY_CHART, "11", "crown");
    const after = toggleFinding(toggleFinding(before, "36", "filled"), "11", "crown");
    expect([...changedTeeth(before, after)].sort()).toEqual(["11", "36"]);
    expect(changedTeeth(before, before).size).toBe(0);
  });
});

describe("moveTooth", () => {
  it("moves along the drawn row and between the arches, staying at an edge", () => {
    expect(moveTooth("permanent", "11", "ArrowRight")).toBe("21");
    expect(moveTooth("permanent", "11", "ArrowLeft")).toBe("12");
    expect(moveTooth("permanent", "18", "ArrowLeft")).toBe("18");
    expect(moveTooth("permanent", "16", "ArrowDown")).toBe("46");
    expect(moveTooth("permanent", "36", "ArrowUp")).toBe("26");
  });
});
