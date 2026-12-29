import type { VisitLink, VisitResponse } from "../../db/types";
import { latestResponses } from "../../domain/visitResponses";
import { arabicCount, type ArabicCountForms } from "../../domain/arabicText";
import { computeMedianConsultMinutes, computeRoundedMedian } from "../../domain/consultStats";
import { formatSlashDayMonth } from "../../domain/slashDate";
import { addDaysToClinicDay, weekdayOf, type ClinicDay } from "../../domain/time";
import { VisitStatus } from "../../domain/visitStatus";
import { formatMoneyAmount } from "../money";
import type { Piastres } from "../../domain/money";
import { buildDashboardRange, type DashboardData } from "./dashboardModel";
import { weeklyStrings as W } from "./strings";

// The weekly report (screen 21, docs/design-phase-2-4.md's P2): one week,
// Saturday to Friday in Cairo, against the week before. Pure — the caller
// reads the rows and the clock. Collected, new patients and the no-show rate
// are the dashboard's own counts for the week (buildDashboardRange).

export interface WeekRange {
  /** Saturday. */
  from: ClinicDay;
  /** Friday. */
  to: ClinicDay;
}

/** A week's no-show rate shows as a percentage only from this many completed or missed visits. */
export const MIN_RATE_VISITS = 5;

/** The week (Saturday to Friday) a clinic day falls in. */
export function weekOf(day: ClinicDay): WeekRange {
  // weekdayOf: 0 = Sunday .. 6 = Saturday; days back to Saturday.
  const back = (weekdayOf(day) + 1) % 7;
  const from = addDaysToClinicDay(day, -back);
  return { from, to: addDaysToClinicDay(from, 6) };
}

/** The last week that has fully ended by `today`: the report's first week. */
export function lastFinishedWeek(today: ClinicDay): WeekRange {
  return weekOf(addDaysToClinicDay(today, -7));
}

export function shiftWeek(week: WeekRange, weeks: number): WeekRange {
  return weekOf(addDaysToClinicDay(week.from, weeks * 7));
}

export interface WeekFigures {
  completed: number;
  noShows: number;
  cancellations: number;
  newPatients: number;
  patientsSeen: number;
  collected: Piastres;
  /** Median minutes from arrival to being called in; null without one. */
  waitMinutes: number | null;
  /** Median consultation minutes (domain/consultStats.ts); null without one. */
  consultMinutes: number | null;
  /** Completed visits per day, Saturday first. */
  perDay: number[];
}

/** One week's figures, for the organization, or one doctor's rows when `practitionerId` is set. */
export function weekFigures(data: DashboardData, orgId: string, week: WeekRange, practitionerId: string | null): WeekFigures {
  const summary = buildDashboardRange(data, orgId, week.from, week.to, "day", practitionerId);
  const visits = data.visits.filter(
    (visit) =>
      visit.org_id === orgId &&
      visit.visit_date >= week.from &&
      visit.visit_date <= week.to &&
      (practitionerId === null || visit.practitioner_id === practitionerId),
  );
  const perDay = [0, 0, 0, 0, 0, 0, 0];
  for (const visit of visits) {
    if (visit.status === VisitStatus.Completed) {
      perDay[(weekdayOf(visit.visit_date) + 1) % 7]++;
    }
  }
  const waits = visits
    .filter((visit) => visit.arrived_at !== null && visit.started_at !== null)
    .map((visit) => (new Date(visit.started_at!).getTime() - new Date(visit.arrived_at!).getTime()) / 60_000)
    .filter((minutes) => minutes >= 0);
  return {
    completed: summary.completedVisits,
    noShows: summary.noShows,
    cancellations: visits.filter((visit) => visit.status === VisitStatus.Cancelled).length,
    newPatients: summary.newPatients,
    patientsSeen: summary.patientsSeen,
    collected: summary.collected as Piastres,
    waitMinutes: computeRoundedMedian(waits),
    consultMinutes: computeMedianConsultMinutes(visits),
    perDay,
  };
}

/** The no-show rate as the dashboard rounds it, or null under MIN_RATE_VISITS completed or missed visits. */
export function noShowPercent(figures: Pick<WeekFigures, "completed" | "noShows">): number | null {
  const due = figures.completed + figures.noShows;
  return due < MIN_RATE_VISITS ? null : Math.round((figures.noShows * 100) / due);
}

export type DeltaTone = "good" | "bad" | "flat";

export interface Delta {
  text: string;
  tone: DeltaTone;
}

