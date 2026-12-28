import type { WeeklyLinkSources } from "./weeklyReportModel";
import { useEffect, useState } from "react";
import { createPortal } from "react-dom";
import SlashDate from "../../components/SlashDate";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Card, { CardFooter, CardHead } from "../../components/ui/Card";
import ToggleGroup from "../../components/ui/ToggleGroup";
import { db } from "../../db/database";
import type { Membership } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";
import { formatSlashDayMonth } from "../../domain/slashDate";
import { todayInCairo } from "../../domain/time";
import { PrintClinicBlock, PrintDayLine, PrintFoot, PrintPage, PrintTable, PrintTd, PrintTh } from "../day/PrintPage";
import { withDoctorPrefix } from "../day/doctorName";
import { formatPrintedAt } from "../day/printedAt";
import { usePrintClinic } from "../day/usePrintClinic";
import type { PrintClinicLines } from "../day/printClinic";
import type { DashboardData } from "./dashboardModel";
import { fixedPractitionerId } from "./reportsModel";
import { weeklyStrings as W } from "./strings";
import {
  buildWeeklyReport,
  lastFinishedWeek,
  shiftWeek,
  weeklySummaryText,
  type Delta,
  type WeeklyReport as Report,
  type WeekRange,
} from "./weeklyReportModel";

interface WeeklyReportProps {
  membership: Membership;
}

interface WeeklySource {
  data: DashboardData;
  links: WeeklyLinkSources;
  clinicName: string;
  locationId: string | null;
}

const DELTA_TONE: Record<Delta["tone"], string> = {
  good: "text-eligible",
  bad: "text-danger",
  flat: "text-muted",
};

/** The difference, its colour said in words too for a screen reader. */
function DeltaText({ delta }: { delta: Delta | null }) {
  if (!delta) {
    return <span className="text-muted">{W.noValue}</span>;
  }
  return (
    <span className={`whitespace-nowrap text-[11.5px] font-bold ${DELTA_TONE[delta.tone]}`}>
      {delta.text}
      {delta.tone !== "flat" && <span className="sr-only">{`، ${delta.tone === "good" ? W.srGood : W.srBad}`}</span>}
    </span>
  );
}

/**
 * The weekly report (screen 21, docs/design-phase-2-4.md's P2), the first
 * tab of التقارير: a week (Saturday to Friday, Cairo) against the week before,
 * opening on the last finished one. The owner picks a doctor or all of them;
 * a doctor's own login reads its own rows only. Prints one A4 page and copies
 * a plain summary for WhatsApp, without a patient's name. Everything is
 * computed from what the device holds (weeklyReportModel.ts).
 */
