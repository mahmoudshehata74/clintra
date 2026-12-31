import { describe, expect, it } from "vitest";
import { InvoiceStatus, PaymentMethod, type Invoice, type InvoiceItem, type Payment, type Practitioner, type Service, type Visit } from "../../db/types";
import type { Piastres } from "../../domain/money";
import { VisitStatus } from "../../domain/visitStatus";
import { buildDashboard, type DashboardData } from "./dashboardModel";

const p = (value: number) => value as Piastres;
const invoice = (id: string, practitioner_id: string, total: number, paid: number, issued_at: string, status: InvoiceStatus = InvoiceStatus.Partial) =>
  ({ id, org_id: "org", practitioner_id, total: p(total), paid: p(paid), issued_at, status }) as Invoice;
const payment = (invoice_id: string, amount: number, created_at: string, method: PaymentMethod = PaymentMethod.Cash) =>
  ({ invoice_id, amount: p(amount), created_at, method }) as Payment;
const visit = (patient_id: string, practitioner_id: string, visit_date: string, status: VisitStatus = VisitStatus.Completed) =>
  ({ patient_id, practitioner_id, visit_date, status, org_id: "org" }) as Visit;
const item = (invoice_id: string, service_id: string, total: number) =>
  ({ invoice_id, service_id, total: p(total), description: service_id }) as InvoiceItem;
const doctors = [
  { id: "d1", org_id: "org", full_name: "أمل", is_active: true },
  { id: "d2", org_id: "org", full_name: "سلمى", is_active: false },
  { id: "d3", org_id: "org", full_name: "ليلى", is_active: false },
] as Practitioner[];
const services = [{ id: "s1", org_id: "org", name: "كشف" }, { id: "s2", org_id: "org", name: "أشعة" }] as Service[];
const empty = (): DashboardData => ({ patients: [], visits: [], invoices: [], invoiceItems: [], payments: [], practitioners: doctors, services });

