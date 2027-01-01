import { describe, expect, it } from "vitest";
import { FollowUpStatus, InvoiceStatus, PaymentMethod, type FollowUp, type Invoice, type Payment, type Visit } from "../../db/types";
import type { Piastres } from "../../domain/money";
import { LocationScope, PractitionerScope } from "../../domain/scope";
import { addDaysToClinicDay, cairoInstant, type ClinicDay } from "../../domain/time";
import { VisitSource } from "../../domain/visitSource";
import { VisitStatus } from "../../domain/visitStatus";
import { buildFollowUpsModel, type FollowUpRow, type StalledRow } from "../followUps/followUpsModel";
import type { DashboardData } from "../reports/dashboardModel";
import { buildMorningSummary, morningClosedKey, owedReportRange, type MorningSources } from "./morningSummaryModel";

// Sunday 2026-12-27 at 07:30 in Cairo.
const TODAY: ClinicDay = "2026-12-27";
const NOW = new Date(cairoInstant(TODAY, "07:30"));
const ago = (days: number) => addDaysToClinicDay(TODAY, -days);

let sequence = 0;
function visit(day: ClinicDay, status: Visit["status"], overrides: Partial<Visit> = {}): Visit {
  sequence++;
  return {
    id: `v-${sequence}`, org_id: "org-1", location_id: "loc-1", practitioner_id: "doc-1", patient_id: "p-karim", service_id: null,
    care_plan_item_id: null, visit_date: day, position: sequence, scheduled_at: null, status, is_overbooked: false, source: VisitSource.Phone,
    arrived_at: null, started_at: null, ended_at: null, cancel_reason: null, rescheduled_from: null, created_by: "m-1",
    created_at: NOW.toISOString(), note: null, rev: 1, ...overrides,
  };
}

function invoice(id: string, day: ClinicDay, total: number, paid: number, overrides: Partial<Invoice> = {}): Invoice {
  return {
    id, org_id: "org-1", location_id: "loc-1", number: 1, issued_year: 2026, series: 1, patient_id: `p-${id}`, practitioner_id: "doc-1",
    visit_id: null, total: total as Piastres, paid: paid as Piastres, status: paid >= total ? InvoiceStatus.Paid : InvoiceStatus.Partial,
    issued_at: cairoInstant(day, "10:00"), rev: 1, ...overrides,
  };
}

function data(overrides: Partial<DashboardData>): DashboardData {
  return {
    patients: [{ id: "p-karim", org_id: "org-1", full_name: "كريم فتحي", phone: null, gender: "male", birth_year: null, note: null, created_at: NOW.toISOString(), rev: 1 }],
    visits: [], invoices: [], invoiceItems: [], payments: [], practitioners: [], services: [], ...overrides,
  };
}

function sources(overrides: Partial<MorningSources>): MorningSources {
  return {
    orgId: "org-1", greetName: "أحمد المصري", isDoctor: true, data: data({}), diagnosisByVisitId: new Map(),
    followUps: { overdue: [], stalled: [] }, syncReviews: 0, access: { practitionerId: "doc-1", reportPractitionerId: "doc-1", locationId: null, money: true, clinical: true },
    now: NOW, ...overrides,
  };
}

