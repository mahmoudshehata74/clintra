import { expect, test, type Locator, type Page } from "@playwright/test";
import type { DashboardData } from "../src/screens/reports/dashboardModel";
import { weeklyStrings as W } from "../src/screens/reports/strings";
import { buildWeeklyReport, lastFinishedWeek, shiftWeek, weekLabel, type WeekRange } from "../src/screens/reports/weeklyReportModel";
import { withDoctorPrefix } from "../src/screens/day/doctorName";
import { todayInCairo } from "../src/domain/time";
import { formatSlashDayMonth } from "../src/domain/slashDate";
import { ASSISTANT_NAME, DEV_SEED_PINS, gotoRealDay, OWNER_NAME, OWNER_PIN, PATIENTS, QUEUE_DR, readStore, sidebar, SIDEBAR, SLOTS_DR, syncSettled } from "./support";

// The weekly report (screen 21, docs/design-phase-2-4.md's P2): the first tab
// of التقارير. The demo clinic (?demo=1) holds both doctors' last two finished
// weeks (src/db/demoWeeklyHistory.ts); every figure on screen is checked
// against the report model run on the device's own rows.

const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };

test.beforeEach(async ({ page }) => {
  await page.addInitScript(() => {
    const counted = window as unknown as { printCalls: number };
    counted.printCalls = 0;
    window.print = () => {
      counted.printCalls += 1;
    };
  });
});

const printCalls = (page: Page) => page.evaluate(() => (window as unknown as { printCalls: number }).printCalls);
const card = (page: Page) => page.getByRole("region", { name: W.title, exact: true });

async function openWeeklyReport(page: Page): Promise<void> {
  await gotoRealDay(page, OWNER);
  await syncSettled(page);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navReports, exact: true }).click();
  await expect(page.getByRole("button", { name: W.tabWeekly, exact: true })).toHaveAttribute("aria-pressed", "true");
  await expect(card(page).getByText(W.countNote, { exact: true })).toBeVisible();
}

async function deviceData(page: Page): Promise<{ data: DashboardData; orgId: string; practitionerIds: Map<string, string> }> {
  const [visits, patients, invoices, invoiceItems, payments, practitioners, services] = await Promise.all(
    ["visits", "patients", "invoices", "invoice_items", "payments", "practitioners", "services"].map((store) => readStore<never>(page, store)),
  );
  const data = { visits, patients, invoices, invoiceItems, payments, practitioners, services } as unknown as DashboardData;
  const named = data.practitioners as { id: string; full_name: string; org_id: string }[];
  return { data, orgId: named[0].org_id, practitionerIds: new Map(named.map((doctor) => [doctor.full_name, doctor.id])) };
}

/** Every row of the report shows its label, both weeks' values and the difference in words. */
async function expectRows(scope: Locator, data: DashboardData, orgId: string, week: WeekRange, practitionerId: string | null) {
  const report = buildWeeklyReport(data, orgId, week, practitionerId);
  expect(report.current.completed).toBeGreaterThan(0);
  for (const row of report.rows) {
    // The table from 600px, the stacked list below it: whichever is shown.
    const shown = scope.locator("tbody tr:visible, dl > div:visible").filter({ has: scope.page().getByText(row.label, { exact: true }) });
    await expect(shown).toContainText(row.current);
    await expect(shown).toContainText(row.previous);
    await expect(shown).toContainText(row.delta?.text ?? W.noValue);
  }
  for (const bar of report.bars) {
    await expect(scope.getByRole("listitem").filter({ hasText: bar.label })).toHaveCount(1);
  }
}

test("opens on the last finished week, with every row against the week before; steps back and not past it", async ({ page }) => {
  await openWeeklyReport(page);
  const { data, orgId } = await deviceData(page);
  const week = lastFinishedWeek(todayInCairo());
  await expect(card(page)).toContainText(formatSlashDayMonth(week.from));
  await expect(card(page)).toContainText(formatSlashDayMonth(week.to));
  await expectRows(card(page), data, orgId, week, null);
  const next = card(page).getByRole("button", { name: W.nextWeek, exact: true });
  await expect(next).toBeDisabled();

  await card(page).getByRole("button", { name: W.previousWeek, exact: true }).click();
  await expect(card(page)).toContainText(formatSlashDayMonth(shiftWeek(week, -1).from));
  await expectRows(card(page), data, orgId, shiftWeek(week, -1), null);
  await next.click();
  await expect(next).toBeDisabled();
});

