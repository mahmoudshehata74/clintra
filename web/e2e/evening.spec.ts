import { expect, test, type Page } from "@playwright/test";
import { formatAppBarDate } from "../src/components/appBarDate";
import { formatWeekdayDayMonth } from "../src/domain/displayDate";
import { expectNoHorizontalScroll } from "./interaction";
import {
  gotoRealDay,
  invoiceTotals,
  labeledRowValue,
  lockOverlay,
  login,
  OWNER_NAME,
  OWNER_PIN,
  parsePounds,
  PATIENTS,
  pickSearchResult,
  QUEUE_DR,
  rowFor,
  S,
  selectPractitioner,
  setTimeField,
  sidebar,
  SIDEBAR,
  SLOTS_DR,
} from "./support";

/**
 * START-5: an evening clinic that works past midnight. The demo's queue doctor works Thursday 31 December 2026 from
 * 20:00 to 01:00 (set through the settings, as an owner would); the page's clock is pinned and moved on. At 00:30 the
 * evening's queue is still today's: the next number, a payment, a reload and offline all stay on Thursday, and the day
 * close closes Thursday. At 06:00 the day screen moves to Friday. Cairo is UTC+2 in December.
 */
const THURSDAY = "2026-12-31";
const FRIDAY = "2027-01-01";
const IN_ROOM = "مجدي سالم";
const AT_21_00 = new Date("2026-12-31T19:00:00Z");
const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };

/** After the clock moved on, the idle lock may have closed the app: open it again as the owner, on the queue. */
async function unlockIfLocked(page: Page, doctor: string = QUEUE_DR): Promise<void> {
  if (await lockOverlay(page).isVisible()) {
    await login(page, OWNER);
    await sidebar(page).getByRole("button", { name: SIDEBAR.navDay, exact: true }).click();
    await selectPractitioner(page, doctor);
  }
}

async function addToQueue(page: Page, name: string, number: number): Promise<void> {
  await page.getByRole("button", { name: S.addToQueueButtonLabel, exact: true }).first().click();
  const dialog = page.getByRole("dialog");
  await dialog.getByPlaceholder(S.bookingSearchPlaceholder).fill(name);
  await pickSearchResult(dialog, name);
  await expect(dialog).toContainText(`${S.addToQueueConfirmPrefix} ${number}`);
  await dialog.getByRole("button", { name: S.addToQueueConfirmButton, exact: true }).click();
  await expect(dialog).toBeHidden();
  await expect(rowFor(page, name)).toBeVisible();
}

const dateLine = (day: string) => formatAppBarDate(day).dateLine;

test("an evening clinic keeps its day past midnight until 06:00", async ({ page, context }) => {
  test.setTimeout(180_000);
  await page.addInitScript(() => {
    window.print = () => {};
  });
  await page.clock.install({ time: AT_21_00 });
  await gotoRealDay(page, OWNER);
  await selectPractitioner(page, QUEUE_DR);
  await expect(rowFor(page, IN_ROOM)).toBeVisible();

  // Thursday's hours become 20:00 to 01:00: an end before the start is the next morning.
  await page.getByRole("button", { name: S.settingsButtonLabel, exact: true }).click();
  const settings = page.getByRole("dialog");
  await settings.getByRole("button", { name: S.settingsHoursTab, exact: true }).click();
  const thursday = settings.getByRole("listitem").filter({ hasText: S.weekdayNames[4] });
  await thursday.getByRole("button", { name: S.hoursEditAction, exact: true }).click();
  await setTimeField(thursday, S.hoursStartLabel, "20:00");
  await setTimeField(thursday, S.hoursEndLabel, "01:00");
  await thursday.getByRole("button", { name: S.settingsSaveAction, exact: true }).click();
  await expect(thursday).toContainText("20:00 — 01:00");
  await page.keyboard.press("Escape");
  await expect(settings).toBeHidden();

  // 00:30: still Thursday, the queue still there.
  await page.clock.fastForward("03:30:00");
  await unlockIfLocked(page);
  await expect(page.getByRole("banner")).toContainText(dateLine(THURSDAY));
  await expect(rowFor(page, IN_ROOM)).toBeVisible();

  // The next number goes on from the evening's: nine are booked, this is the tenth.
  await addToQueue(page, PATIENTS.karim, 10);

  // A payment at 00:30 is Thursday's.
  const inRoom = rowFor(page, IN_ROOM);
  await inRoom.locator("button").filter({ hasText: IN_ROOM }).click();
  await expect(page.getByText(S.completedToastMessage)).toBeVisible();
  await inRoom.getByRole("button", { name: S.menuOpenAriaLabel, exact: true }).click();
  await page.getByRole("menuitem", { name: S.invoiceMenuLabel, exact: true }).click();
  const invoice = page.getByRole("dialog");
  const total = parsePounds(await labeledRowValue(invoiceTotals(invoice), S.invoiceTotalLabel));
  await invoice.getByRole("button", { name: S.recordPaymentAction }).click();
  const payment = page.getByRole("dialog").last();
  await payment.getByRole("textbox").first().fill(String(total));
  await payment.getByRole("button", { name: S.paymentMethodCash, exact: true }).click();
  await payment.getByRole("button", { name: S.paymentConfirmButton, exact: true }).click();
  await expect(page.getByText(S.invoiceStatusPaid).first()).toBeVisible();
  await page.keyboard.press("Escape");

  // A reload at 00:30 opens Thursday again.
  await page.reload();
  await login(page, OWNER);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navDay, exact: true }).click();
  await selectPractitioner(page, QUEUE_DR);
  await expect(page.getByRole("banner")).toContainText(dateLine(THURSDAY));
  await expect(rowFor(page, PATIENTS.karim)).toBeVisible();

  // Offline, the queue goes on.
  await context.setOffline(true);
  await addToQueue(page, PATIENTS.yasmin, 11);
  await context.setOffline(false);

  // The day close closes Thursday, with the payment made after midnight.
  await page.getByRole("button", { name: S.cashCloseButtonLabel, exact: true }).click();
  const close = page.getByRole("dialog");
  await expect(close).toContainText(`${S.cashCloseHeadTitlePrefix} ${formatWeekdayDayMonth(THURSDAY)}`);
  await expect(close.getByText(S.cashClosePastDueSectionTitle)).toHaveCount(0);
  await close.getByPlaceholder(S.cashCloseCollectedPlaceholder).fill(String(total));
  await expect(close.getByText(S.cashCloseMatchedTitle)).toBeVisible();
  await close.getByRole("button", { name: S.cashCloseConfirmButton, exact: true }).last().click();
  await expect(page.getByText(S.cashCloseToastMessage)).toBeVisible();
  await expect(close).toBeHidden();

  // 06:00: Friday, a new day of its own.
  await page.clock.fastForward("05:30:00");
  await unlockIfLocked(page);
  await expect(page.getByRole("banner")).toContainText(dateLine(FRIDAY));
  await expect(rowFor(page, IN_ROOM)).toHaveCount(0);
  await expect(rowFor(page, PATIENTS.karim)).toHaveCount(0);
});

