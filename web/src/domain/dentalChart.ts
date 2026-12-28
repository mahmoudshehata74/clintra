import { SURFACE_FINDINGS, type ToothFinding } from "./formSchema";

/**
 * The dental chart's layout and data (screen 26, docs/design-phase-2-4.md's
 * P6). FDI numbers, always drawn left to right with the patient's right on
 * the left: the upper row runs 18…11 then 21…28, the lower 48…41 then 31…38;
 * primary teeth 55…51 61…65 and 85…81 71…75.
 */

export interface ToothEntry {
  finding: ToothFinding;
  surfaces?: string[];
}

export interface DentalChart {
  teeth: Record<string, ToothEntry[]>;
}

export const EMPTY_CHART: DentalChart = { teeth: {} };

function run(first: number, count: number, descending: boolean): string[] {
  const numbers = Array.from({ length: count }, (_, index) => String(first + index));
  return descending ? numbers.reverse() : numbers;
}

/** The chart's two rows, as drawn left to right. */
export function chartRows(set: "permanent" | "primary"): { upper: string[]; lower: string[] } {
  return set === "permanent"
    ? { upper: [...run(11, 8, true), ...run(21, 8, false)], lower: [...run(41, 8, true), ...run(31, 8, false)] }
    : { upper: [...run(51, 5, true), ...run(61, 5, false)], lower: [...run(81, 5, true), ...run(71, 5, false)] };
}

/** The FDI quadrant: 1 upper right, 2 upper left, 3 lower left, 4 lower right (primary 5 to 8 map onto them). */
export function quadrantOf(tooth: string): 1 | 2 | 3 | 4 {
  const first = Number(tooth[0]);
  return (((first - 1) % 4) + 1) as 1 | 2 | 3 | 4;
}

/**
 * Where a surface sits on a tooth as drawn: occlusal in the middle; mesial
 * toward the midline (to the right on the patient's right side, drawn on the
 * left; to the left on the patient's left); distal away from it; buccal
 * toward the lips (up on the upper arch, down on the lower); lingual toward
 * the tongue.
 */
export function surfaceSide(tooth: string, surface: string): "center" | "left" | "right" | "top" | "bottom" {
  const quadrant = quadrantOf(tooth);
  const drawnLeft = quadrant === 1 || quadrant === 4;
  const upper = quadrant === 1 || quadrant === 2;
  switch (surface) {
    case "M":
      return drawnLeft ? "right" : "left";
    case "D":
      return drawnLeft ? "left" : "right";
    case "B":
      return upper ? "top" : "bottom";
    case "L":
      return upper ? "bottom" : "top";
    default:
      return "center";
  }
}

/** A tooth's findings with a finding turned on or off; turning one off drops its surfaces. */
export function toggleFinding(chart: DentalChart, tooth: string, finding: ToothFinding): DentalChart {
  const entries = chart.teeth[tooth] ?? [];
  const has = entries.some((entry) => entry.finding === finding);
  const next = has ? entries.filter((entry) => entry.finding !== finding) : [...entries, { finding }];
  return withTooth(chart, tooth, next);
}

/** A surface turned on or off on one of the tooth's surface findings (caries, filled). */
export function toggleSurface(chart: DentalChart, tooth: string, finding: ToothFinding, surface: string): DentalChart {
  if (!SURFACE_FINDINGS.has(finding)) {
    return chart;
  }
  const entries = chart.teeth[tooth] ?? [];
  const next = entries.map((entry) => {
    if (entry.finding !== finding) {
      return entry;
    }
    const surfaces = entry.surfaces ?? [];
    const updated = surfaces.includes(surface) ? surfaces.filter((item) => item !== surface) : [...surfaces, surface];
    return updated.length > 0 ? { finding, surfaces: updated } : { finding };
  });
  return withTooth(chart, tooth, next);
}

/** "امسح علامات السن". */
export function clearTooth(chart: DentalChart, tooth: string): DentalChart {
  return withTooth(chart, tooth, []);
}

function withTooth(chart: DentalChart, tooth: string, entries: ToothEntry[]): DentalChart {
  const teeth = { ...chart.teeth };
  if (entries.length === 0) {
    delete teeth[tooth];
  } else {
    teeth[tooth] = entries;
  }
  return { teeth };
}

/** The teeth whose findings differ between two charts: what this visit changed. */
export function changedTeeth(before: DentalChart, after: DentalChart): Set<string> {
  const teeth = new Set([...Object.keys(before.teeth), ...Object.keys(after.teeth)]);
  return new Set([...teeth].filter((tooth) => JSON.stringify(before.teeth[tooth] ?? []) !== JSON.stringify(after.teeth[tooth] ?? [])));
}

/** The next tooth an arrow key moves to on the drawn chart, staying put at an edge. */
export function moveTooth(set: "permanent" | "primary", tooth: string, key: "ArrowLeft" | "ArrowRight" | "ArrowUp" | "ArrowDown"): string {
  const { upper, lower } = chartRows(set);
  const inUpper = upper.includes(tooth);
  const row = inUpper ? upper : lower;
  const index = row.indexOf(tooth);
  if (index < 0) {
    return tooth;
  }
  if (key === "ArrowLeft") {
    return row[Math.max(0, index - 1)];
  }
  if (key === "ArrowRight") {
    return row[Math.min(row.length - 1, index + 1)];
  }
  return (key === "ArrowUp" ? upper : lower)[index];
}