export interface WeeklyRow {
  key: "no_show" | "completed" | "cancellations" | "new_patients" | "collected" | "wait" | "consult" | "link_confirmed";
  label: string;
  current: string;
  /** The current value's count in brackets, beside a percentage: "(5 من 57)". */
  currentNote: string | null;
  previous: string;
  /** Null where there is nothing to compare: a missing value, or a rate under MIN_RATE_VISITS. */
  delta: Delta | null;
}

export interface WeeklyBar {
  /** "السبت". */
  day: string;
  current: number;
  previous: number;
  /** The text alternative: "السبت: 9، وقبله 8". */
  label: string;
}

export interface WeeklyReport {
  week: WeekRange;
  previousWeek: WeekRange;
  rows: WeeklyRow[];
  bars: WeeklyBar[];
  current: WeekFigures;
  previous: WeekFigures;
}

const POINT_FORMS: ArabicCountForms = { one: W.pointOne, two: W.pointTwo, few: W.pointFew, many: W.pointMany };
const MINUTE_FORMS: ArabicCountForms = { one: W.minuteOne, two: W.minuteTwo, few: W.minuteFew, many: W.minuteMany };

function counted(count: number, forms: ArabicCountForms): string {
  const { numeral, words } = arabicCount(count, forms);
  return numeral === null ? words : `${numeral} ${words}`;
}

/** "زادت 5" / "قلت 1": the verb by direction, the amount as given; "زي ما هو" when nothing changed. */
function delta(diff: number, verbs: { up: string; down: string }, amount: string, upIsGood: boolean | null): Delta {
  if (diff === 0) {
    return { text: W.deltaSame, tone: "flat" };
  }
  const up = diff > 0;
  const tone: DeltaTone = upIsGood === null ? "flat" : up === upIsGood ? "good" : "bad";
  return { text: `${up ? verbs.up : verbs.down} ${amount}`, tone };
}

function minutesText(minutes: number | null): string {
  return minutes === null ? W.noValue : counted(minutes, MINUTE_FORMS);
}

function money(piastres: number): string {
  return `${formatMoneyAmount(piastres as Piastres)} ${W.currency}`;
}

function rateText(figures: WeekFigures): { text: string; note: string | null } {
  const percent = noShowPercent(figures);
  const counts = `${figures.noShows} ${W.of} ${figures.completed + figures.noShows}`;
  return percent === null ? { text: counts, note: null } : { text: `${percent}%`, note: `(${counts})` };
}

/** A message's confirmation links and the answers to them (P9), for the "أكّدوا من اللينك" row. */
export interface WeeklyLinkSources {
  links: readonly Pick<VisitLink, "visit_id">[];
  responses: readonly Pick<VisitResponse, "visit_id" | "response" | "created_at" | "id">[];
}

/** The week's visits that had a link, and how many of them answered "هاجي" last. */
function linkFigures(data: DashboardData, orgId: string, week: WeekRange, practitionerId: string | null, sources: WeeklyLinkSources) {
  const linked = new Set(sources.links.map((link) => link.visit_id));
  const latest = latestResponses(sources.responses, new Map(data.visits.map((visit) => [visit.id, visit.created_at])));
  const visits = data.visits.filter((visit) => visit.org_id === orgId && visit.visit_date >= week.from && visit.visit_date <= week.to
    && (practitionerId === null || visit.practitioner_id === practitionerId) && linked.has(visit.id));
  return { linked: visits.length, confirmed: visits.filter((visit) => {
    // "أنا في الطريق" on the day is a confirmation too.
    const answer = latest.get(visit.id);
    return answer === "coming" || answer === "on_way";
  }).length };
}

