import { expect, test, type Locator, type Page } from "@playwright/test";
import { followUpsStrings as FU } from "../src/screens/followUps/strings";
import { addDaysToClinicDay, formatCairoDisplayDate, clinicDay } from "../src/domain/time";
import { formatSlashDayMonth } from "../src/domain/slashDate";
import { withDoctorPrefix } from "../src/screens/day/doctorName";
import {
  ASSISTANT_NAME,
  closeSheet,
  DEV_SEED_PINS,
  gotoRealDay,
  karimInRoom,
  MSG,
  openMessagesPage,
  openVisitSheet,
  OWNER_NAME,
  OWNER_PIN,
  putRows,
  readStore,
  recordWindowOpen,
  reloadAs,
  S,
  sendSheet,
  sidebar,
  SIDEBAR,
  suggestedSection,
  syncSettled,
  todayAt,
  VISIT,
} from "./support";

// Follow-ups (screen 20, and screen 23's "متابعة بعد"; docs/design-phase-2-4.md's
// P1). The demo clinic (?demo=1) carries two overdue follow-ups, one due this
// week, a stalled care plan and two lapsed patients (src/db/demoPhaseTwo.ts).

const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };
const DESK = { name: ASSISTANT_NAME, pin: DEV_SEED_PINS.assistant };
const DEMO = { overdue: ["سلوى إبراهيم", "محمود سيد"], week: "رانيا سعيد", stalled: "ياسر محمد", lapsed: ["عادل فؤاد", "نادية سمير"] };

type StoredFollowUp = { id: string; visit_id: string; patient_id: string; due_date: string; status: string; closed_reason: string | null; created_at: string };

async function openFollowUps(page: Page): Promise<void> {
  await sidebar(page).getByRole("button", { name: SIDEBAR.navFollowUps, exact: true }).click();
  await expect(tabs(page)).toBeVisible();
}

const tabs = (page: Page) => page.getByRole("group", { name: FU.tabsLabel, exact: true });
const tab = (page: Page, label: string) => tabs(page).getByRole("button", { name: new RegExp(`^${label}`) });
/** The follow-ups page's list under the chosen tab (the day screen stays mounted, hidden, beside it). */
const list = (page: Page) => page.getByRole("list", { name: new RegExp(`^(${FU.tabOverdue}|${FU.tabWeek}|${FU.tabStalled}|${FU.tabLapsed})$`) });
const row = (page: Page, name: string) => list(page).getByRole("listitem").filter({ hasText: name });
const followUpSection = (scope: Locator) => scope.getByRole("region", { name: VISIT.followUpHeading, exact: true });

test("the doctor sets a follow-up in the visit, offline, and it is still there after a reload", async ({ page }) => {
  await karimInRoom(page);
  let workspace = await openVisitSheet(page);
  const section = followUpSection(workspace);
  await expect(section).toBeVisible();
  const visitDay = clinicDay();

  await page.context().setOffline(true);
  await section.getByRole("button", { name: VISIT.followUpTwoWeeks, exact: true }).click();
  const chosen = section.getByRole("button", { name: `${VISIT.followUpTwoWeeks} · ${formatSlashDayMonth(addDaysToClinicDay(visitDay, 14))}` });
  await expect(chosen).toHaveAttribute("aria-pressed", "true");

  // Another date, then none.
  await section.getByRole("button", { name: VISIT.followUpOtherDate, exact: true }).click();
  await section.getByLabel(VISIT.followUpDateLabel, { exact: true }).fill(visitDay);
  await section.getByRole("button", { name: VISIT.followUpSetDate, exact: true }).click();
  await expect(section.getByRole("alert")).toHaveText(VISIT.followUpInvalidDate);
  const other = addDaysToClinicDay(visitDay, 20);
  await section.getByLabel(VISIT.followUpDateLabel, { exact: true }).fill(other);
  await section.getByRole("button", { name: VISIT.followUpSetDate, exact: true }).click();
  await expect(section.getByRole("button", { name: `${VISIT.followUpOtherDate} · ${formatSlashDayMonth(other)}` })).toHaveAttribute("aria-pressed", "true");

  // Back online, the writes reach the demo server and survive a reload.
  await page.context().setOffline(false);
  await syncSettled(page);
  await reloadAs(page, OWNER);
  const [stored] = await readStore<StoredFollowUp>(page, "follow_ups").then((rows) => rows.filter((followUp) => followUp.due_date === other));
  expect(stored).toMatchObject({ status: "open", due_date: other });

  workspace = await openVisitSheet(page);
  await expect(followUpSection(workspace).getByRole("button", { name: `${VISIT.followUpOtherDate} · ${formatSlashDayMonth(other)}` }))
    .toHaveAttribute("aria-pressed", "true");
  await followUpSection(workspace).getByRole("button", { name: VISIT.followUpNone, exact: true }).click();
  await expect(followUpSection(workspace).getByRole("button", { name: VISIT.followUpNone, exact: true })).toHaveAttribute("aria-pressed", "true");
  await closeSheet(workspace);
  await syncSettled(page);
  const after = (await readStore<StoredFollowUp>(page, "follow_ups")).find((followUp) => followUp.id === stored.id);
  expect(after).toMatchObject({ status: "closed", closed_reason: "not_needed" });
});

