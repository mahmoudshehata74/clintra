import { describe, expect, it } from "vitest";
import type { Piastres } from "../domain/money";
import { LocationScope, PractitionerScope } from "../domain/scope";
import { VisitStatus } from "../domain/visitStatus";
import { lastFinishedWeek, shiftWeek, weekFigures } from "../screens/reports/weeklyReportModel";
import { buildWeeklyHistory, HISTORY_SERIES } from "./demoWeeklyHistory";
import { Role } from "../domain/role";
import type { Membership, Service } from "./types";

const SERVICE: Service = { id: "svc-1", org_id: "org-1", name: "كشف", duration_minutes: 15, default_price: 30000 as Piastres, is_active: true, rev: 1 };
const OWNER = {
  id: "m-owner", org_id: "org-1", user_id: "u-1", role: Role.Owner, practitioner_id: "doc-slots",
  location_scope: LocationScope.All, practitioner_scope: PractitionerScope.All,
} as Membership;

function history(today: string, busy: ReadonlySet<string> = new Set()) {
  return buildWeeklyHistory({
    orgId: "org-1", locationId: "loc-1", slotsDoctorId: "doc-slots", queueDoctorId: "doc-queue", owner: OWNER,
    services: [SERVICE], formDefinitionId: "form-1", today, createdAt: "2026-12-01T08:00:00.000Z", busy,
  });
}

describe("buildWeeklyHistory", () => {
  // Monday 2026-12-28: the last finished week is 19 to 25 December.
  const rows = history("2026-12-28");
  const data = { ...rows, practitioners: [], services: [SERVICE] };
  const week = lastFinishedWeek("2026-12-28");

  it("fills the last two finished weeks only, Saturday to Thursday, for both doctors", () => {
    const days = new Set(rows.visits.map((visit) => visit.visit_date));
    expect([...days].sort()).toEqual([
      "2026-12-12", "2026-12-13", "2026-12-14", "2026-12-15", "2026-12-16",
      "2026-12-19", "2026-12-20", "2026-12-21", "2026-12-22", "2026-12-23",
    ]);
    expect(new Set(rows.visits.map((visit) => visit.practitioner_id))).toEqual(new Set(["doc-slots", "doc-queue"]));
  });

  it("reads as a believable week against the one before: fewer absences, shorter waits, every visit paid", () => {
    const last = weekFigures(data, "org-1", week, null);
    const previous = weekFigures(data, "org-1", shiftWeek(week, -1), null);
    expect(last.completed).toBeGreaterThan(40);
    expect(last.noShows).toBeGreaterThan(0);
    expect(last.cancellations).toBeGreaterThan(0);
    expect(last.waitMinutes).toBeLessThan(previous.waitMinutes!);
    expect(last.collected).toBe(last.completed * 30000);
    expect(last.perDay.slice(5)).toEqual([0, 0]);
  });

  it("gives every completed visit a paid invoice in its own series, and a diagnosis but one", () => {
    const completed = rows.visits.filter((visit) => visit.status === VisitStatus.Completed);
    expect(rows.invoices).toHaveLength(completed.length);
    expect(rows.invoices.every((invoice) => invoice.series === HISTORY_SERIES && invoice.paid === invoice.total)).toBe(true);
    expect(rows.payments.every((payment) => payment.series === HISTORY_SERIES)).toBe(true);
    expect(new Set(rows.invoices.map((invoice) => invoice.number)).size).toBe(rows.invoices.length);
    expect(rows.forms).toHaveLength(completed.length - 1);
    const missing = completed.find((visit) => !rows.forms.some((form) => form.visit_id === visit.id))!;
    expect(missing).toMatchObject({ practitioner_id: "doc-slots", visit_date: "2026-12-23" });
  });

  it("leaves a doctor's day empty when it already holds visits", () => {
    const skipped = history("2026-12-28", new Set(["doc-slots|2026-12-21"]));
    expect(skipped.visits.some((visit) => visit.practitioner_id === "doc-slots" && visit.visit_date === "2026-12-21")).toBe(false);
    expect(skipped.visits.some((visit) => visit.practitioner_id === "doc-queue" && visit.visit_date === "2026-12-21")).toBe(true);
  });

  it("holds each doctor's day positions and slot times unique", () => {
    const keys = rows.visits.map((visit) => `${visit.practitioner_id}|${visit.visit_date}|${visit.position}`);
    expect(new Set(keys).size).toBe(keys.length);
    const slots = rows.visits.filter((visit) => visit.scheduled_at !== null).map((visit) => `${visit.practitioner_id}|${visit.scheduled_at}`);
    expect(new Set(slots).size).toBe(slots.length);
  });
});