test("the owner picks one doctor and reads that doctor's rows only", async ({ page }) => {
  await openWeeklyReport(page);
  const { data, orgId, practitionerIds } = await deviceData(page);
  const doctors = card(page).getByRole("group", { name: W.doctorLabel, exact: true });
  await expect(doctors.getByRole("button", { name: W.allDoctors, exact: true })).toHaveAttribute("aria-pressed", "true");
  await doctors.getByRole("button", { name: withDoctorPrefix(QUEUE_DR), exact: true }).click();
  await expect(doctors.getByRole("button", { name: withDoctorPrefix(QUEUE_DR), exact: true })).toHaveAttribute("aria-pressed", "true");
  await expectRows(card(page), data, orgId, lastFinishedWeek(todayInCairo()), practitionerIds.get(QUEUE_DR)!);
  await doctors.getByRole("button", { name: withDoctorPrefix(SLOTS_DR), exact: true }).click();
  await expectRows(card(page), data, orgId, lastFinishedWeek(todayInCairo()), practitionerIds.get(SLOTS_DR)!);
});

test("copies a plain summary for WhatsApp, with no patient's name", async ({ page, context }) => {
  await context.grantPermissions(["clipboard-read", "clipboard-write"]);
  await openWeeklyReport(page);
  await card(page).getByRole("button", { name: W.copy, exact: true }).click();
  await expect(card(page).getByRole("status")).toHaveText(W.copied);
  const copied = await page.evaluate(() => navigator.clipboard.readText());
  // The system clipboard may hand line breaks back as CRLF (Windows).
  const lines = copied.split(/\r?\n/);
  expect(lines[0]).toMatch(new RegExp(`^${W.title} · `));
  expect(lines[1]).toBe(`${W.weekPrefix} ${weekLabel(lastFinishedWeek(todayInCairo()))}`);
  expect(lines.slice(2).map((line) => line.split(":")[0])).toEqual([
    W.rowNoShow, W.rowCompleted, W.rowCancellations, W.rowNewPatients, W.rowCollected, W.rowWait, W.rowConsult,
  ]);
  const patients = await readStore<{ full_name: string }>(page, "patients");
  for (const patient of [...patients.map((row) => row.full_name), PATIENTS.karim]) {
    expect(copied).not.toContain(patient);
  }
});

test("prints the report on one A4 page", async ({ page }) => {
  await openWeeklyReport(page);
  await card(page).getByRole("button", { name: W.print, exact: true }).click();
  await expect.poll(() => printCalls(page)).toBe(1);
  await page.emulateMedia({ media: "print" });
  const paper = page.locator(".weekly-report-print-target");
  await expect(paper).toBeVisible();
  await expect(paper).toContainText(W.rowNoShow);
  await expect(paper).toContainText(W.rowConsult);
  await expect(page.locator("#root")).toBeHidden();
  await page.emulateMedia({ media: null });

  const pdf = (await page.pdf({ preferCSSPageSize: true })).toString("latin1");
  const size = /\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/.exec(pdf);
  // A4 portrait is 210 × 297 mm: 595.3 × 841.9 pt.
  expect(Math.abs(Number(size![1]) - 595.3)).toBeLessThan(1.5);
  expect(Math.abs(Number(size![2]) - 841.9)).toBeLessThan(1.5);
  expect(pdf.match(/\/Type\s*\/Page(?!s)/g)).toHaveLength(1);
});

test("the front desk has no reports page", async ({ page }) => {
  // A non-owner doctor's membership reads only its own rows (reportsModel.ts's fixedPractitionerId, unit-tested).
  await gotoRealDay(page, { name: ASSISTANT_NAME, pin: DEV_SEED_PINS.assistant });
  await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navReports, exact: true })).toHaveCount(0);
});