test("the front desk sees only what the doctor set, and cannot set it", async ({ page }) => {
  await karimInRoom(page);
  const workspace = await openVisitSheet(page);
  await followUpSection(workspace).getByRole("button", { name: VISIT.followUpWeek, exact: true }).click();
  await expect(followUpSection(workspace).getByRole("button", { name: new RegExp(`^${VISIT.followUpWeek} · `) }))
    .toHaveAttribute("aria-pressed", "true");
  await closeSheet(workspace);
  await syncSettled(page);

  await reloadAs(page, DESK);
  const asDesk = await openVisitSheet(page);
  await expect(followUpSection(asDesk)).toHaveCount(0);
  await expect(asDesk.getByText(`${VISIT.followUpHeading}:`)).toContainText(formatSlashDayMonth(addDaysToClinicDay(clinicDay(), 7)));
});

test("the follow-ups page lists each group with its count and the doctor and reminder on a row", async ({ page }) => {
  await gotoRealDay(page);
  await openFollowUps(page);
  await expect(page.getByRole("heading", { name: FU.cardTitle, exact: true, level: 3 })).toBeVisible();
  await expect(tab(page, FU.tabOverdue)).toHaveText(`${FU.tabOverdue}2`);
  await expect(tab(page, FU.tabWeek)).toHaveText(`${FU.tabWeek}1`);
  await expect(tab(page, FU.tabStalled)).toHaveText(`${FU.tabStalled}1`);
  await expect(tab(page, FU.tabLapsed)).toHaveText(`${FU.tabLapsed}2`);
  await expect(page.getByText("6 مرضى", { exact: true })).toBeVisible();

  // Overdue, oldest first: سلوى (20 days) then محمود (16 days, no phone).
  await expect(list(page).getByRole("listitem")).toHaveCount(2);
  await expect(list(page).getByRole("listitem").first()).toContainText(DEMO.overdue[0]);
  await expect(row(page, DEMO.overdue[0])).toContainText(`${FU.dueWas} من 20 يوم · ${withDoctorPrefix("أحمد المصري")}`);
  await expect(row(page, DEMO.overdue[1])).toContainText(FU.noPhone);
  await expect(row(page, DEMO.overdue[1]).getByRole("button", { name: FU.sendReminder })).toHaveCount(0);

  await tab(page, FU.tabWeek).click();
  await expect(row(page, DEMO.week)).toContainText(`${FU.dueIs} بعد 4 أيام`);

  await tab(page, FU.tabStalled).click();
  await expect(row(page, DEMO.stalled)).toContainText(`علاج طبيعي للركبة · ${FU.stalledDoneHim} 3 ${FU.stalledOf} 6 · ${FU.stalledHim} من`);
  await expect(page.getByText(FU.tileValueLeft, { exact: true })).toHaveCount(0);

  await tab(page, FU.tabLapsed).click();
  await expect(list(page).getByRole("listitem").first()).toContainText(DEMO.lapsed[0]);
  await expect(list(page).getByRole("listitem").nth(1)).toContainText(DEMO.lapsed[1]);
});

test("the owner sees the stalled plans' value; a reminder opens WhatsApp with the due date and is said on the row", async ({ page }) => {
  await recordWindowOpen(page);
  await gotoRealDay(page, OWNER);
  await openFollowUps(page);
  await tab(page, FU.tabStalled).click();
  await expect(page.getByText(FU.tileValueLeft, { exact: true })).toBeVisible();
  await expect(page.getByText(FU.tileSessionsLeft, { exact: true })).toBeVisible();

  await tab(page, FU.tabOverdue).click();
  await row(page, DEMO.overdue[0]).getByRole("button", { name: FU.sendReminder, exact: true }).click();
  const sheet = sendSheet(page);
  const due = addDaysToClinicDay(clinicDay(), -20);
  expect(await sheet.getByLabel(MSG.sendBodyLabel, { exact: true }).inputValue()).toContain(`ميعاد متابعتك يوم ${formatCairoDisplayDate(due)}`);
  await sheet.getByRole("button", { name: MSG.openWhatsApp, exact: true }).click();
  await expect(sheet).toBeHidden();
  await expect(row(page, DEMO.overdue[0])).toContainText(`${FU.remindedHer} النهارده`);
  const messages = await readStore<{ template_key: string }>(page, "messages");
  expect(messages.map((message) => message.template_key)).toContain("followup_due");
});

