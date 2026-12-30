import { expect, test, type Page } from "@playwright/test";
import { turnStrings as T } from "../src/screens/turn/strings";
import { gotoRealDay, MSG, OWNER_NAME, OWNER_PIN, QUEUE_DR, readStore, S, selectPractitioner } from "./support";

/**
 * The live turn at the front desk (TURN.md part 3; screens 34 and 35), on the
 * demo's own queue for today (db/demoTurn.ts): three done, one in the room
 * (مجدي), هالة arrived, تامر and سوسن (no phone) still at home, then more;
 * the doctor came 40 minutes late.
 */
const IN_ROOM = "مجدي سالم";
const ARRIVED = "هالة نبيل";
const NEAR = "تامر يسري";
const NO_PHONE = "سوسن رأفت";

async function openQueue(page: Page, asOwner = false) {
  await gotoRealDay(page, asOwner ? { name: OWNER_NAME, pin: OWNER_PIN } : undefined);
  await selectPractitioner(page, QUEUE_DR);
  await expect(page.getByText(S.queueSummaryCurrentTurnLabel)).toBeVisible();
}

const nearCard = (page: Page) => page.getByRole("region", { name: T.nearCardTitle, exact: true });
const preview = (page: Page) => page.getByTestId("patient-preview");

test("who is close and not here yet: nearest first, each with its turn and one button", async ({ page }) => {
  await openQueue(page);
  const rows = nearCard(page).locator("[data-turn-row]");
  await expect(rows).toHaveCount(2);
  await expect(rows.nth(0)).toContainText(NEAR);
  await expect(rows.nth(0)).toContainText(`${T.aheadHim} 2`);
  await expect(rows.nth(1)).toContainText(NO_PHONE);
  await expect(rows.nth(1)).toContainText(T.noPhone);
  await expect(rows.nth(1).getByRole("button", { name: T.moveLaterHer, exact: true })).toBeVisible();

  // "ابعت واتساب" opens the turn's own template, filled.
  await rows.nth(0).getByRole("button", { name: T.sendWhatsApp, exact: true }).click();
  const sheet = page.getByRole("dialog").last();
  await expect(sheet.getByLabel(MSG.sendBodyLabel, { exact: true })).toHaveValue(/دورك قرّب عند .*: قدامك 2/);
});

test("the demo's doctor is 40 minutes late: the late card lists who has not arrived, each with one button", async ({ page }) => {
  await openQueue(page);
  const late = page.getByRole("region", { name: T.lateListLabel, exact: true });
  await expect(page.getByText(`${T.lateTitle} 40 ${T.minutes} ${T.lateAt} د. ${QUEUE_DR}`, { exact: true })).toBeVisible();
  await expect(late.locator("[data-turn-row]")).toHaveCount(3);
  await expect(late).toContainText(NEAR);
  await expect(late).not.toContainText(ARRIVED);
  await late.locator("[data-turn-row]").filter({ hasText: NEAR }).getByRole("button", { name: T.sendWhatsApp, exact: true }).click();
  const sheet = page.getByRole("dialog").last();
  await expect(sheet.getByLabel(MSG.sendBodyLabel, { exact: true })).toHaveValue(new RegExp(`فيه تأخير النهارده حوالي 40 دقيقة عند د\\. ${QUEUE_DR}\\.`));
});

test("the patient's view follows the room at once: a call moves the number in the open preview", async ({ page }) => {
  await openQueue(page);
  await page.getByRole("button", { name: T.preview, exact: true }).click();
  await expect(preview(page)).toContainText("قدامك2");

  // عمر leaves the room: only هدى (arrived) is before منى now.
  const inRoom = page.locator('[data-visit-status="in_room"]');
  await inRoom.locator("button").filter({ hasText: IN_ROOM }).click();
  await expect(page.getByText(S.completedToastMessage)).toBeVisible();
  await expect(preview(page)).toContainText("قدامك1");

  // هدى is called in: منى is next.
  const arrived = page.locator('[data-visit-status="arrived"]').filter({ hasText: ARRIVED });
  await arrived.locator("button").filter({ hasText: ARRIVED }).click();
  await expect(preview(page)).toContainText("إنت اللي بعده");
  await expect(preview(page)).toContainText("لو لسه ماوصلتش، كلّم العيادة");
  // No name ever reaches the patient's page.
  await expect(preview(page)).not.toContainText(NEAR);
});

test("the owner sets the branch's turn: off, or the near setting", async ({ page }) => {
  await openQueue(page, true);
  await page.getByRole("button", { name: S.settingsButtonLabel, exact: true }).click();
  const settings = page.getByRole("dialog").last();
  await settings.getByRole("button", { name: T.settingsTab, exact: true }).click();
  await settings.getByRole("group", { name: T.nearTitle, exact: true }).getByRole("button", { name: "2", exact: true }).click();
  await settings.getByRole("button", { name: T.save, exact: true }).click();
  await expect(settings.getByText(T.saved)).toBeVisible();
  const [row] = await readStore<{ enabled: boolean; near_at: number }>(page, "turn_settings");
  expect(row).toMatchObject({ enabled: true, near_at: 2 });

  await settings.getByRole("group", { name: T.enabledTitle, exact: true }).getByRole("button", { name: T.off, exact: true }).click();
  await settings.getByRole("button", { name: T.save, exact: true }).click();
  await expect(settings.getByText(T.saved)).toBeVisible();
  await page.keyboard.press("Escape");
  await expect(nearCard(page)).toHaveCount(0);
});