/** The report for `week` against the week before it. */
export function buildWeeklyReport(data: DashboardData, orgId: string, week: WeekRange, practitionerId: string | null,
  links?: WeeklyLinkSources): WeeklyReport {
  const previousWeek = shiftWeek(week, -1);
  const current = weekFigures(data, orgId, week, practitionerId);
  const previous = weekFigures(data, orgId, previousWeek, practitionerId);

  const currentRate = rateText(current);
  const previousRate = rateText(previous);
  const ratePoints = (() => {
    const now = noShowPercent(current);
    const before = noShowPercent(previous);
    if (now === null || before === null) {
      return null;
    }
    const diff = now - before;
    return delta(diff, { up: W.feminineUp, down: W.feminineDown }, counted(Math.abs(diff), POINT_FORMS), false);
  })();

  const minutesDelta = (now: number | null, before: number | null, upIsGood: boolean | null): Delta | null =>
    now === null || before === null ? null : delta(now - before, { up: W.masculineUp, down: W.masculineDown }, counted(Math.abs(now - before), MINUTE_FORMS), upIsGood);

  const rows: WeeklyRow[] = [
    {
      key: "no_show",
      label: W.rowNoShow,
      current: currentRate.text,
      currentNote: currentRate.note,
      previous: previousRate.note === null ? previousRate.text : `${previousRate.text} ${previousRate.note}`,
      delta: ratePoints,
    },
    {
      key: "completed",
      label: W.rowCompleted,
      current: String(current.completed),
      currentNote: null,
      previous: String(previous.completed),
      delta: delta(current.completed - previous.completed, { up: W.feminineUp, down: W.feminineDownLess }, String(Math.abs(current.completed - previous.completed)), true),
    },
    {
      key: "cancellations",
      label: W.rowCancellations,
      current: String(current.cancellations),
      currentNote: null,
      previous: String(previous.cancellations),
      delta: delta(current.cancellations - previous.cancellations, { up: W.feminineUp, down: W.feminineDownLess }, String(Math.abs(current.cancellations - previous.cancellations)), false),
    },
    {
      key: "new_patients",
      label: W.rowNewPatients,
      current: `${current.newPatients} ${W.of} ${current.patientsSeen}`,
      currentNote: null,
      previous: `${previous.newPatients} ${W.of} ${previous.patientsSeen}`,
      delta: delta(current.newPatients - previous.newPatients, { up: W.pluralUp, down: W.pluralDown }, String(Math.abs(current.newPatients - previous.newPatients)), true),
    },
    {
      key: "collected",
      label: W.rowCollected,
      current: money(current.collected),
      currentNote: null,
      previous: money(previous.collected),
      delta: delta(current.collected - previous.collected, { up: W.masculineUp, down: W.masculineDown }, formatMoneyAmount(Math.abs(current.collected - previous.collected) as Piastres), true),
    },
    {
      key: "wait",
      label: W.rowWait,
      current: minutesText(current.waitMinutes),
      currentNote: null,
      previous: minutesText(previous.waitMinutes),
      delta: minutesDelta(current.waitMinutes, previous.waitMinutes, false),
    },
    {
      key: "consult",
      label: W.rowConsult,
      current: minutesText(current.consultMinutes),
      currentNote: null,
      previous: minutesText(previous.consultMinutes),
      delta: minutesDelta(current.consultMinutes, previous.consultMinutes, null),
    },
  ];
  // Only in weeks that had links (P9).
  const linksNow = links ? linkFigures(data, orgId, week, practitionerId, links) : null;
  if (links && linksNow && linksNow.linked > 0) {
    const linksBefore = linkFigures(data, orgId, previousWeek, practitionerId, links);
    rows.push({
      key: "link_confirmed",
      label: W.rowLinkConfirmed,
      current: `${linksNow.confirmed} ${W.of} ${linksNow.linked}`,
      currentNote: null,
      previous: linksBefore.linked > 0 ? `${linksBefore.confirmed} ${W.of} ${linksBefore.linked}` : W.noValue,
      delta: linksBefore.linked > 0
        ? delta(linksNow.confirmed - linksBefore.confirmed, { up: W.pluralUp, down: W.pluralDown }, String(Math.abs(linksNow.confirmed - linksBefore.confirmed)), true)
        : null,
    });
  }

  const bars = W.weekdays.map((day, index) => ({
    day,
    current: current.perDay[index],
    previous: previous.perDay[index],
    label: `${day}: ${current.perDay[index]}${W.barBefore} ${previous.perDay[index]}`,
  }));

  return { week, previousWeek, rows, bars, current, previous };
}

/** "19 / 12 – 25 / 12". */
export function weekLabel(week: WeekRange): string {
  return `${formatSlashDayMonth(week.from)} – ${formatSlashDayMonth(week.to)}`;
}

/**
 * The summary copied for WhatsApp ("انسخ الملخص لواتساب"): plain Arabic text,
 * one line per row with its change, and no patient's name.
 */
export function weeklySummaryText(report: WeeklyReport, heading: { clinic: string; doctor: string | null }): string {
  const lines = [
    `${W.title} · ${heading.clinic}${heading.doctor ? ` · ${heading.doctor}` : ""}`,
    `${W.weekPrefix} ${weekLabel(report.week)}`,
    ...report.rows.map((row) => {
      const value = row.currentNote ? `${row.current} ${row.currentNote}` : row.current;
      return `${row.label}: ${value}${row.delta ? ` (${row.delta.text})` : ""}`;
    }),
  ];
  return lines.join("\n");
}
