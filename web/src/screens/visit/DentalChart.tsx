import { useRef, useState, type KeyboardEvent } from "react";
import Button from "../../components/ui/Button";
import ToggleChip from "../../components/ui/ToggleChip";
import ToggleGroup from "../../components/ui/ToggleGroup";
import {
  changedTeeth,
  chartRows,
  clearTooth,
  moveTooth,
  surfaceSide,
  toggleFinding,
  toggleSurface,
  type DentalChart as Chart,
  type ToothEntry,
} from "../../domain/dentalChart";
import { PRIMARY_TEETH, SURFACE_FINDINGS, SURFACES, ToothFinding } from "../../domain/formSchema";
import { FINDING_LABELS, SURFACE_LABELS, toothButtonName, toothName } from "./dentalChartModel";
import { specialtyFormStrings as F } from "./strings";

type ToothSet = "permanent" | "primary";

interface DentalChartProps {
  id: string;
  chart: Chart;
  /** The chart this visit started from: teeth that differ from it are marked. */
  base: Chart;
  /** Every change, as the whole new chart; absent when the chart is read-only. */
  onChange?: (chart: Chart) => void;
}

// screen 26's `.tooth svg` polygons: top, bottom, right, left, centre.
const SIDE_SHAPES = {
  top: "1,1 31,1 22,10 10,10",
  bottom: "1,31 31,31 22,22 10,22",
  right: "31,1 31,31 22,22 22,10",
  left: "1,1 1,31 10,22 10,10",
} as const;

const FILL: Record<string, string> = { [ToothFinding.Caries]: "fill-danger", [ToothFinding.Filled]: "fill-green-2" };

/** Which finding colours each drawn side: a surface finding with no surfaces named colours the whole tooth. */
function sideFills(tooth: string, entries: readonly ToothEntry[]): Record<"top" | "bottom" | "right" | "left" | "center", string | null> {
  const fills: Record<"top" | "bottom" | "right" | "left" | "center", string | null> = { top: null, bottom: null, right: null, left: null, center: null };
  for (const entry of entries) {
    if (!SURFACE_FINDINGS.has(entry.finding)) {
      continue;
    }
    const sides = entry.surfaces && entry.surfaces.length > 0 ? entry.surfaces.map((surface) => surfaceSide(tooth, surface)) : (Object.keys(fills) as (keyof typeof fills)[]);
    for (const side of sides) {
      fills[side] = FILL[entry.finding];
    }
  }
  return fills;
}

function ToothDrawing({ tooth, entries }: { tooth: string; entries: readonly ToothEntry[] }) {
  const fills = sideFills(tooth, entries);
  const has = (finding: ToothFinding) => entries.some((entry) => entry.finding === finding);
  const missing = has(ToothFinding.Missing);
  const surface = (fill: string | null) => `stroke-[1] ${fill ?? (missing ? "fill-field" : "fill-card")} ${missing ? "stroke-rule" : "stroke-faint"}`;
  return (
    <svg viewBox="0 0 32 32" aria-hidden="true" className="mx-auto my-0.5 block size-8">
      {(Object.keys(SIDE_SHAPES) as (keyof typeof SIDE_SHAPES)[]).map((side) => (
        <polygon key={side} points={SIDE_SHAPES[side]} className={surface(fills[side])} />
      ))}
      <rect x="10" y="10" width="12" height="12" className={surface(fills.center)} />
      {has(ToothFinding.RootCanal) && <circle cx="16" cy="16" r="3.2" className="fill-none stroke-copper stroke-[3]" />}
      {has(ToothFinding.Crown) && <rect x="1.5" y="1.5" width="29" height="29" rx="6" className="fill-none stroke-text stroke-[2.4]" />}
      {has(ToothFinding.Implant) && <path d="M16 4V28M11 9H21M11 16H21M11 23H21" className="fill-none stroke-ink-2 stroke-2" />}
      {has(ToothFinding.ToExtract) && <circle cx="16" cy="16" r="13.5" strokeDasharray="4 3" className="fill-none stroke-danger stroke-2" />}
      {missing && <path d="M5 5L27 27M27 5L5 27" className="stroke-muted stroke-[2.4]" />}
    </svg>
  );
}

