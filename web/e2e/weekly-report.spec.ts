import { expect, test, type Page } from "@playwright/test";
import { weeklyStrings as W } from "../src/screens/reports/strings";
import { lastFinishedWeek, shiftWeek, weekLabel } from "../src/screens/reports/weeklyReportModel";
import { withDoctorPrefix } from "../src/screens/day/doctorName";
import { todayInCairo } from "../src/domain/time";
import { formatSlashDayMonth } from "../src/domain/slashDate";
import { ASSISTANT_NAME, DEV_SEED_PINS, gotoRealDay, OWNER_NAME, OWNER_PIN, PATIENTS, QUEUE_DR, readStore, reloadAs, sidebar, SIDEBAR, SLOTS_DR, syncSettled } from "./support";
import { deviceData, expectWeeklyRows, weeklyCard as card } from "./weeklySupport";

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

async function openWeeklyReport(page: Page): Promise<void> {
  await gotoRealDay(page, OWNER);
  await syncSettled(page);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navReports, exact: true }).click();
  await expect(page.getByRole("button", { name: W.tabWeekly, exact: true })).toHaveAttribute("aria-pressed", "true");
  await expect(card(page).getByText(W.countNote, { exact: true })).toBeVisible();
}

test("opens on the last finished week, with every row against the week before; steps back and not past it", async ({ page }) => {
  await openWeeklyReport(page);
  const { data, orgId } = await deviceData(page);
  const week = lastFinishedWeek(todayInCairo());
  await expect(card(page)).toContainText(formatSlashDayMonth(week.from));
  await expect(card(page)).toContainText(formatSlashDayMonth(week.to));
  const report = await expectWeeklyRows(card(page), data, orgId, week, null);
  expect(report.current.completed).toBeGreaterThan(0);
  const next = card(page).getByRole("button", { name: W.nextWeek, exact: true });
  await expect(next).toBeDisabled();

  await card(page).getByRole("button", { name: W.previousWeek, exact: true }).click();
  await expect(card(page)).toContainText(formatSlashDayMonth(shiftWeek(week, -1).from));
  await expectWeeklyRows(card(page), data, orgId, shiftWeek(week, -1), null);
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
  await expectWeeklyRows(card(page), data, orgId, lastFinishedWeek(todayInCairo()), practitionerIds.get(QUEUE_DR)!);
  await doctors.getByRole("button", { name: withDoctorPrefix(SLOTS_DR), exact: true }).click();
  await expectWeeklyRows(card(page), data, orgId, lastFinishedWeek(todayInCairo()), practitionerIds.get(SLOTS_DR)!);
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
  // The clinic's header is on the page as it went to paper.
  const [organization] = await readStore<{ name: string }>(page, "organizations");
  await expect(paper).toContainText(organization.name);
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

test("offline, the report still reads the device's weeks, and after a reload", async ({ page }) => {
  await openWeeklyReport(page);
  const { data, orgId } = await deviceData(page);
  await page.context().setOffline(true);
  await card(page).getByRole("button", { name: W.previousWeek, exact: true }).click();
  await expectWeeklyRows(card(page), data, orgId, shiftWeek(lastFinishedWeek(todayInCairo()), -1), null);
  await page.context().setOffline(false);
  await reloadAs(page, OWNER);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navReports, exact: true }).click();
  await expectWeeklyRows(card(page), data, orgId, lastFinishedWeek(todayInCairo()), null);
});

test("the front desk has no reports page", async ({ page }) => {
  // A non-owner doctor's membership reads only its own rows (reportsModel.ts's fixedPractitionerId, unit-tested).
  await gotoRealDay(page, { name: ASSISTANT_NAME, pin: DEV_SEED_PINS.assistant });
  await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navReports, exact: true })).toHaveCount(0);
});