export default function WeeklyReport({ membership }: WeeklyReportProps) {
  const [week, setWeek] = useState<WeekRange>(() => lastFinishedWeek(todayInCairo()));
  const [chosenDoctorId, setChosenDoctorId] = useState("");
  const [copyState, setCopyState] = useState<"copied" | "failed" | null>(null);
  const [printNonce, setPrintNonce] = useState<number | null>(null);
  const fixedDoctorId = fixedPractitionerId(membership);
  const practitionerId = fixedDoctorId ?? (chosenDoctorId === "" ? null : chosenDoctorId);

  const source = useLiveQuery<WeeklySource>(async () => {
    const [patients, visits, invoices, invoiceItems, payments, practitioners, services, organization, devices, links, responses] = await Promise.all([
      db.patients.toArray(),
      db.visits.toArray(),
      db.invoices.toArray(),
      db.invoice_items.toArray(),
      db.payments.toArray(),
      db.practitioners.toArray(),
      db.services.toArray(),
      db.organizations.get(membership.org_id),
      db.device.toArray(),
      db.visit_links.toArray(),
      db.visit_responses.toArray(),
    ]);
    return {
      data: { patients, visits, invoices, invoiceItems, payments, practitioners, services },
      links: { links, responses },
      clinicName: organization?.name ?? "",
      locationId: devices[0]?.location_id ?? null,
    };
  }, [membership.org_id]);

  // Read while the report is on screen: the print goes to paper in its first render, with these lines.
  const clinic = usePrintClinic(source?.locationId ?? "");
  const lastFinished = lastFinishedWeek(todayInCairo());
  const report = source ? buildWeeklyReport(source.data, membership.org_id, week, practitionerId, source.links) : null;
  const doctors = (source?.data.practitioners ?? []).filter((doctor) => doctor.org_id === membership.org_id && doctor.is_active);
  const doctorName = practitionerId ? doctors.find((doctor) => doctor.id === practitionerId)?.full_name ?? null : null;

  // "اتنسخ الملخص" is about the week and doctor it copied: it goes when either changes.
  function showWeek(step: (current: WeekRange) => WeekRange) {
    setWeek(step);
    setCopyState(null);
  }

  async function copy() {
    if (!report || !source) {
      return;
    }
    try {
      await navigator.clipboard.writeText(weeklySummaryText(report, { clinic: source.clinicName, doctor: doctorName ? withDoctorPrefix(doctorName) : null }));
      setCopyState("copied");
    } catch {
      setCopyState("failed");
    }
  }

  return (
    <>
      <Card>
        <section aria-label={W.title}>
          <CardHead title={W.title} level={2} action={<Badge appearance="onDark">{W.weekBadge}</Badge>} />
          {/* `.wk-nav` */}
          <div className="flex flex-wrap items-center gap-2 border-b border-rule bg-field px-[18px] py-3">
            <Button variant="plain" size="sm" className="min-h-11" onClick={() => showWeek((current) => shiftWeek(current, -1))}>
              {W.previousWeek}
            </Button>
            <span className="text-sm font-bold tabular-nums text-text" aria-live="polite">
              <span className="sr-only">{`${W.weekNavLabel} `}</span>
              <WeekDates week={week} />
            </span>
            <Button
              variant="plain"
              size="sm"
              className="min-h-11"
              disabled={week.from >= lastFinished.from}
              onClick={() => showWeek((current) => shiftWeek(current, 1))}
            >
              {W.nextWeek}
            </Button>
            {fixedDoctorId === null && doctors.length > 1 && (
              <div className="flex basis-full flex-wrap items-center gap-2 min-[900px]:ms-auto min-[900px]:basis-auto">
                <span className="text-[11px] font-bold tracking-[0.05em] text-muted">{W.doctorLabel}</span>
                <ToggleGroup
                  variant="chip"
                  label={W.doctorLabel}
                  value={chosenDoctorId}
                  onChange={(doctorId) => {
                    setChosenDoctorId(doctorId);
                    setCopyState(null);
                  }}
                  options={[{ value: "", label: W.allDoctors }, ...doctors.map((doctor) => ({ value: doctor.id, label: withDoctorPrefix(doctor.full_name) }))]}
                />
              </div>
            )}
          </div>
          {!report ? (
            <p className="px-[18px] py-4 text-muted">{W.loadingLabel}</p>
          ) : (
            <>
              <WeeklyTable report={report} />
              <WeeklyBars report={report} />
              <CardFooter count={W.countNote}>
                <Button variant="primary" onClick={() => setPrintNonce(Date.now())}>
                  {W.print}
                </Button>
                <Button variant="secondary" onClick={() => void copy()}>
                  {W.copy}
                </Button>
                {copyState && (
                  <span role="status" className={`text-[12px] font-semibold ${copyState === "copied" ? "text-eligible" : "text-danger"}`}>
                    {copyState === "copied" ? W.copied : W.copyFailed}
                  </span>
                )}
              </CardFooter>
            </>
          )}
        </section>
      </Card>
      {printNonce !== null && report && source && (
        <WeeklyReportPrint
          key={printNonce}
          report={report}
          clinic={clinic}
          doctorName={doctorName}
          onDone={() => setPrintNonce(null)}
        />
      )}
    </>
  );
}

/** "19 / 12 – 25 / 12": each date a right-to-left slash date (components/SlashDate.tsx). */
function WeekDates({ week }: { week: WeekRange }) {
  return (
    <>
      <SlashDate>{formatSlashDayMonth(week.from)}</SlashDate> – <SlashDate>{formatSlashDayMonth(week.to)}</SlashDate>
    </>
  );
}