describe("buildMorningSummary", () => {
  it("greets the doctor by first name, with the day and the first appointment", () => {
    const summary = buildMorningSummary(sources({
      data: data({
        visits: [
          visit(TODAY, VisitStatus.Booked, { scheduled_at: cairoInstant(TODAY, "17:30") }),
          visit(TODAY, VisitStatus.Booked, { scheduled_at: cairoInstant(TODAY, "05:00") }),
          visit(TODAY, VisitStatus.Cancelled, { scheduled_at: cairoInstant(TODAY, "04:00") }),
          visit(TODAY, VisitStatus.Booked, { scheduled_at: cairoInstant(TODAY, "03:00"), practitioner_id: "doc-2" }),
        ],
      }),
    }));
    expect(summary.greeting).toBe("صباح الخير يا د. أحمد");
    expect(summary.dateLine).toMatch(/27 ديسمبر · أول ميعاد 5:00$/);
    expect(summary.tiles[0]).toEqual({ label: "مواعيد النهارده", value: "2" });
  });

  it("greets an owner with no practitioner by name, counts every doctor, and leaves out a missing first appointment", () => {
    const summary = buildMorningSummary(sources({
      greetName: "منى الشريف", isDoctor: false, access: { practitionerId: null, reportPractitionerId: null, locationId: null, money: true, clinical: false },
      data: data({ visits: [visit(TODAY, VisitStatus.Arrived), visit(TODAY, VisitStatus.Booked, { practitioner_id: "doc-2" })] }),
    }));
    expect(summary.greeting).toBe("صباح الخير يا منى");
    expect(summary.dateLine).not.toContain("أول ميعاد");
    expect(summary.tiles[0].value).toBe("2");
  });

  it("lists only the lines that have something; an empty day has none", () => {
    const summary = buildMorningSummary(sources({}));
    expect(summary.lines).toEqual([]);
    expect(summary.tiles.at(-1)).toMatchObject({ label: "محتاج منك", value: "0" });
  });

  it("lists completed visits of the last seven days without a diagnosis, the oldest opened by كمّله", () => {
    const yesterday = visit(ago(1), VisitStatus.Completed);
    const one = buildMorningSummary(sources({ data: data({ visits: [yesterday, visit(ago(7), VisitStatus.Completed)] }) }));
    expect(one.lines).toEqual([{ kind: "missing_diagnosis", count: 1, title: "كشف امبارح من غير تشخيص", detail: "كريم فتحي", action: "كمّله", visitId: yesterday.id }]);

    const older = visit(ago(5), VisitStatus.Completed);
    const diagnosed = visit(ago(2), VisitStatus.Completed);
    const many = buildMorningSummary(sources({
      data: data({ visits: [yesterday, older, diagnosed] }),
      diagnosisByVisitId: new Map([[diagnosed.id, "التهاب لوز"]]),
    }));
    expect(many.lines[0]).toMatchObject({ count: 2, title: "كشفين من غير تشخيص", detail: "أقدمها من 5 أيام", visitId: older.id });
  });

  it("leaves the missing-diagnosis line out for someone who does not read clinical text", () => {
    const summary = buildMorningSummary(sources({
      data: data({ visits: [visit(ago(1), VisitStatus.Completed)] }), access: { practitionerId: "doc-1", reportPractitionerId: "doc-1", locationId: null, money: true, clinical: false },
    }));
    expect(summary.lines).toEqual([]);
  });

  it("counts the overdue follow-ups and stalled plans the follow-ups page lists, whoever's they are", () => {
    // The page lists what the member's scope admits (followUpsModel.ts): "شوفهم" opens exactly these.
    const followUp = (due: ClinicDay, practitionerId = "doc-1") => ({ dueDate: due, followUp: { practitioner_id: practitionerId } }) as unknown as FollowUpRow;
    const stalled = (left: number, practitionerId = "doc-1") => ({ sessionsLeft: left, plan: { practitioner_id: practitionerId } }) as unknown as StalledRow;
    const summary = buildMorningSummary(sources({
      followUps: { overdue: [followUp(ago(3)), followUp(ago(12)), followUp(ago(30), "doc-2")], stalled: [stalled(8), stalled(22, "doc-2")] },
    }));
    expect(summary.lines).toEqual([
      { kind: "overdue_follow_ups", count: 3, title: "مرضى متابعتهم اتأخرت", detail: "أقدمهم من 30 يوم", action: "شوفهم" },
      { kind: "stalled_plans", count: 2, title: "مرضى متوقفين عن الخطة", detail: "30 جلسة لسه ما اتعملتش", action: "شوفهم" },
    ]);
  });

  it.each([
    ["2026-12-31", "23:59", false],
    ["2027-01-01", "00:30", false],
    ["2027-01-01", "05:59", false],
    ["2027-01-01", "06:00", true],
  ] as const)("agrees with the follow-ups page at the clinic day boundary (%s %s Cairo)", (day, time, overdue) => {
    const now = new Date(cairoInstant(day, time));
    const origin = visit("2026-12-17", VisitStatus.Completed);
    const followUp: FollowUp = {
      id: "fu-1", visit_id: origin.id, org_id: origin.org_id, location_id: origin.location_id,
      practitioner_id: origin.practitioner_id, patient_id: origin.patient_id, due_date: "2026-12-31",
      status: FollowUpStatus.Open, closed_reason: null, closed_by: null, closed_at: null,
      created_by: origin.created_by, created_at: origin.created_at, rev: 1,
    };
    const followUps = buildFollowUpsModel({
      now, followUps: [followUp], visits: [origin], patients: data({}).patients, carePlans: [], carePlanItems: [],
      practitionerNames: new Map(), serviceNames: new Map(), messages: [],
      access: {
        membership: { org_id: origin.org_id, location_scope: LocationScope.All, practitioner_scope: PractitionerScope.All, practitioner_id: null },
        listedLocationIds: new Set(), listedPractitionerIds: new Set(),
      },
    });
    const lines = buildMorningSummary(sources({ now, followUps })).lines.filter((line) => line.kind === "overdue_follow_ups");
    expect(lines.map((line) => line.count)).toEqual(overdue ? [1] : []);
  });

  it("counts owed invoices as the unpaid report it opens reads them: an owner's for every doctor, another doctor's own", () => {
    const owedData = data({ invoices: [invoice("mine", ago(10), 10000, 0), invoice("theirs", ago(10), 20000, 0, { practitioner_id: "doc-2" })] });
    const owner = buildMorningSummary(sources({ data: owedData, access: { practitionerId: "doc-1", reportPractitionerId: null, locationId: null, money: true, clinical: true } }));
    expect(owner.lines.find((line) => line.kind === "owed_invoices")).toMatchObject({ count: 2, detail: "300 ج.م" });
    const doctor = buildMorningSummary(sources({ data: owedData }));
    expect(doctor.lines.find((line) => line.kind === "owed_invoices")).toMatchObject({ count: 1, detail: "100 ج.م" });
  });

  it("counts today's appointments and the first one at the screen's branch", () => {
    const here = visit(TODAY, VisitStatus.Booked, { scheduled_at: cairoInstant(TODAY, "11:00") });
    const elsewhere = visit(TODAY, VisitStatus.Booked, { location_id: "loc-2", scheduled_at: cairoInstant(TODAY, "09:00") });
    const summary = buildMorningSummary(sources({
      data: data({ visits: [here, elsewhere] }),
      access: { practitionerId: "doc-1", reportPractitionerId: "doc-1", locationId: "loc-1", money: false, clinical: true },
    }));
    expect(summary.tiles[0]).toEqual({ label: "مواعيد النهارده", value: "1" });
    expect(summary.dateLine).toContain("أول ميعاد 11:00");
  });

  it("marks محتاج منك only when something needs the doctor", () => {
    expect(buildMorningSummary(sources({})).tiles.at(-1)).toEqual({ label: "محتاج منك", value: "0" });
  });

  it("shows money only with reports.view: invoices owed more than a week, and the week's collected since Saturday", () => {
    const owedData = data({
      invoices: [invoice("old", ago(8), 50000, 20000), invoice("new", ago(7), 40000, 0), invoice("void", ago(20), 30000, 0, { status: InvoiceStatus.Void }), invoice("paid", ago(30), 10000, 10000)],
      payments: [{ id: "pay", invoice_id: "old", location_id: "loc-1", amount: 20000 as Piastres, method: PaymentMethod.Cash, receipt_number: "1", series: 1, note: null, after_close: false, created_by: "m-1", created_at: cairoInstant("2026-12-26", "11:00"), rev: 1 } satisfies Payment],
    });
    const withMoney = buildMorningSummary(sources({ data: owedData }));
    expect(withMoney.lines).toEqual([{ kind: "owed_invoices", count: 1, title: "مرضى عليهم فلوس من أكتر من أسبوع", detail: "300 ج.م", action: "شوفهم" }]);
    expect(withMoney.tiles[1]).toEqual({ label: "تحصيل الأسبوع", value: "200", unit: "ج.م", sub: "من السبت", tone: "copper" });

    const without = buildMorningSummary(sources({ data: owedData, access: { practitionerId: "doc-1", reportPractitionerId: "doc-1", locationId: null, money: false, clinical: true } }));
    expect(without.lines).toEqual([]);
    expect(without.tiles.map((tile) => tile.label)).toEqual(["مواعيد النهارده", "الغياب الأسبوع اللي فات", "محتاج منك"]);
  });

  it("counts the same owed invoices the unpaid-invoices report it opens lists: issued in the year before last week", () => {
    expect(owedReportRange(TODAY)).toEqual({ from: "2025-12-19", to: "2026-12-19" });
    const owedData = data({
      invoices: [invoice("edge", ago(8), 10000, 0), invoice("year", "2025-12-19", 10000, 0), invoice("older", "2025-12-18", 10000, 0)],
    });
    expect(buildMorningSummary(sources({ data: owedData })).lines[0]).toMatchObject({ kind: "owed_invoices", count: 2, detail: "200 ج.م" });
  });

  it("reads last week's no-show rate against the week before, as counts under five visits", () => {
    const week = (from: ClinicDay, completed: number, missed: number) => [
      ...Array.from({ length: completed }, () => visit(from, VisitStatus.Completed)),
      ...Array.from({ length: missed }, () => visit(from, VisitStatus.NoShow)),
    ];
    // Last finished week: 2026-12-19..25; the week before: 2026-12-12..18.
    const rate = buildMorningSummary(sources({ data: data({ visits: [...week("2026-12-20", 9, 1), ...week("2026-12-13", 17, 3)] }) }));
    expect(rate.tiles.find((tile) => tile.label === "الغياب الأسبوع اللي فات")).toEqual({ label: "الغياب الأسبوع اللي فات", value: "10%", sub: "كان 15%", tone: "ok" });
    const few = buildMorningSummary(sources({ data: data({ visits: week("2026-12-20", 2, 1) }) }));
    expect(few.tiles.find((tile) => tile.label === "الغياب الأسبوع اللي فات")).toEqual({ label: "الغياب الأسبوع اللي فات", value: "1 من 3", tone: "ok" });
  });

  it("lists the sync review, and adds every line's count to محتاج منك", () => {
    const summary = buildMorningSummary(sources({ syncReviews: 3, data: data({ visits: [visit(ago(0), VisitStatus.Completed)] }) }));
    expect(summary.lines.map((line) => [line.kind, line.count])).toEqual([["missing_diagnosis", 1], ["sync_review", 3]]);
    expect(summary.lines[0].title).toBe("كشف النهارده من غير تشخيص");
    expect(summary.tiles.at(-1)?.value).toBe("4");
  });

  it("closes per member", () => {
    expect(morningClosedKey("m-1")).toBe("morning_summary_closed:m-1");
  });
});

