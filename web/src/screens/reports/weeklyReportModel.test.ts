import { describe, expect, it } from "vitest";
import { InvoiceStatus, PaymentMethod, type Invoice, type Payment, type Visit } from "../../db/types";
import type { Piastres } from "../../domain/money";
import { cairoInstant, type ClinicDay } from "../../domain/time";
import { VisitSource } from "../../domain/visitSource";
import { VisitStatus } from "../../domain/visitStatus";
import { buildDashboardRange, type DashboardData } from "./dashboardModel";
import {
  buildWeeklyReport,
  lastFinishedWeek,
  noShowPercent,
  shiftWeek,
  weekFigures,
  weekLabel,
  weekOf,
  weeklySummaryText,
} from "./weeklyReportModel";

let sequence = 0;
function visit(day: ClinicDay, status: Visit["status"], overrides: Partial<Visit> = {}): Visit {
  sequence++;
  return {
    id: `v-${sequence}`, org_id: "org-1", location_id: "loc-1", practitioner_id: "doc-1", patient_id: `p-${sequence}`,
    service_id: null, care_plan_item_id: null, visit_date: day, position: sequence, scheduled_at: null, status,
    is_overbooked: false, source: VisitSource.Phone, arrived_at: null, started_at: null, ended_at: null, cancel_reason: null,
    rescheduled_from: null, created_by: "m-1", created_at: cairoInstant(day, "08:00"), note: null, rev: 1, ...overrides,
  };
}

function data(overrides: Partial<DashboardData>): DashboardData {
  return { patients: [], visits: [], invoices: [], invoiceItems: [], payments: [], practitioners: [], services: [], ...overrides };
}

describe("weeks", () => {
  it("run Saturday to Friday, whatever day they are asked about", () => {
    expect(weekOf("2026-12-19")).toEqual({ from: "2026-12-19", to: "2026-12-25" });
    expect(weekOf("2026-12-25")).toEqual({ from: "2026-12-19", to: "2026-12-25" });
    expect(weekOf("2026-12-27")).toEqual({ from: "2026-12-26", to: "2027-01-01" });
  });

  it("open on the last finished week: Saturday's report is the week that ended the day before", () => {
    expect(lastFinishedWeek("2026-12-26")).toEqual({ from: "2026-12-19", to: "2026-12-25" });
    expect(lastFinishedWeek("2027-01-01")).toEqual({ from: "2026-12-19", to: "2026-12-25" });
    expect(lastFinishedWeek("2027-01-02")).toEqual({ from: "2026-12-26", to: "2027-01-01" });
  });

  it("step across month and year ends, and read as slash dates", () => {
    expect(shiftWeek({ from: "2026-12-26", to: "2027-01-01" }, -1)).toEqual({ from: "2026-12-19", to: "2026-12-25" });
    expect(shiftWeek({ from: "2026-02-21", to: "2026-02-27" }, 1)).toEqual({ from: "2026-02-28", to: "2026-03-06" });
    expect(weekLabel({ from: "2026-12-26", to: "2027-01-01" })).toBe("26 / 12 – 1 / 1");
  });
});