/** `.wk-tab` above 600px; up to it each row stacks (the design's max-width:600px), so a phone never scrolls sideways. */
function WeeklyTable({ report }: { report: Report }) {
  return (
    <>
      <table className="hidden w-full border-collapse min-[601px]:table">
        <thead>
          <tr>
            {["", W.colThisWeek, W.colPrevious, W.colDelta].map((label, index) => (
              <th key={index} scope="col" className="border-b border-hair bg-field px-[18px] py-2.5 text-start text-[11px] font-semibold text-muted">
                {label === "" ? <span className="sr-only">{W.rowLabelHeading}</span> : label}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {report.rows.map((row) => (
            <tr key={row.key}>
              <th scope="row" className="border-b border-hair px-[18px] py-2.5 text-start text-[13px] font-normal text-text">
                {row.label}
              </th>
              <td className="border-b border-hair px-[18px] py-2.5 text-[14.5px] font-bold tabular-nums text-text">
                {row.current}
                {row.currentNote && (
                  <>
                    {" "}
                    <small className="text-[11px] font-semibold text-muted">{row.currentNote}</small>
                  </>
                )}
              </td>
              <td className="border-b border-hair px-[18px] py-2.5 text-[13px] tabular-nums text-muted">{row.previous}</td>
              <td className="border-b border-hair px-[18px] py-2.5">
                <DeltaText delta={row.delta} />
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      <dl className="min-[601px]:hidden">
        {report.rows.map((row) => (
          <div key={row.key} className="border-b border-hair px-3.5 py-2.5">
            <dt className="text-[13px] text-text">{row.label}</dt>
            <dd className="mt-0.5 text-[12px] text-muted">
              <b className="text-[14.5px] font-bold tabular-nums text-text">{row.current}</b>
              {row.currentNote ? ` ${row.currentNote}` : ""}
              {` · ${W.colPrevious} ${row.previous} · `}
              <DeltaText delta={row.delta} />
            </dd>
          </div>
        ))}
      </dl>
    </>
  );
}

/** `.bars` and `.bars-x`: each day's completed visits against the week before; an empty day keeps its place. */
function WeeklyBars({ report }: { report: Report }) {
  const highest = Math.max(1, ...report.bars.flatMap((bar) => [bar.current, bar.previous]));
  const percent = (count: number) => `${Math.round((count * 100) / highest)}%`;
  return (
    // Narrower padding and gaps on a phone, so seven weekday names fit under their bars.
    <div className="px-3.5 py-4 min-[601px]:px-[18px]">
      <p className="mb-2 text-[11px] font-bold tracking-[0.05em] text-muted">{W.barsCaption}</p>
      <ul className="grid h-[120px] grid-cols-7 items-end gap-1 px-0.5 min-[420px]:gap-2.5 min-[420px]:px-1" aria-label={W.barsCaption}>
        {report.bars.map((bar) => (
          <li key={bar.day} className="flex h-full flex-col justify-end" title={bar.label}>
            <span className="sr-only">{bar.label}</span>
            <div aria-hidden="true" className="grid h-full grid-cols-2 items-end gap-[3px]">
              <i className="block rounded-t-[4px] bg-green" style={{ height: percent(bar.current) }} />
              <i className="block rounded-[4px] bg-rule" style={{ height: percent(bar.previous) }} />
            </div>
          </li>
        ))}
      </ul>
      <div aria-hidden="true" className="grid grid-cols-7 gap-1 px-0.5 pt-1.5 text-center text-[10px] text-muted min-[420px]:gap-2.5 min-[420px]:px-1 min-[420px]:text-[11px]">
        {report.bars.map((bar) => (
          <span key={bar.day} className="truncate">
            {bar.day}
          </span>
        ))}
      </div>
    </div>
  );
}

/**
 * "اطبع التقرير": one A4 page in the shared print language, on the named
 * `@page weekly-report` (index.css), printed once it renders, from a
 * body-level portal as the prescription prints.
 */
function WeeklyReportPrint({
  report,
  clinic,
  doctorName,
  onDone,
}: {
  report: Report;
  clinic: PrintClinicLines;
  doctorName: string | null;
  onDone: () => void;
}) {
  const [printedAt] = useState(() => new Date().toISOString());
  useEffect(() => {
    window.print();
    window.addEventListener("afterprint", onDone);
    return () => window.removeEventListener("afterprint", onDone);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- one print per open; the callback's identity must not reprint.
  }, []);

  // A body-level portal: the page itself is print-hidden (index.css hides #root while this prints).
  return createPortal(
    <div className="weekly-report-print-target hidden print:block">
      <PrintPage>
        <PrintClinicBlock {...clinic} />
        <PrintDayLine>
          {`${W.title} · `}
          <WeekDates week={report.week} />
          {doctorName ? ` · ${withDoctorPrefix(doctorName)}` : ""}
        </PrintDayLine>
        <PrintTable>
          <thead>
            <tr>
              <PrintTh>{W.rowLabelHeading}</PrintTh>
              <PrintTh>{W.colThisWeek}</PrintTh>
              <PrintTh>{W.colPrevious}</PrintTh>
              <PrintTh>{W.colDelta}</PrintTh>
            </tr>
          </thead>
          <tbody>
            {report.rows.map((row) => (
              <tr key={row.key}>
                <PrintTd>{row.label}</PrintTd>
                <PrintTd>{row.currentNote ? `${row.current} ${row.currentNote}` : row.current}</PrintTd>
                <PrintTd>{row.previous}</PrintTd>
                <PrintTd>{row.delta?.text ?? W.noValue}</PrintTd>
              </tr>
            ))}
          </tbody>
        </PrintTable>
        <PrintFoot printedAt={formatPrintedAt(printedAt)} />
      </PrintPage>
    </div>,
    document.body,
  );
}
