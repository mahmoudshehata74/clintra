import { db } from "../../db/database";
import { loadPrevisitSummary } from "../../db/previsit";
import { previsitStrings } from "../../domain/previsitSummary";
import type { Visit } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";

interface PrevisitSummaryCardProps {
  visit: Pick<Visit, "id" | "patient_id" | "practitioner_id" | "visit_date">;
  /** "افتحه" on a new attachment's line; absent where there is nothing to open it in. */
  onOpenAttachments?: () => void;
  /** A smaller frame inside the doctor's day's next-patient brief. */
  compact?: boolean;
}

/**
 * `.pre` (screen 23): "اللي اتغيّر من آخر زيارة (24 / 8)" and its lines —
 * facts from the record, never a suggestion (domain/previsitSummary.ts).
 * Nothing on a first visit or when nothing changed. Shown by its callers
 * to who reads clinical content only.
 */
export default function PrevisitSummaryCard({ visit, onOpenAttachments, compact = false }: PrevisitSummaryCardProps) {
  const summary = useLiveQuery(() => loadPrevisitSummary(db, visit), [visit.id, visit.patient_id, visit.practitioner_id, visit.visit_date]);
  if (!summary || summary.lines.length === 0) {
    return null;
  }
  return (
    // `.pre`: green wash and line, each item under a dashed rule. The values read in the page's own direction (the
    // arrow points from the old value to the new one as Arabic reads; a drug's Latin name keeps its own run).
    <section aria-label={summary.heading} className={`rounded-card border border-green-line bg-green-wash ${compact ? "mt-3 px-3 py-2.5" : "px-4 py-3"}`}>
      <div className="text-[10.5px] font-bold uppercase tracking-[0.05em] text-muted">{summary.heading}</div>
      <ul className="mt-1.5 text-[12.5px] text-text">
        {summary.lines.map((line, index) => (
          <li key={`${line.kind}-${index}`} className="flex flex-wrap items-baseline gap-x-2 border-b border-dashed border-green-line py-[5px] last:border-b-0">
            {/* A real space between label and value, so the line reads (and is read aloud) as one phrase. */}
            <b className="font-bold">{line.label}</b>{" "}
            <span className="tabular-nums">{line.value}</span>
            {line.kind === "attachment" && onOpenAttachments && (
              <button
                type="button"
                aria-label={`${previsitStrings.openAttachment} ${line.value}`}
                onClick={onOpenAttachments}
                className="min-h-11 cursor-pointer appearance-none rounded-control border border-rule bg-card px-2 font-[inherit] text-[11.5px] font-semibold text-muted hover:text-green focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green"
              >
                {previsitStrings.openAttachment}
              </button>
            )}
          </li>
        ))}
      </ul>
    </section>
  );
}