describe("weekFigures", () => {
  const week = { from: "2026-12-19", to: "2026-12-25" };

  it("counts only the week's days, by clinic day: 00:10 on Saturday is last Friday's, 00:00 the next Saturday is this Friday's", () => {
    const invoice: Invoice = {
      id: "inv-1", org_id: "org-1", location_id: "loc-1", number: 1, issued_year: 2026, series: 1, patient_id: "p-1",
      practitioner_id: "doc-1", visit_id: null, total: 50000 as Piastres, paid: 50000 as Piastres, status: InvoiceStatus.Paid,
      issued_at: cairoInstant("2026-12-18", "23:00"), rev: 1,
    };
    const payment = (id: string, day: ClinicDay, time: string, amount: number): Payment => ({
      id, invoice_id: "inv-1", location_id: "loc-1", amount: amount as Piastres, method: PaymentMethod.Cash, receipt_number: id,
      series: 1, note: null, after_close: false, created_by: "m-1", created_at: cairoInstant(day, time), rev: 1,
    });
    const figures = weekFigures(
      data({
        invoices: [invoice],
        payments: [
          payment("a", "2026-12-18", "23:59", 10000),
          payment("b", "2026-12-19", "00:10", 1000),
          payment("c", "2026-12-19", "06:00", 20000),
          payment("d", "2026-12-26", "00:00", 40000),
          payment("e", "2026-12-26", "06:00", 3000),
        ],
        visits: [visit("2026-12-18", VisitStatus.Completed), visit("2026-12-19", VisitStatus.Completed), visit("2026-12-26", VisitStatus.Completed)],
      }),
      "org-1",
      week,
      null,
    );
    expect(figures.collected).toBe(60000);
    expect(figures.completed).toBe(1);
    expect(figures.perDay).toEqual([1, 0, 0, 0, 0, 0, 0]);
  });

  it("matches the dashboard's own collected, new patients and no-show rate for the same days", () => {
    const visits = [
      visit("2026-12-01", VisitStatus.Completed, { patient_id: "returning" }),
      visit("2026-12-20", VisitStatus.Completed, { patient_id: "returning" }),
      visit("2026-12-21", VisitStatus.Completed, { patient_id: "new" }),
      visit("2026-12-22", VisitStatus.NoShow),
      visit("2026-12-23", VisitStatus.Cancelled),
    ];
    const invoices: Invoice[] = [{
      id: "inv-1", org_id: "org-1", location_id: "loc-1", number: 1, issued_year: 2026, series: 1, patient_id: "new",
      practitioner_id: "doc-1", visit_id: null, total: 30000 as Piastres, paid: 30000 as Piastres, status: InvoiceStatus.Paid,
      issued_at: cairoInstant("2026-12-21", "11:00"), rev: 1,
    }];
    const payments: Payment[] = [{
      id: "pay-1", invoice_id: "inv-1", location_id: "loc-1", amount: 30000 as Piastres, method: PaymentMethod.Cash, receipt_number: "1",
      series: 1, note: null, after_close: false, created_by: "m-1", created_at: cairoInstant("2026-12-21", "11:00"), rev: 1,
    }];
    const rows = data({ visits, invoices, payments });
    const figures = weekFigures(rows, "org-1", week, null);
    expect(figures).toMatchObject({ completed: 2, noShows: 1, cancellations: 1, newPatients: 1, patientsSeen: 2, collected: 30000 });
    // Field by field against the dashboard's own range over the same days.
    const dashboard = buildDashboardRange(rows, "org-1", week.from, week.to, "day");
    expect([figures.completed, figures.noShows, figures.newPatients, figures.patientsSeen, figures.collected]).toEqual([
      dashboard.completedVisits, dashboard.noShows, dashboard.newPatients, dashboard.patientsSeen, dashboard.collected,
    ]);
    expect(noShowPercent(figures)).toBeNull();
    expect(dashboard.noShowRate).toBe(Math.round((1 * 100) / 3));
  });

  it("takes the median wait from arrival to being called in, and the median consultation", () => {
    const at = (time: string) => cairoInstant("2026-12-21", time);
    const visits = [
      visit("2026-12-21", VisitStatus.Completed, { arrived_at: at("09:00"), started_at: at("09:10"), ended_at: at("09:22") }),
      visit("2026-12-21", VisitStatus.Completed, { arrived_at: at("09:05"), started_at: at("09:35"), ended_at: at("09:45") }),
      visit("2026-12-21", VisitStatus.InRoom, { arrived_at: at("10:00"), started_at: at("10:20") }),
      visit("2026-12-21", VisitStatus.Arrived, { arrived_at: at("10:30") }),
    ];
    const figures = weekFigures(data({ visits }), "org-1", week, null);
    expect(figures.waitMinutes).toBe(20);
    expect(figures.consultMinutes).toBe(11);
  });

  it("keeps one doctor's rows only when a doctor is chosen", () => {
    const visits = [visit("2026-12-21", VisitStatus.Completed), visit("2026-12-21", VisitStatus.Completed, { practitioner_id: "doc-2" })];
    expect(weekFigures(data({ visits }), "org-1", week, "doc-2").completed).toBe(1);
    expect(weekFigures(data({ visits }), "org-1", week, null).completed).toBe(2);
  });
});

