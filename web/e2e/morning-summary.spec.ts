import { expect, test, type Page } from "@playwright/test";
import { morningStrings as M } from "../src/screens/doctor/strings";
import { owedReportRange } from "../src/screens/doctor/morningSummaryModel";
import { followUpsStrings as FU } from "../src/screens/followUps/strings";
import { reportsStrings as R, weeklyStrings as W } from "../src/screens/reports/strings";
import { withDoctorPrefix } from "../src/screens/day/doctorName";
import { addDaysToClinicDay, cairoInstant, todayInCairo, type ClinicDay } from "../src/domain/time";
import { gotoRealDay, OWNER_NAME, OWNER_PIN, putRows, readStore, reloadAs, sidebar, SIDEBAR, syncSettled } from "./support";

// The morning summary (screen 22, docs/design-phase-2-4.md's P2): the first
// card of شاشة الطبيب, and above the dashboard for an owner with no
// practitioner. The demo clinic (?demo=1) has two overdue follow-ups, a
// stalled plan and, from its last finished week, one visit without a
// diagnosis (src/db/demoPhaseTwo.ts, src/db/demoWeeklyHistory.ts). The page's
// clock is a Monday, so that visit is five days old, inside the line's week.

const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };

/** The next Monday after today, at 08:00 in Cairo. */
function nextMonday(): ClinicDay {
  const today = todayInCairo();
  const weekday = new Date(`${today}T00:00:00Z`).getUTCDay();
  return addDaysToClinicDay(today, ((8 - weekday) % 7) || 7);
}

const card = (page: Page) => page.getByRole("region", { name: M.cardLabel, exact: true });
const line = (page: Page, title: string) => card(page).getByRole("listitem").filter({ hasText: title });

async function openDoctorDay(page: Page): Promise<void> {
  await sidebar(page).getByRole("button", { name: SIDEBAR.navDoctor, exact: true }).click();
  await expect(card(page)).toBeVisible();
}

test("greets the doctor, lists only what needs them, and each line opens its place", async ({ page }) => {
  const monday = nextMonday();
  await page.clock.install({ time: new Date(cairoInstant(monday, "08:00")) });
  await gotoRealDay(page, OWNER);
  await openDoctorDay(page);
  await expect(card(page).getByRole("heading", { level: 2 })).toHaveText(`${M.greeting} ${withDoctorPrefix("أحمد")}`);
  for (const tile of [M.tileToday, M.tileWeekCollected, M.tileLastWeekNoShow, M.tileNeeds]) {
    await expect(card(page).getByText(tile, { exact: true })).toBeVisible();
  }
  await expect(card(page).getByRole("listitem")).toHaveCount(3);
  await expect(line(page, M.overdueFollowUps)).toContainText("2");
  await expect(line(page, M.stalledPlans)).toContainText("1");
  await expect(line(page, M.withoutDiagnosis)).toContainText("1");
  await expect(card(page).getByText(M.owedInvoices)).toHaveCount(0);

  await line(page, M.overdueFollowUps).getByRole("button", { name: M.see, exact: true }).click();
  const tabs = page.getByRole("group", { name: FU.tabsLabel, exact: true });
  await expect(tabs.getByRole("button", { name: new RegExp(`^${FU.tabOverdue}`) })).toHaveAttribute("aria-pressed", "true");

  await openDoctorDay(page);
  await line(page, M.stalledPlans).getByRole("button", { name: M.see, exact: true }).click();
  await expect(tabs.getByRole("button", { name: new RegExp(`^${FU.tabStalled}`) })).toHaveAttribute("aria-pressed", "true");

  await openDoctorDay(page);
  await line(page, M.withoutDiagnosis).getByRole("button", { name: M.complete, exact: true }).click();
  await expect(page.getByRole("dialog")).toBeVisible();
});

