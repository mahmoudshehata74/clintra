import { expect, test, type Locator, type Page } from "@playwright/test";
import { carePlanStrings as PLAN_T, bookAllStrings as B } from "../src/screens/carePlan/strings";
import { followUpsStrings as FU } from "../src/screens/followUps/strings";
import { addDaysToClinicDay, cairoInstant, todayInCairo, weekdayOf } from "../src/domain/time";
import { formatSlashDayMonth } from "../src/domain/slashDate";
import { gotoRealDay, OWNER_NAME, OWNER_PIN, putRows, readStore, reloadAs, sidebar, SIDEBAR, syncSettled } from "./support";

// Screen 25 (docs/design-phase-2-4.md's P4): "احجز كل الجلسات" from a care
// plan. The demo's stalled plan (ياسر محمد, three of six sessions done) has
// three suggested sessions a week apart (src/db/demoPhaseTwo.ts).

const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };
const YASSER = "ياسر محمد";
const TOMORROW = addDaysToClinicDay(todayInCairo(), 1);
type Stored = Record<string, unknown> & { id: string };

async function openBookAll(page: Page): Promise<Locator> {
  await sidebar(page).getByRole("button", { name: SIDEBAR.navFollowUps, exact: true }).click();
  const tabs = page.getByRole("group", { name: FU.tabsLabel, exact: true });
  await tabs.getByRole("button", { name: new RegExp(`^${FU.tabStalled}`) }).click();
  await page.getByRole("list", { name: FU.tabStalled, exact: true }).getByRole("listitem").filter({ hasText: YASSER })
    .getByRole("button", { name: FU.openPlan, exact: true }).click();
  await page.getByRole("button", { name: B.open, exact: true }).click();
  const sheet = page.getByRole("dialog").filter({ has: page.getByRole("heading", { name: `${B.titlePrefix} ${YASSER}` }) });
  await expect(sheet).toBeVisible();
  return sheet;
}

/** Starts the proposals tomorrow, on tomorrow's weekday only. */
async function startTomorrow(sheet: Locator): Promise<void> {
  await sheet.getByLabel(B.fromLabel, { exact: true }).fill(TOMORROW);
  const days = sheet.getByRole("group", { name: B.daysLabel, exact: true });
  for (const weekday of [0, 1, 2, 3, 4, 5, 6]) {
    const chip = days.getByRole("button", { name: B.weekdays[weekday], exact: true });
    const wanted = weekday === weekdayOf(TOMORROW);
    if ((await chip.getAttribute("aria-pressed")) !== String(wanted)) {
      await chip.click();
    }
  }
}

const results = (sheet: Locator) => sheet.getByRole("list", { name: B.resultsLabel, exact: true }).getByRole("listitem");
const week = (weeks: number) => addDaysToClinicDay(TOMORROW, 7 * weeks);

test("books every suggested session a week apart, offline, linked to the plan, and kept after a reload", async ({ page }) => {
  await page.clock.install({ time: new Date(cairoInstant(todayInCairo(), "08:00")) });
  await gotoRealDay(page, OWNER);
  const sheet = await openBookAll(page);
  await startTomorrow(sheet);
  await expect(results(sheet)).toHaveCount(3);
  for (const [index, day] of [week(0), week(1), week(2)].entries()) {
    await expect(results(sheet).nth(index)).toContainText(`${B.weekdays[weekdayOf(day)]} ${formatSlashDayMonth(day)} · 9:00`);
    await expect(results(sheet).nth(index)).toContainText(B.free);
  }

  await page.context().setOffline(true);
  await sheet.getByRole("button", { name: "احجز 3 جلسات", exact: true }).click();
  await expect(sheet).toHaveCount(0);
  const sessions = page.getByRole("list", { name: PLAN_T.sessionsHeading, exact: true });
  // The first booked one reads "التالية", the rest "محجوزة"; each shows its day and time.
  await expect(sessions.getByText(PLAN_T.stateNext, { exact: true })).toHaveCount(1);
  await expect(sessions.getByText(PLAN_T.stateBooked, { exact: true })).toHaveCount(2);
  for (const day of [week(0), week(1), week(2)]) {
    await expect(sessions.getByRole("listitem").filter({ has: page.getByText(formatSlashDayMonth(day), { exact: true }) })).toContainText("9:00");
  }

  await page.context().setOffline(false);
  await syncSettled(page);
  await reloadAs(page, OWNER);
  const patients = await readStore<Stored>(page, "patients");
  const yasser = patients.find((patient) => patient.full_name === YASSER)!;
  const plan = (await readStore<Stored>(page, "care_plans")).find((row) => row.patient_id === yasser.id)!;
  const items = (await readStore<Stored & { care_plan_id: string; visit_id: string | null; sequence: number }>(page, "care_plan_items"))
    .filter((item) => item.care_plan_id === plan.id && item.sequence > 3)
    .sort((a, b) => a.sequence - b.sequence);
  const visits = await readStore<Stored & { visit_date: string; status: string }>(page, "visits");
  expect(items.map((item) => visits.find((visit) => visit.id === item.visit_id)?.visit_date)).toEqual([week(0), week(1), week(2)]);
  const ops = await readStore<{ entity: string; group_id?: string; synced_at: string | null }>(page, "sync_ops");
  const groups = new Set(ops.filter((op) => op.entity === "visits" && op.group_id !== undefined).map((op) => op.group_id));
  expect(groups.size).toBe(3);
  expect(ops.every((op) => op.synced_at !== null)).toBe(true);
});