/**
 * The dental chart (screen 26): FDI numbers, always left to right with the
 * patient's right on the left, so the row is drawn left to right whatever
 * the page's direction. Each tooth is a button named with its number and
 * findings; the arrow keys move between teeth (one tab stop for the chart).
 * The tooth picked opens its findings and, for caries and filled, its
 * surfaces. Teeth this visit changed carry a dot and say so in their name.
 */
export default function DentalChart({ id, chart, base, onChange }: DentalChartProps) {
  const usesPrimary = Object.keys(chart.teeth).length > 0 && Object.keys(chart.teeth).every((tooth) => PRIMARY_TEETH.includes(tooth));
  const [set, setSet] = useState<ToothSet>(usesPrimary ? "primary" : "permanent");
  const rows = chartRows(set);
  const [selected, setSelected] = useState<string | null>(null);
  const [focusTooth, setFocusTooth] = useState<string>(rows.upper[0]);
  const buttons = useRef(new Map<string, HTMLButtonElement>());
  const changed = changedTeeth(base, chart);
  const shownSelected = selected !== null && (rows.upper.includes(selected) || rows.lower.includes(selected)) ? selected : null;
  const tabTooth = shownSelected ?? (rows.upper.includes(focusTooth) || rows.lower.includes(focusTooth) ? focusTooth : rows.upper[0]);

  function onKeyDown(event: KeyboardEvent<HTMLButtonElement>, tooth: string) {
    if (event.key !== "ArrowLeft" && event.key !== "ArrowRight" && event.key !== "ArrowUp" && event.key !== "ArrowDown") {
      return;
    }
    event.preventDefault();
    const next = moveTooth(set, tooth, event.key);
    setFocusTooth(next);
    buttons.current.get(next)?.focus();
  }

  function row(teeth: string[], lower: boolean) {
    return (
      <div className="grid grid-cols-[repeat(var(--teeth),minmax(0,1fr))] gap-1" style={{ ["--teeth" as string]: teeth.length }}>
        {teeth.map((tooth, index) => {
          const entries = chart.teeth[tooth] ?? [];
          const number = <span className="text-[11px] font-bold text-muted tabular-nums">{tooth}</span>;
          return (
            <button
              key={tooth}
              ref={(element) => {
                if (element) buttons.current.set(tooth, element);
                else buttons.current.delete(tooth);
              }}
              type="button"
              tabIndex={tooth === tabTooth ? 0 : -1}
              aria-pressed={tooth === shownSelected}
              aria-label={toothButtonName(tooth, entries, changed.has(tooth))}
              onClick={() => {
                setSelected(tooth === shownSelected ? null : tooth);
                setFocusTooth(tooth);
              }}
              onKeyDown={(event) => onKeyDown(event, tooth)}
              className={`relative min-h-11 cursor-pointer appearance-none rounded-control border-[1.5px] bg-transparent px-0 py-1 text-center font-[inherit] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green ${
                tooth === shownSelected ? "border-green bg-green-wash" : "border-transparent"
              } ${index === teeth.length / 2 ? "ms-[-2px] border-s-2 border-s-rule ps-1" : ""}`}
            >
              {!lower && number}
              <ToothDrawing tooth={tooth} entries={entries} />
              {lower && number}
              {changed.has(tooth) && <span aria-hidden="true" className="absolute end-1 top-1 size-1.5 rounded-full bg-copper" />}
            </button>
          );
        })}
      </div>
    );
  }

  const entries = shownSelected ? (chart.teeth[shownSelected] ?? []) : [];
  const surfaceFindings = entries.filter((entry) => SURFACE_FINDINGS.has(entry.finding));

  return (
    <div className="flex flex-col gap-2.5">
      <div className="flex justify-center">
        <ToggleGroup
          variant="chip"
          label={F.chartSet}
          value={set}
          onChange={(next) => {
            setSet(next);
            setSelected(null);
          }}
          options={[
            { value: "permanent", label: F.permanent },
            { value: "primary", label: F.primary },
          ]}
        />
      </div>
      {/* `.teeth`: the one sideways scroller allowed on a page. */}
      <div role="group" aria-label={F.chartLabel} id={id} data-scroll-x dir="ltr" className="overflow-x-auto pb-0.5 pt-1">
        <div className="mx-auto flex min-w-[640px] max-w-[760px] flex-col gap-1.5">
          {row(rows.upper, false)}
          {row(rows.lower, true)}
          <div className="mt-1 flex justify-between text-[11px] text-muted">
            <span>{F.patientRight}</span>
            <span>{F.patientLeft}</span>
          </div>
        </div>
      </div>
      <ul className="flex flex-wrap justify-center gap-x-3.5 gap-y-1 text-[11.5px] text-muted" aria-label={F.findingsHeading}>
        <li><i aria-hidden="true" className="me-1 inline-block size-3 rounded-[3px] bg-danger align-[-2px]" />{F.findingCaries}</li>
        <li><i aria-hidden="true" className="me-1 inline-block size-3 rounded-[3px] bg-green-2 align-[-2px]" />{F.findingFilled}</li>
        <li><i aria-hidden="true" className="me-1 inline-block size-3 rounded-full border-[3px] border-copper align-[-2px]" />{F.findingRootCanal}</li>
        <li><i aria-hidden="true" className="me-1 inline-block size-3 rounded-[3px] border-[2.4px] border-text align-[-2px]" />{F.findingCrown}</li>
        <li><i aria-hidden="true" className="me-1 inline-block size-3 rounded-full border-2 border-dashed border-danger align-[-2px]" />{F.findingToExtract}</li>
        <li><span aria-hidden="true">✕ </span>{F.findingMissing}</li>
        <li><span aria-hidden="true" className="me-1 inline-block size-1.5 rounded-full bg-copper align-middle" />{F.changedHere}</li>
      </ul>
      {shownSelected && (
        // `.t-edit`
        <div className="rounded-card border border-green-line bg-green-wash px-4 py-3.5">
          <div className="mb-2.5 flex items-center gap-2.5">
            <b className="tabular-nums">
              {F.toothPrefix} {shownSelected}
            </b>
            <span className="text-xs text-muted">{toothName(shownSelected)}</span>
            {onChange && (
              <Button variant="plain" size="sm" className="ms-auto min-h-11" disabled={entries.length === 0} onClick={() => onChange(clearTooth(chart, shownSelected))}>
                {F.clearTooth}
              </Button>
            )}
          </div>
          <div role="group" aria-label={`${F.findingsHeading} ${F.toothPrefix} ${shownSelected}`} className="flex flex-wrap gap-1.5">
            {Object.values(ToothFinding).map((finding) => (
              <ToggleChip
                key={finding}
                variant="chip"
                pressed={entries.some((entry) => entry.finding === finding)}
                disabled={!onChange}
                onClick={() => onChange?.(toggleFinding(chart, shownSelected, finding))}
              >
                {FINDING_LABELS[finding]}
              </ToggleChip>
            ))}
          </div>
          {surfaceFindings.map((entry) => {
            const heading = surfaceFindings.length > 1 ? `${F.surface} · ${FINDING_LABELS[entry.finding]}` : F.surface;
            return (
              <div key={entry.finding} role="group" aria-label={`${heading} ${F.toothPrefix} ${shownSelected}`}>
                <div className="mb-1.5 mt-3 text-xs text-muted">{heading}</div>
                <div className="flex flex-wrap gap-1.5">
                  {SURFACES.map((surface) => (
                    <ToggleChip
                      key={surface}
                      variant="chip"
                      pressed={entry.surfaces?.includes(surface) ?? false}
                      disabled={!onChange}
                      onClick={() => onChange?.(toggleSurface(chart, shownSelected, entry.finding, surface))}
                    >
                      {SURFACE_LABELS[surface]}
                    </ToggleChip>
                  ))}
                </div>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}