test("closed until tomorrow: stays closed after a reload, and is back the next day", async ({ page }) => {
  const monday = nextMonday();
  await page.clock.install({ time: new Date(cairoInstant(monday, "08:00")) });
  await gotoRealDay(page, OWNER);
  await openDoctorDay(page);
  await card(page).getByRole("button", { name: M.closeForToday, exact: true }).click();
  await expect(card(page)).toHaveCount(0);

  await reloadAs(page, OWNER);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navDoctor, exact: true }).click();
  await expect(page.getByRole("heading", { level: 3 }).first()).toBeVisible();
  await expect(card(page)).toHaveCount(0);

  await page.clock.setSystemTime(new Date(cairoInstant(addDaysToClinicDay(monday, 1), "08:00")));
  await reloadAs(page, OWNER);
  await openDoctorDay(page);
});

test("an owner with no practitioner reads it above the dashboard, greeted by name, with no diagnosis line", async ({ page }) => {
  const monday = nextMonday();
  await page.clock.install({ time: new Date(cairoInstant(monday, "08:00")) });
  await gotoRealDay(page, OWNER);
  await syncSettled(page);
  const memberships = await readStore<{ id: string; role: string; practitioner_id: string | null }>(page, "memberships");
  const owner = memberships.find((membership) => membership.role === "owner")!;
  // An owner who is not a doctor reads every doctor's rows (the seed's owner is self-scoped as the slots doctor).
  await putRows(page, [{ store: "memberships", value: { ...owner, practitioner_id: null, practitioner_scope: "all" } }]);
  await reloadAs(page, OWNER);

  await sidebar(page).getByRole("button", { name: SIDEBAR.navDashboard, exact: true }).click();
  await expect(card(page)).toBeVisible();
  await expect(card(page).getByRole("heading", { level: 2 })).toHaveText(new RegExp(`^${M.greeting} أحمد`));
  await expect(line(page, M.overdueFollowUps)).toContainText("2");
  await expect(line(page, M.withoutDiagnosis)).toHaveCount(0);
  await line(page, M.overdueFollowUps).getByRole("button", { name: M.see, exact: true }).click();
  await expect(page.getByRole("group", { name: FU.tabsLabel, exact: true })).toBeVisible();
});

test("invoices owed for more than a week open the unpaid-invoices report on the same days", async ({ page }) => {
  const monday = nextMonday();
  await page.clock.install({ time: new Date(cairoInstant(monday, "08:00")) });
  await gotoRealDay(page, OWNER);
  await syncSettled(page);
  // One of the demo's paid history invoices, made owed: the line counts it, the report lists it.
  const doctorId = (await readStore<{ id: string; full_name: string }>(page, "practitioners")).find((row) => row.full_name === OWNER_NAME)!.id;
  const [invoice] = (await readStore<{ id: string; practitioner_id: string; patient_id: string; issued_at: string }>(page, "invoices"))
    .filter((row) => row.practitioner_id === doctorId && todayInCairo(new Date(row.issued_at)) < addDaysToClinicDay(monday, -7));
  await putRows(page, [{ store: "invoices", value: { ...invoice, paid: 0, status: "unpaid" } }]);
  const patient = (await readStore<{ id: string; full_name: string }>(page, "patients")).find((row) => row.id === invoice.patient_id)!;
  await reloadAs(page, OWNER);
  await openDoctorDay(page);
  await expect(line(page, M.owedInvoices)).toContainText("1");

  await line(page, M.owedInvoices).getByRole("button", { name: M.see, exact: true }).click();
  const pages = page.getByRole("group", { name: W.pageTabsLabel, exact: true });
  await expect(pages.getByRole("button", { name: W.tabReports, exact: true })).toHaveAttribute("aria-pressed", "true");
  const reports = page.getByRole("group", { name: R.reportsNavLabel, exact: true });
  await expect(reports.getByRole("button", { name: R.titleUnpaidInvoices, exact: true })).toHaveAttribute("aria-pressed", "true");
  const range = owedReportRange(monday);
  await expect(page.getByLabel(R.fromLabel, { exact: true })).toHaveValue(range.from);
  await expect(page.getByLabel(R.toLabel, { exact: true })).toHaveValue(range.to);
  await expect(page.getByRole("main")).toContainText(patient.full_name);
});