test("a slot at 00:30 is listed after 23:30 and booked with the real date and which night; at 00:40 a walk-in takes 01:00", async ({ page }) => {
  await page.clock.install({ time: AT_21_00 });
  await gotoRealDay(page, OWNER);
  await selectPractitioner(page, SLOTS_DR);
  await page.getByRole("button", { name: S.settingsButtonLabel, exact: true }).click();
  const settings = page.getByRole("dialog");
  await settings.getByRole("button", { name: S.settingsHoursTab, exact: true }).click();
  const thursday = settings.getByRole("listitem").filter({ hasText: S.weekdayNames[4] });
  await thursday.getByRole("button", { name: S.hoursEditAction, exact: true }).click();
  await setTimeField(thursday, S.hoursStartLabel, "20:00");
  await setTimeField(thursday, S.hoursEndLabel, "01:30");
  await thursday.getByRole("button", { name: S.settingsSaveAction, exact: true }).click();
  await expect(thursday).toContainText("20:00 — 01:30");
  await page.keyboard.press("Escape");

  await page.clock.fastForward("02:50:00");
  await unlockIfLocked(page, SLOTS_DR);
  await page.getByRole("button", { name: S.bookingRunButtonLabel, exact: true }).click();
  const dialog = page.getByRole("dialog");
  await dialog.getByPlaceholder(S.bookingSearchPlaceholder).fill(PATIENTS.karim);
  await pickSearchResult(dialog, PATIENTS.karim);
  // The evening's slots run on past midnight, in order.
  const slots = await dialog.getByRole("button", { name: /^\d{2}:\d{2}$/ }).allTextContents();
  expect(slots.slice(-4)).toEqual(["23:30", "00:00", "00:30", "01:00"]);
  await dialog.getByRole("button", { name: "00:30", exact: true }).click();
  const night = dialog.getByText("الجمعة 12:30 بعد نص الليل (ليلة الخميس على الجمعة)", { exact: true });
  await expect(night).toBeVisible();
  const viewport = page.viewportSize();
  if (viewport && viewport.width < 400) {
    await page.setViewportSize({ ...viewport, width: 320 });
    await expect(night).toBeVisible();
    const textBounds = await night.evaluate((line) => {
      const range = document.createRange();
      range.selectNodeContents(line);
      const text = range.getBoundingClientRect();
      return { left: text.left, right: text.right };
    });
    const sheetBounds = await dialog.boundingBox();
    if (sheetBounds === null) throw new Error("The booking sheet is hidden at 320 px");
    expect(textBounds.left).toBeGreaterThanOrEqual(sheetBounds.x);
    expect(textBounds.right).toBeLessThanOrEqual(sheetBounds.x + sheetBounds.width);
    await expectNoHorizontalScroll(page);
    await page.setViewportSize(viewport);
  }
  await dialog.getByRole("button", { name: S.bookingConfirmButton, exact: true }).click();
  await expect(dialog).toBeHidden();
  await expect(rowFor(page, PATIENTS.karim)).toContainText("00:30");
  await expect(page.getByRole("banner")).toContainText(dateLine(THURSDAY));

  // 00:40: a walk-in goes to the next free slot of the evening, 01:00, written with the night it is.
  await page.clock.fastForward("50:00");
  await unlockIfLocked(page, SLOTS_DR);
  await page.getByRole("button", { name: S.walkInButtonLabel, exact: true }).click();
  const walkIn = page.getByRole("dialog");
  await walkIn.getByPlaceholder(S.bookingSearchPlaceholder).fill(PATIENTS.yasmin);
  await pickSearchResult(walkIn, PATIENTS.yasmin);
  await expect(walkIn).toContainText("الجمعة 1:00 بعد نص الليل (ليلة الخميس على الجمعة)");
  await walkIn.getByRole("button", { name: S.bookingConfirmButton, exact: true }).click();
  await expect(walkIn).toBeHidden();
  await expect(rowFor(page, PATIENTS.yasmin)).toContainText("01:00");
  await expect(page.getByRole("banner")).toContainText(dateLine(THURSDAY));
});