describe("owner dashboard", () => {
  it("counts each patient once per month and keeps new patients out of that month's returning count", () => {
    const data = empty();
    data.visits = [
      visit("returner", "d1", "2026-10-12"),
      visit("returner", "d1", "2026-11-02"),
      visit("new", "d2", "2026-11-03"),
      visit("missed", "d1", "2026-11-04", VisitStatus.NoShow),
      visit("new", "d2", "2026-11-18"),
      visit("returner", "d1", "2026-11-20"),
      visit("returner", "d1", "2026-11-20"),
    ];
    const daily = buildDashboard(data, "org", "2026-11-30", "this_month");
    const monthly = buildDashboard(data, "org", "2026-11-30", "last_6_months");
    const november = monthly.buckets.find((bucket) => bucket.label === "نوفمبر");
    expect(daily.buckets.reduce((sum, bucket) => sum + bucket.returningPatients, 0)).toBe(3);
    expect(daily.buckets.find((bucket) => bucket.label === "3 / 11")).toMatchObject({ newPatients: 1, returningPatients: 0 });
    expect(daily.buckets.find((bucket) => bucket.label === "20 / 11")).toMatchObject({ newPatients: 0, returningPatients: 1 });
    expect(november).toMatchObject({ newPatients: 1, returningPatients: 1 });
    expect(monthly.buckets.reduce((sum, bucket) => sum + bucket.newPatients, 0)).toBe(monthly.newPatients);
    expect(monthly.newPatients).toBe(2);
  });
  it("uses the displayed Cairo day for current month visits and the 30-day axis", () => {
    const data = empty();
    data.visits = [visit("today", "d1", "2026-11-30"), visit("future", "d1", "2026-12-01")];
    const current = buildDashboard(data, "org", "2026-11-30");
    expect(current.completedVisits).toBe(1);
    expect(current.to).toBe("2026-11-30");
    const thirtyDays = buildDashboard(data, "org", "2026-11-30", "last_30_days");
    expect(thirtyDays.completedVisits).toBe(1);
    expect(thirtyDays.buckets.at(-1)?.label).toBe("30 / 11");
    expect(thirtyDays.to).toBe("2026-11-30");
    expect(buildDashboard(data, "org", "2026-11-30", "last_6_months").to).toBe("2026-11-30");
  });
  it("covers clinic-day period edges, labels, and daily versus monthly points", () => {
    const data = empty();
    // 06:00 Cairo on 1 December is December's; 00:30 and 23:30 the night before are November's (the clinic day ends at 06:00).
    data.payments = [
      payment("i1", 200, "2026-12-01T04:00:00Z"),
      payment("i1", 300, "2026-11-30T21:30:00Z"),
      payment("i1", 150, "2026-11-30T22:30:00Z"),
    ];
    data.invoices = [invoice("i1", "d1", 500, 0, "2026-11-30T21:00:00Z")];
    const current = buildDashboard(data, "org", "2026-12-02");
    expect(current.from).toBe("2026-12-01");
    expect(current.collected).toBe(200);
    expect(current.buckets[0].label).toBe("1 / 12");
    expect(current.buckets).toHaveLength(2);
    const last = buildDashboard(data, "org", "2026-12-02", "last_month");
    expect(last.to).toBe("2026-11-30");
    expect(last.collected).toBe(450);
    expect(last.buckets).toHaveLength(30);
    expect(buildDashboard(data, "org", "2026-12-02", "last_30_days").buckets).toHaveLength(30);
    const months = buildDashboard(data, "org", "2026-02-02", "last_6_months");
    expect(months.granularity).toBe("month");
    expect(months.buckets.map((bucket) => bucket.label)).toEqual(["سبتمبر 2025", "أكتوبر 2025", "نوفمبر 2025", "ديسمبر 2025", "يناير 2026", "فبراير 2026"]);
  });

  it("calculates every figure, excludes void and other-org invoices, filters by doctor, and separates new from returning", () => {
    const data = empty();
    data.visits = [
      visit("new", "d1", "2026-12-01"), visit("new", "d1", "2026-12-02"),
      visit("return", "d2", "2026-11-28"), visit("return", "d2", "2026-12-01"),
      visit("miss", "d1", "2026-12-02", VisitStatus.NoShow),
      { ...visit("other", "d1", "2026-12-02"), org_id: "other" },
    ];
    data.invoices = [
      invoice("i1", "d1", 10000, 4000, "2026-12-01T10:00:00Z"),
      invoice("i2", "d2", 5000, 5000, "2026-12-01T10:00:00Z", InvoiceStatus.Paid),
      invoice("void", "d1", 90000, 0, "2026-12-01T10:00:00Z", InvoiceStatus.Void),
      { ...invoice("other", "d1", 80000, 0, "2026-12-01T10:00:00Z"), org_id: "other" },
      invoice("old", "d1", 3000, 0, "2026-10-01T10:00:00Z"),
    ];
    data.invoiceItems = [item("i1", "s1", 7000), item("i1", "s2", 3000), item("i2", "s2", 5000), item("void", "s1", 90000)];
    data.payments = [
      payment("i1", 4000, "2026-12-01T10:00:00Z"),
      payment("i2", 5000, "2026-12-01T10:00:00Z", PaymentMethod.Card),
      payment("void", 90000, "2026-12-01T10:00:00Z"),
      payment("other", 80000, "2026-12-01T10:00:00Z"),
    ];
    const all = buildDashboard(data, "org", "2026-12-02");
    expect([all.completedVisits, all.newPatients, all.collected, all.outstanding, all.noShowRate]).toEqual([3, 1, 9000, 9000, 25]);
    expect(all.buckets[0]).toMatchObject({ newPatients: 1, returningPatients: 1, invoiced: 15000, collected: 9000 });
    expect(all.services).toEqual([{ label: "أشعة", value: 6200 }, { label: "كشف", value: 2800 }]);
    expect(all.methods).toEqual([{ label: "كاش", value: 4000 }, { label: "فيزا", value: 5000 }, { label: "محفظة", value: 0 }, { label: "تحويل", value: 0 }]);
    expect(all.doctorVisits).toEqual([{ label: "أمل", value: 2 }, { label: "سلمى", value: 1 }]);
    expect(all.doctors.map((doctor) => doctor.id)).toEqual(["d1", "d2"]);
    const filtered = buildDashboard(data, "org", "2026-12-02", "this_month", "d1");
    expect([filtered.completedVisits, filtered.newPatients, filtered.collected, filtered.outstanding, filtered.noShowRate]).toEqual([2, 1, 4000, 9000, 33]);
    expect(filtered.services).toEqual([{ label: "كشف", value: 2800 }, { label: "أشعة", value: 1200 }]);
  });

  it("shows no rate or charts when the period is empty", () => {
    const summary = buildDashboard(empty(), "org", "2026-12-02");
    expect(summary.noShowRate).toBeNull();
    expect(summary.buckets.every((bucket) => bucket.collected === 0)).toBe(true);
  });

  it("builds 50,000 payments and 20,000 visits under 200 ms", () => {
    const data = empty();
    data.invoices = [invoice("i1", "d1", 5000000, 5000000, "2026-12-01T10:00:00Z")];
    data.payments = Array.from({ length: 50_000 }, () => payment("i1", 100, "2026-12-01T10:00:00Z"));
    data.visits = Array.from({ length: 20_000 }, (_, index) => visit(`p${index}`, "d1", "2026-12-01"));
    const start = performance.now();
    const summary = buildDashboard(data, "org", "2026-12-02");
    const elapsed = performance.now() - start;
    console.log(`Dashboard build: ${elapsed.toFixed(1)} ms`);
    expect(summary.collected).toBe(5_000_000);
    expect(summary.completedVisits).toBe(20_000);
    expect(elapsed).toBeLessThan(200);
  });
});