describe("noShowPercent", () => {
  it("is a percentage only from five completed or missed visits", () => {
    expect(noShowPercent({ completed: 3, noShows: 1 })).toBeNull();
    expect(noShowPercent({ completed: 52, noShows: 5 })).toBe(9);
    expect(noShowPercent({ completed: 0, noShows: 0 })).toBeNull();
  });
});

describe("buildWeeklyReport", () => {
  const week = { from: "2026-12-19", to: "2026-12-25" };
  const many = (day: ClinicDay, status: Visit["status"], count: number) => Array.from({ length: count }, () => visit(day, status));

  it("says each difference in words, with points for the rate and good or bad by what is better", () => {
    const report = buildWeeklyReport(
      data({
        visits: [
          // This week: 52 completed, 5 missed, 5 cancelled. The week before: 47, 8, 6.
          ...many("2026-12-20", VisitStatus.Completed, 52), ...many("2026-12-21", VisitStatus.NoShow, 5), ...many("2026-12-22", VisitStatus.Cancelled, 5),
          ...many("2026-12-13", VisitStatus.Completed, 47), ...many("2026-12-14", VisitStatus.NoShow, 8), ...many("2026-12-15", VisitStatus.Cancelled, 6),
        ],
      }),
      "org-1",
      week,
      null,
    );
    const row = (key: string) => report.rows.find((candidate) => candidate.key === key)!;
    expect(row("no_show")).toMatchObject({ current: "9%", currentNote: "(5 من 57)", previous: "15% (8 من 55)", delta: { text: "نزلت 6 نقط", tone: "good" } });
    expect(row("completed")).toMatchObject({ current: "52", previous: "47", delta: { text: "زادت 5", tone: "good" } });
    expect(row("cancellations")).toMatchObject({ delta: { text: "قلت 1", tone: "good" } });
    expect(row("new_patients").current).toBe("52 من 52");
    expect(row("collected")).toMatchObject({ current: "0 ج.م", delta: { text: "زي ما هو", tone: "flat" } });
    expect(row("wait")).toMatchObject({ current: "—", delta: null });
  });

  it("shows only the counts, and no difference, under five completed or missed visits", () => {
    const report = buildWeeklyReport(
      data({ visits: [...many("2026-12-20", VisitStatus.Completed, 2), ...many("2026-12-21", VisitStatus.NoShow, 2), ...many("2026-12-13", VisitStatus.Completed, 10)] }),
      "org-1",
      week,
      null,
    );
    expect(report.rows[0]).toMatchObject({ current: "2 من 4", currentNote: null, previous: "0% (0 من 10)", delta: null });
  });

  it("says more waiting is bad, and a longer consultation neither", () => {
    const at = (day: ClinicDay, time: string) => cairoInstant(day, time);
    const timed = (day: ClinicDay, wait: number, length: number) =>
      visit(day, VisitStatus.Completed, {
        arrived_at: at(day, "09:00"),
        started_at: new Date(new Date(at(day, "09:00")).getTime() + wait * 60_000).toISOString(),
        ended_at: new Date(new Date(at(day, "09:00")).getTime() + (wait + length) * 60_000).toISOString(),
      });
    const report = buildWeeklyReport(data({ visits: [timed("2026-12-20", 28, 14), timed("2026-12-13", 21, 12)] }), "org-1", week, null);
    const row = (key: string) => report.rows.find((candidate) => candidate.key === key)!;
    expect(row("wait")).toMatchObject({ current: "28 دقيقة", previous: "21 دقيقة", delta: { text: "زاد 7 دقايق", tone: "bad" } });
    expect(row("consult")).toMatchObject({ delta: { text: "زاد دقيقتين", tone: "flat" } });
  });

  it("keeps every day's bar in place, empty days included, each with its text", () => {
    const report = buildWeeklyReport(data({ visits: [...many("2026-12-19", VisitStatus.Completed, 9), ...many("2026-12-12", VisitStatus.Completed, 8)] }), "org-1", week, null);
    expect(report.bars.map((bar) => bar.label)).toEqual([
      "السبت: 9، وقبله 8", "الأحد: 0، وقبله 0", "الاتنين: 0، وقبله 0", "التلات: 0، وقبله 0",
      "الأربع: 0، وقبله 0", "الخميس: 0، وقبله 0", "الجمعة: 0، وقبله 0",
    ]);
  });

  it("is empty but whole with no data", () => {
    const report = buildWeeklyReport(data({}), "org-1", week, null);
    expect(report.rows.map((row) => row.current)).toEqual(["0 من 0", "0", "0", "0 من 0", "0 ج.م", "—", "—"]);
    expect(report.rows.every((row) => row.key === "no_show" || row.key === "wait" || row.key === "consult" ? row.delta === null : row.delta?.tone === "flat")).toBe(true);
  });

  it("copies a summary with no patient's name", () => {
    const report = buildWeeklyReport(data({ visits: [visit("2026-12-20", VisitStatus.Completed, { patient_id: "كريم فتحي" })] }), "org-1", week, null);
    const text = weeklySummaryText(report, { clinic: "عيادة النور", doctor: null });
    expect(text.split("\n").slice(0, 2)).toEqual(["التقرير الأسبوعي · عيادة النور", "الأسبوع 19 / 12 – 25 / 12"]);
    expect(text).toContain("زيارات خلصت: 1 (زادت 1)");
    expect(text).not.toContain("كريم");
  });
});