test("a taken time moves to the nearest free slot, a closed day says why, and a session can be left out or changed", async ({ page }) => {
  await page.clock.install({ time: new Date(cairoInstant(todayInCairo(), "08:00")) });
  await gotoRealDay(page, OWNER);
  await syncSettled(page);
  // Tomorrow's 9:00 taken by another patient; the week after closed for a conference.
  const visits = await readStore<Stored & { practitioner_id: string }>(page, "visits");
  const doctors = await readStore<Stored & { full_name: string }>(page, "practitioners");
  const doctorId = doctors.find((doctor) => doctor.full_name === OWNER_NAME)!.id;
  const template = visits.find((visit) => visit.practitioner_id === doctorId)!;
  await putRows(page, [
    { store: "visits", value: { ...template, id: "taken-tomorrow", visit_date: TOMORROW, position: 1, scheduled_at: cairoInstant(TOMORROW, "09:00"),
      unique_scheduled_at: cairoInstant(TOMORROW, "09:00"), status: "booked", arrived_at: null, started_at: null, ended_at: null } },
    { store: "schedule_exceptions", value: { id: "closed-next-week", practitioner_id: doctorId, date: week(1), type: "closed", start_time: null,
      end_time: null, shift_minutes: null, reason: "مؤتمر", rev: 1 } },
  ]);
  await reloadAs(page, OWNER);

  const sheet = await openBookAll(page);
  await startTomorrow(sheet);
  await expect(results(sheet).nth(0)).toContainText(`· 9:30`);
  await expect(results(sheet).nth(0)).toContainText(`9:00 ${B.takenSuffix}`);
  await expect(results(sheet).nth(1)).toContainText("مؤتمر");
  // The next session goes on from the next chosen weekday after the closed day.
  await expect(results(sheet).nth(2)).toContainText(formatSlashDayMonth(week(2)));
  await expect(sheet.getByRole("button", { name: "احجز جلستين", exact: true })).toBeVisible();

  // غيّر the closed one to the day after, at 10:00; then leave the last one out.
  await results(sheet).nth(1).getByRole("button", { name: new RegExp(`^${B.change} `) }).click();
  await results(sheet).nth(1).getByLabel(B.changeDayLabel, { exact: true }).fill(addDaysToClinicDay(week(1), 1));
  await results(sheet).nth(1).getByRole("group", { name: B.timeLabel }).locator("select").first().selectOption("10");
  await results(sheet).nth(1).getByRole("button", { name: B.changeApply, exact: true }).click();
  await expect(results(sheet).nth(1)).toContainText(`${formatSlashDayMonth(addDaysToClinicDay(week(1), 1))} · 10:00`);
  await results(sheet).nth(2).getByRole("button", { name: new RegExp(`^${B.leaveOut} `) }).click();
  await expect(results(sheet).nth(2)).toContainText(B.leftOut);
  await sheet.getByRole("button", { name: "احجز جلستين", exact: true }).click();
  await expect(sheet).toHaveCount(0);
  const sessions = page.getByRole("list", { name: PLAN_T.sessionsHeading, exact: true });
  await expect(sessions.getByText(PLAN_T.stateNext, { exact: true })).toHaveCount(1);
  await expect(sessions.getByText(PLAN_T.stateBooked, { exact: true })).toHaveCount(1);
  await expect(sessions.getByRole("listitem").filter({ has: page.getByText(formatSlashDayMonth(addDaysToClinicDay(week(1), 1)), { exact: true }) })).toContainText("10:00");
});