describe("buildMorningSummary: link answers (P9)", () => {
  it("counts today's and tomorrow's visits whose latest answer asks to move, for this doctor, and points at the earliest", () => {
    const early = visit(TODAY, VisitStatus.Booked, { scheduled_at: cairoInstant(TODAY, "10:00") });
    const late = visit(addDaysToClinicDay(TODAY, 1), VisitStatus.Confirmed, { scheduled_at: cairoInstant(addDaysToClinicDay(TODAY, 1), "09:00") });
    const otherDoctor = visit(TODAY, VisitStatus.Booked, { practitioner_id: "doc-2" });
    const changedMind = visit(TODAY, VisitStatus.Booked);
    const cancelled = visit(TODAY, VisitStatus.Cancelled);
    const later = visit(addDaysToClinicDay(TODAY, 2), VisitStatus.Booked);
    const responses = new Map([early, late, otherDoctor, cancelled, later].map((row) => [row.id, "postpone" as const]));
    responses.set(changedMind.id, "coming" as never);
    const summary = buildMorningSummary(sources({
      data: data({ visits: [early, late, otherDoctor, changedMind, cancelled, later] }),
      responseByVisitId: responses,
    }));
    const line = summary.lines.find((row) => row.kind === "postpone_requests");
    expect(line).toMatchObject({ count: 2, visitId: early.id, title: "عايزين يأجّلوا ميعادهم من اللينك" });
    expect(buildMorningSummary(sources({})).lines.some((row) => row.kind === "postpone_requests")).toBe(false);
  });
});