describe("buildWeeklyReport: the link row (P9)", () => {
  const week = { from: "2026-12-19", to: "2026-12-25" } as const;
  it("shows how many of the week's linked visits answered هاجي last, only in a week that had links", () => {
    const a = visit("2026-12-20", VisitStatus.Completed);
    const b = visit("2026-12-21", VisitStatus.Completed);
    const c = visit("2026-12-22", VisitStatus.NoShow);
    const before = visit("2026-12-14", VisitStatus.Completed);
    // Each answer after its visit was booked (an older one belongs to an earlier booking of the slot).
    const links = { links: [a, b, c, before].map((row) => ({ visit_id: row.id })), responses: [
      { id: "1", visit_id: a.id, response: "coming" as const, created_at: "2026-12-20T10:00:00Z" },
      { id: "2", visit_id: b.id, response: "coming" as const, created_at: "2026-12-21T10:00:00Z" },
      { id: "3", visit_id: b.id, response: "postpone" as const, created_at: "2026-12-21T11:00:00Z" },
      { id: "4", visit_id: before.id, response: "coming" as const, created_at: "2026-12-14T11:00:00Z" },
    ] };
    const report = buildWeeklyReport(data({ visits: [a, b, c, before] }), "org-1", week, null, links);
    expect(report.rows.find((row) => row.key === "link_confirmed")).toMatchObject({ label: "أكّدوا من اللينك", current: "1 من 3", previous: "1 من 1" });
    const none = buildWeeklyReport(data({ visits: [a] }), "org-1", week, null, { links: [], responses: [] });
    expect(none.rows.some((row) => row.key === "link_confirmed")).toBe(false);
    expect(buildWeeklyReport(data({ visits: [a] }), "org-1", week, null).rows.some((row) => row.key === "link_confirmed")).toBe(false);
  });

  it("counts \"أنا في الطريق\" on the day as a confirmation", () => {
    const a = visit("2026-12-20", VisitStatus.Completed);
    const links = { links: [{ visit_id: a.id }], responses: [
      { id: "1", visit_id: a.id, response: "coming" as const, created_at: "2026-12-19T10:00:00Z" },
      { id: "2", visit_id: a.id, response: "on_way" as const, created_at: "2026-12-20T09:00:00Z" },
    ] };
    expect(buildWeeklyReport(data({ visits: [a] }), "org-1", week, null, links).rows.find((row) => row.key === "link_confirmed"))
      .toMatchObject({ current: "1 من 1" });
  });
});