test("closing asks why and the row leaves; booking from a row takes it off the list", async ({ page }) => {
  // Before the seeded schedule opens, so today's first slot is free whatever the hour.
  await page.clock.install({ time: todayAt("08:30") });
  await gotoRealDay(page);
  await openFollowUps(page);
  await row(page, DEMO.overdue[1]).getByRole("button", { name: FU.close, exact: true }).click();
  const question = page.getByRole("group", { name: FU.closeQuestion, exact: true });
  await question.getByRole("button", { name: FU.closeBack, exact: true }).click();
  await expect(question).toHaveCount(0);
  await row(page, DEMO.overdue[1]).getByRole("button", { name: FU.close, exact: true }).click();
  await question.getByRole("button", { name: FU.closeUnreachable, exact: true }).click();
  await expect(row(page, DEMO.overdue[1])).toHaveCount(0);
  await expect(tab(page, FU.tabOverdue)).toHaveText(`${FU.tabOverdue}1`);

  // Booking: the patient is already chosen; the first open slot books her.
  await row(page, DEMO.overdue[0]).getByRole("button", { name: FU.book, exact: true }).click();
  const booking = page.getByRole("dialog").last();
  await expect(booking).toContainText(DEMO.overdue[0]);
  await booking.getByRole("button", { name: /^\d{1,2}:\d{2}$/ }).first().click();
  await booking.getByRole("button", { name: S.bookingConfirmButton, exact: true }).click();
  await expect(booking).toBeHidden();
  await expect(row(page, DEMO.overdue[0])).toHaveCount(0);
  await expect(tab(page, FU.tabOverdue)).toHaveText(`${FU.tabOverdue}0`);
  await expect(page.getByText(FU.emptyOverdue, { exact: true })).toBeVisible();

  // Both writes are on the device and reach the demo server; a reload keeps them.
  await syncSettled(page);
  await reloadAs(page, DESK);
  await openFollowUps(page);
  await expect(tab(page, FU.tabOverdue)).toHaveText(`${FU.tabOverdue}0`);
  const closed = (await readStore<StoredFollowUp>(page, "follow_ups")).find((followUp) => followUp.closed_reason === "unreachable");
  expect(closed?.status).toBe("closed");
});

test("a row closed offline leaves the list at once, and its close is pushed once", async ({ page }) => {
  await gotoRealDay(page);
  await syncSettled(page);
  await openFollowUps(page);
  const followUpOps = async () =>
    (await readStore<{ entity: string; synced_at: string | null }>(page, "sync_ops")).filter((op) => op.entity === "follow_ups");
  const before = (await followUpOps()).length;
  await page.context().setOffline(true);
  await row(page, DEMO.overdue[0]).getByRole("button", { name: FU.close, exact: true }).click();
  await page.getByRole("group", { name: FU.closeQuestion, exact: true }).getByRole("button", { name: FU.closeRefused, exact: true }).click();
  await expect(row(page, DEMO.overdue[0])).toHaveCount(0);
  await expect(tab(page, FU.tabOverdue)).toHaveText(`${FU.tabOverdue}1`);

  // The demo's transport is in the page, so the close is queued once and pushed once.
  await page.context().setOffline(false);
  await syncSettled(page);
  const pushed = await followUpOps();
  expect(pushed).toHaveLength(before + 1);
  expect(pushed.every((op) => op.synced_at !== null)).toBe(true);
  await reloadAs(page, DESK);
  await openFollowUps(page);
  await expect(tab(page, FU.tabOverdue)).toHaveText(`${FU.tabOverdue}1`);
  await expect(row(page, DEMO.overdue[0])).toHaveCount(0);
  const closed = (await readStore<StoredFollowUp>(page, "follow_ups")).find((followUp) => followUp.closed_reason === "refused");
  expect(closed?.status).toBe("closed");
});

test("مقترح النهارده suggests a follow-up due today, once", async ({ page }) => {
  await recordWindowOpen(page);
  await gotoRealDay(page);
  await syncSettled(page);
  const followUps = await readStore<StoredFollowUp>(page, "follow_ups");
  const week = followUps.find((followUp) => followUp.due_date > clinicDay())!;
  await putRows(page, [{ store: "follow_ups", value: { ...week, due_date: clinicDay() } }]);
  await reloadAs(page, DESK);

  await openMessagesPage(page);
  const suggestion = suggestedSection(page).getByRole("listitem").filter({ hasText: DEMO.week });
  await expect(suggestion).toContainText("متابعة النهارده");
  await suggestion.getByRole("button", { name: MSG.suggestedSendAction, exact: true }).click();
  await sendSheet(page).getByRole("button", { name: MSG.openWhatsApp, exact: true }).click();
  await expect(suggestion).toHaveCount(0);
});

test("an open messages page updates a due follow-up at 06:00 Cairo", async ({ page }) => {
  const clinicDate = "2026-12-31";
  await page.clock.install({ time: new Date("2027-01-01T03:59:00Z") });
  await gotoRealDay(page);
  await syncSettled(page);
  const followUps = await readStore<StoredFollowUp>(page, "follow_ups");
  const week = followUps.find((followUp) => followUp.due_date > clinicDate)!;
  await putRows(page, [{ store: "follow_ups", value: { ...week, due_date: clinicDate } }]);
  await reloadAs(page, DESK);
  await openMessagesPage(page);
  const suggestion = suggestedSection(page).getByRole("listitem").filter({ hasText: DEMO.week });
  await expect(suggestion).toContainText("متابعة النهارده");

  await page.context().setOffline(true);
  await page.clock.fastForward("01:05");
  await expect(suggestion).toContainText("متابعة كانت امبارح");
});
