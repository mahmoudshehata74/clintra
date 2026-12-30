import { quadrantOf, type ToothEntry } from "../../domain/dentalChart";
import { ToothFinding } from "../../domain/formSchema";
import { specialtyFormStrings as F } from "./strings";

export const FINDING_LABELS: Readonly<Record<ToothFinding, string>> = {
  [ToothFinding.Caries]: F.findingCaries,
  [ToothFinding.Filled]: F.findingFilled,
  [ToothFinding.RootCanal]: F.findingRootCanal,
  [ToothFinding.Crown]: F.findingCrown,
  [ToothFinding.Implant]: F.findingImplant,
  [ToothFinding.ToExtract]: F.findingToExtract,
  [ToothFinding.Missing]: F.findingMissing,
};

export const SURFACE_LABELS: Readonly<Record<string, string>> = {
  O: F.surfaceO,
  M: F.surfaceM,
  D: F.surfaceD,
  B: F.surfaceB,
  L: F.surfaceL,
};

const PERMANENT_KINDS = ["", F.toothCentral, F.toothLateral, F.toothCanine, F.toothPremolar1, F.toothPremolar2, F.toothMolar1, F.toothMolar2, F.toothWisdom];
const PRIMARY_KINDS = ["", F.toothCentral, F.toothLateral, F.toothCanine, F.toothMolar1, F.toothMolar2];

/** "ضرس أول سفلي شمال" (screen 26's caption): the tooth's kind, arch and side, primary teeth marked as such. */
export function toothName(tooth: string): string {
  const quadrant = quadrantOf(tooth);
  const primary = Number(tooth[0]) > 4;
  const kind = (primary ? PRIMARY_KINDS : PERMANENT_KINDS)[Number(tooth[1])];
  const arch = quadrant === 1 || quadrant === 2 ? F.archUpper : F.archLower;
  const side = quadrant === 1 || quadrant === 4 ? F.sideRight : F.sideLeft;
  return [kind, primary ? F.toothPrimaryWord : null, arch, side].filter(Boolean).join(" ");
}

/** One tooth's findings read out: "تسوس (إطباقي O، أنسي M)، علاج عصب", or "سليم". */
export function findingsLine(entries: readonly ToothEntry[]): string {
  if (entries.length === 0) {
    return F.noFindings;
  }
  return entries
    .map((entry) =>
      entry.surfaces && entry.surfaces.length > 0
        ? `${FINDING_LABELS[entry.finding]} (${entry.surfaces.map((surface) => SURFACE_LABELS[surface]).join("، ")})`
        : FINDING_LABELS[entry.finding],
    )
    .join("، ");
}

/** A tooth button's name: its number, its findings, and whether this visit changed it. */
export function toothButtonName(tooth: string, entries: readonly ToothEntry[], changed: boolean): string {
  const name = `${F.toothPrefix} ${tooth}: ${findingsLine(entries)}`;
  return changed ? `${name} · ${F.changedHere}` : name;
}
