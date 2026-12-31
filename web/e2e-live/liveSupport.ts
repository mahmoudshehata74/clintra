import { expect, type Browser, type BrowserContext, type Page } from "@playwright/test";
import { readFileSync } from "node:fs";
import { registrationStrings } from "../src/auth/registrationStrings";
import { cairoInstant, todayInCairo, weekdayOf, type ClinicDay } from "../src/domain/time";
import { lockOverlay, login, putRows, readStore, rowFor, S, sidebar, SIDEBAR } from "../e2e/support";
import { mintCode, type LiveOrg } from "./liveServer";

export interface Device {
  name: string;
  context: BrowserContext;
  page: Page;
  /** Uncaught page errors on this device; console noise from failed requests is expected while offline. */
  errors: string[];
}

const identityText = JSON.parse(readFileSync(new URL("../../contract/identity-strings.json", import.meta.url), "utf8")) as Record<string, string>;

/**
 * On an enforced clinic's first device: "إنشاء حسابك" with the owner's
 * username, password and PIN, then the confirmation with the username.
 */
export async function createOwnerAccount(page: Page, org: LiveOrg): Promise<void> {
  const dialog = page.getByRole("dialog", { name: identityText.ownerSetupTitle });
  await dialog.getByLabel(identityText.username).fill(org.ownerUsername);
  await dialog.getByLabel(identityText.password, { exact: true }).fill(org.ownerPassword);
  await dialog.getByLabel(identityText.confirmPassword).fill(org.ownerPassword);
  await dialog.getByLabel(identityText.pin, { exact: true }).fill(org.ownerPin);
  await dialog.getByLabel(identityText.confirmPin).fill(org.ownerPin);
  await dialog.getByRole("button", { name: identityText.save }).click();
  await expect(dialog.locator("[data-owner-username]")).toHaveText(org.ownerUsername);
  await dialog.getByRole("button", { name: identityText.ownerSetupContinue }).click();
  await expect(dialog).toHaveCount(0);
  org.ownerReady = true;
}

/**
 * Signs in on this device's lock screen with an account; `pin` is asked for
 * when the account has none for this device yet, and `newPassword` when the
 * password is a temporary one.
 */
export async function accountSignIn(page: Page, account: { username: string; password: string; pin?: string; newPassword?: string }): Promise<void> {
  const lock = lockOverlay(page);
  await lock.getByRole("button", { name: identityText.signIn }).click();
  await lock.getByLabel(identityText.username).fill(account.username);
  await lock.getByLabel(identityText.password, { exact: true }).fill(account.password);
  await lock.getByRole("button", { name: identityText.submitSignIn, exact: true }).click();
  if (account.newPassword) {
    await lock.getByLabel(identityText.currentPassword).fill(account.password);
    await lock.getByLabel(identityText.newPassword).fill(account.newPassword);
    await lock.getByLabel(identityText.confirmPassword).fill(account.newPassword);
    await lock.getByRole("button", { name: identityText.save }).click();
  }
  if (account.pin) {
    await lock.getByLabel(identityText.pin, { exact: true }).fill(account.pin);
    await lock.getByLabel(identityText.confirmPin).fill(account.pin);
    await lock.getByRole("button", { name: identityText.save }).click();
  }
}

/**
 * From the owner's settings on `device`: gives the staff member `staffName` a
 * username and a temporary password (each confirmed with the owner's
 * password), and returns the temporary password the screen shows once.
 */
export async function giveStaffAccount(device: Device, org: LiveOrg, staffName: string, username: string): Promise<string> {
  const { page } = device;
  await sidebar(page).getByRole("button", { name: SIDEBAR.navSettings, exact: true }).click();
  const settings = page.getByRole("dialog");
  await settings.getByRole("button", { name: S.settingsStaffTab, exact: true }).click();
  const row = settings.getByRole("listitem").filter({ hasText: staffName });
  await row.getByRole("button", { name: identityText.username, exact: true }).click();
  await row.getByLabel(identityText.username, { exact: true }).fill(username);
  await row.getByLabel(identityText.stepUpPassword).fill(org.ownerPassword);
  await row.getByRole("button", { name: identityText.confirm, exact: true }).click();
  await row.getByRole("button", { name: identityText.reset, exact: true }).click();
  await row.getByLabel(identityText.stepUpPassword).fill(org.ownerPassword);
  await row.getByRole("button", { name: identityText.confirm, exact: true }).click();
  const temporary = await row.getByLabel(identityText.temporary).inputValue();
  expect(temporary).not.toBe("");
  await page.keyboard.press("Escape");
  await expect(settings).toBeHidden();
  return temporary;
}

/**
 * A new browser context registered as one more device of `org`, unlocked as
 * its owner: with the PIN on a legacy clinic; on an enforced one the first
 * device creates the owner's account and every later one signs in with it.
 */
export async function openDevice(browser: Browser, org: LiveOrg, name: string): Promise<Device> {
  const code = await mintCode(org);
  const context = await browser.newContext();
  const page = await context.newPage();
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await page.goto("/");
  const card = page.getByRole("dialog", { name: registrationStrings.formAria });
  await card.getByLabel(registrationStrings.codeLabel).fill(code);
  await card.getByLabel(registrationStrings.phoneLabel).fill(org.ownerPhone);
  await card.getByRole("button", { name: registrationStrings.submitLabel, exact: true }).click();
  await expect(page.getByText(`${registrationStrings.confirmationPrefix} ${org.clinicName}`)).toBeVisible();
  await page.getByRole("button", { name: registrationStrings.startLabel, exact: true }).click();
  if (org.legacy) {
    await login(page, { name: org.ownerName, pin: org.ownerPin });
  } else if (!org.ownerReady) {
    await createOwnerAccount(page, org);
  } else {
    await accountSignIn(page, { username: org.ownerUsername, password: org.ownerPassword });
  }
  await expect(page.getByRole("banner").getByText(org.ownerName, { exact: true })).toBeVisible();
  await sidebar(page).getByRole("button", { name: SIDEBAR.navDay, exact: true }).click();
  return { name, context, page, errors };
}

/** Asks for a sync cycle now, as coming back to the tab does (sync/engine.ts's visibilitychange handler). */
export async function nudge(device: Device): Promise<void> {
  await device.page.evaluate(() => document.dispatchEvent(new Event("visibilitychange")));
}

/** Waits until `read` (nudging the devices each time) returns `expected`. */
export async function eventually<T>(devices: readonly Device[], read: () => Promise<T>, expected: T, message?: string): Promise<void> {
  await expect
    .poll(
      async () => {
        for (const device of devices) {
          await nudge(device);
        }
        return read();
      },
      { message, timeout: 60_000, intervals: [500, 1000, 2000] },
    )
    .toEqual(expected);
}

/** Every write so far pushed: no sync op left unsent. */
export async function pushed(device: Device): Promise<boolean> {
  const ops = await readStore<{ synced_at: string | null }>(device.page, "sync_ops");
  return ops.every((op) => op.synced_at !== null);
}

/**
 * This device's first pull has landed: its pull cursor is written (the
 * engine writes it only after applying a page, sync/engine.ts's
 * runPullCycle) and today's schedules are on the device, so its grid has
 * slots to book.
 */
export async function firstPullLanded(device: Device): Promise<boolean> {
  const [row] = await readStore<{ pull_cursor: string | null }>(device.page, "device");
  const schedules = await readStore<{ id: string }>(device.page, "schedules");
  return (row?.pull_cursor ?? null) !== null && schedules.length > 0;
}

/** How many day-grid rows show `name`. */
export function rowCount(device: Device, name: string): Promise<number> {
  return rowFor(device.page, name).count();
}

/** The status word on `name`'s row (one of the statuses given), or null. */
export async function rowStatus(device: Device, name: string, statuses: readonly string[]): Promise<string | null> {
  const text = (await rowFor(device.page, name).first().innerText().catch(() => "")) ?? "";
  return statuses.find((status) => text.includes(status)) ?? null;
}

/** This device's number series letter ("" for series 1), as invoiceNumber.ts shows it. */
export async function seriesLetter(device: Device): Promise<string> {
  const [row] = await readStore<{ series: number | null }>(device.page, "device");
  const series = row?.series ?? 1;
  return series === 1 ? "" : String.fromCharCode(64 + series);
}

/**
 * The organization's first device sets up what provisioning leaves out:
 * today a working day (09:00–17:00, 30-minute slots — the editor's
 * defaults) and one service, both through the owner's settings.
 */
/**
 * The owner, who is the clinic's doctor, links their membership to their
 * doctor in settings ("الطبيب المرتبط"): on an enforced clinic only a
 * visit's own doctor writes its clinical form.
 */
export async function linkOwnerToDoctor(device: Device, org: LiveOrg): Promise<void> {
  const { page } = device;
  await sidebar(page).getByRole("button", { name: SIDEBAR.navSettings, exact: true }).click();
  const settings = page.getByRole("dialog");
  await settings.getByRole("button", { name: S.settingsStaffTab, exact: true }).click();
  const row = settings.getByRole("listitem").filter({ hasText: org.ownerName });
  await row.getByRole("button", { name: "الطبيب المرتبط", exact: true }).click();
  await row.getByLabel("الطبيب المرتبط", { exact: true }).selectOption({ label: org.ownerName });
  await row.getByRole("button", { name: "حفظ الطبيب المرتبط", exact: true }).click();
  await expect(row.locator("[data-member-practitioner-editor]")).toHaveCount(0);
  await page.keyboard.press("Escape");
  await expect(settings).toBeHidden();
}

export async function setUpClinic(device: Device): Promise<void> {
  const { page } = device;
  await sidebar(page).getByRole("button", { name: SIDEBAR.navSettings, exact: true }).click();
  const settings = page.getByRole("dialog");
  const weekday = S.weekdayNames[weekdayOf(todayInCairo())];
  const today = settings.getByRole("listitem").filter({ hasText: weekday });
  await today.getByRole("button", { name: S.hoursEditAction, exact: true }).click();
  await today.getByRole("button", { name: S.hoursAddWorkingDayAction, exact: true }).click();
  await expect(today).not.toContainText(S.hoursModeDayOff);
  await settings.getByRole("button", { name: S.settingsServicesTab, exact: true }).click();
  await settings.getByRole("button", { name: S.serviceNewAction, exact: true }).click();
  await settings.getByLabel(S.serviceNameLabel, { exact: true }).fill("كشف عام");
  await settings.getByLabel(S.serviceDurationLabel, { exact: true }).fill("30");
  await settings.getByLabel(S.serviceBasePriceLabel, { exact: true }).fill("300");
  await settings.getByRole("button", { name: S.settingsSaveAction, exact: true }).click();
  await expect(settings.getByRole("listitem").filter({ hasText: "كشف عام" })).toBeVisible();
  await page.keyboard.press("Escape");
  await expect(settings).toBeHidden();
}

/** Books a new patient into the empty slot at `time` (or the first one), as the "كشف عام" service. */
export async function bookNew(device: Device, name: string, time?: string): Promise<void> {
  const { page } = device;
  if (time) {
    await page.locator(`button[data-slot-time="${time}"]`).click();
  } else {
    await page.getByRole("button", { name: S.bookingRunButtonLabel, exact: true }).click();
  }
  const dialog = page.getByRole("dialog");
  await dialog.getByPlaceholder(S.bookingSearchPlaceholder).fill(name);
  await dialog.getByRole("button", { name: S.newPatientButtonPrefix }).click();
  await dialog.getByRole("button", { name: S.newPatientSubmitButton, exact: true }).click();
  if (!time) {
    await dialog.getByRole("button", { name: /^\d{1,2}:\d{2}$/ }).first().click();
  }
  const service = dialog.getByRole("button", { name: /^كشف عام ·/ });
  if (await service.count()) {
    await service.click();
  }
  await dialog.getByRole("button", { name: S.bookingConfirmButton, exact: true }).click();
  await expect(dialog).toBeHidden();
  await expect(rowFor(page, name)).toBeVisible();
}

/** The first empty slot's time on this device's grid. */
export async function firstEmptySlotTime(device: Device): Promise<string> {
  const time = await device.page.locator("button[data-slot-time]").first().getAttribute("data-slot-time");
  if (!time) {
    throw new Error("no empty slot left");
  }
  return time;
}

/**
 * Today's working day goes to queue mode now, through the real protocol:
 * the settings switch only takes effect from tomorrow (docs/bug-hunt.md's
 * A-03), so `device` writes today's schedule rows in queue mode straight
 * into its store with one sync op each (an ordinary owner write the
 * server accepts and ledgers), and reloads so its screens read them.
 * Every other device receives them by pull.
 */
export async function queueToday(device: Device, org: LiveOrg): Promise<void> {
  const weekday = weekdayOf(todayInCairo());
  const [deviceRow] = await readStore<{ id: string; membership_id: string }>(device.page, "device");
  const schedules = (await readStore<Record<string, unknown> & { id: string; weekday: number; rev: number }>(device.page, "schedules")).filter(
    (row) => row.weekday === weekday,
  );
  expect(schedules.length, "today is a working day").toBeGreaterThan(0);
  const now = Date.now();
  await putRows(
    device.page,
    schedules.flatMap((row, index) => {
      const after = { ...row, mode: "queue", next_mode: null, next_mode_from: null };
      return [
        { store: "schedules", value: after },
        {
          store: "sync_ops",
          value: {
            op_id: crypto.randomUUID(),
            entity: "schedules",
            entity_id: row.id,
            action: "update",
            payload: after,
            device_id: deviceRow.id,
          // The owner's write, signed by the engine with the owner's key after the reload's sign-in.
          actor_membership_id: deviceRow.membership_id,
            created_at: new Date(now + index).toISOString(),
            synced_at: null,
            base_rev: row.rev,
            failure_count: 0,
            next_retry_at: null,
          },
        },
      ];
    }),
  );
  await device.page.reload();
  await login(device.page, { name: org.ownerName, pin: org.ownerPin });
  await expect(device.page.getByText(S.queueSummaryCurrentTurnLabel)).toBeVisible();
}

/** Adds a new patient to today's queue as a walk-in ("مريض جه دلوقتي"): already arrived. */
export async function walkIn(device: Device, name: string): Promise<void> {
  const { page } = device;
  await page.getByRole("button", { name: S.walkInButtonLabel, exact: true }).click();
  const dialog = page.getByRole("dialog");
  await dialog.getByPlaceholder(S.bookingSearchPlaceholder).fill(name);
  await dialog.getByRole("button", { name: S.newPatientButtonPrefix }).click();
  await dialog.getByRole("button", { name: S.newPatientSubmitButton, exact: true }).click();
  const service = dialog.getByRole("button", { name: /^كشف عام ·/ });
  if (await service.count()) {
    await service.click();
  }
  await dialog.getByRole("button", { name: S.addToQueueConfirmButton, exact: true }).click();
  await expect(dialog).toBeHidden();
  await expect(rowFor(page, name)).toHaveAttribute("data-visit-status", "arrived");
}

/** Books a new patient into today's queue from home ("إضافة للدور"): booked, not arrived. */
export async function bookQueue(device: Device, name: string): Promise<void> {
  const { page } = device;
  await page.getByRole("button", { name: S.addToQueueButtonLabel, exact: true }).click();
  const dialog = page.getByRole("dialog");
  await dialog.getByPlaceholder(S.bookingSearchPlaceholder).fill(name);
  await dialog.getByRole("button", { name: S.newPatientButtonPrefix }).click();
  await dialog.getByRole("button", { name: S.newPatientSubmitButton, exact: true }).click();
  const service = dialog.getByRole("button", { name: /^كشف عام ·/ });
  if (await service.count()) {
    await service.click();
  }
  await dialog.getByRole("button", { name: S.addToQueueConfirmButton, exact: true }).click();
  await expect(dialog).toBeHidden();
  await expect(rowFor(page, name)).toHaveAttribute("data-visit-status", "booked");
}

/** The queue's rows on `device`, top to bottom, as the names among `names` they show. */
export async function queueOrderOf(device: Device, names: readonly string[]): Promise<string[]> {
  const rows = await device.page.locator("li[data-visit-row-id]").allInnerTexts();
  return rows.map((text) => names.find((name) => text.includes(name))).filter((name): name is string => name !== undefined);
}

/**
 * Books visits on `date` for today's doctor straight into `device`'s store,
 * one create op each, in the order given — so their positions follow that
 * order, not their times, as slot bookings made one after another do — and
 * reloads so its screens read them. Each copies one of today's visits (its
 * patient, doctor, service and location); every other device receives them
 * by pull. Resolves to the new visits' ids, in the order given.
 */
export async function bookDirect(device: Device, org: LiveOrg, date: ClinicDay, times: readonly string[]): Promise<string[]> {
  const [deviceRow] = await readStore<{ id: string; membership_id: string }>(device.page, "device");
  const visits = await readStore<Record<string, unknown> & { id: string; visit_date: string; practitioner_id: string; position: number }>(device.page, "visits");
  const template = visits.find((visit) => visit.visit_date === todayInCairo());
  expect(template, "a visit today to copy").toBeDefined();
  const taken = visits.filter((visit) => visit.visit_date === date && visit.practitioner_id === template!.practitioner_id);
  const firstPosition = taken.reduce((max, visit) => Math.max(max, visit.position), 0) + 1;
  const now = Date.now();
  const created = times.map((time, index) => {
    const id = crypto.randomUUID();
    const scheduledAt = cairoInstant(date, time);
    const value = {
      ...template,
      id,
      visit_date: date,
      position: firstPosition + index,
      scheduled_at: scheduledAt,
      unique_scheduled_at: scheduledAt,
      status: "booked",
      is_overbooked: false,
      source: "phone",
      arrived_at: null,
      started_at: null,
      ended_at: null,
      cancel_reason: null,
      rescheduled_from: null,
      care_plan_item_id: null,
      // The owner's booking, like the op below: the template is whichever of today's visits
      // IndexedDB lists first, so its creator is anyone's, and the server refuses a creator
      // other than the signed-in person (actor_mismatch).
      created_by: deviceRow.membership_id,
      created_at: new Date(now).toISOString(),
      rev: 1,
    };
    return { id, value, index };
  });
  await putRows(
    device.page,
    created.flatMap(({ id, value, index }) => [
      { store: "visits", value },
      {
        store: "sync_ops",
        value: {
          op_id: crypto.randomUUID(),
          entity: "visits",
          entity_id: id,
          action: "create",
          payload: value,
          device_id: deviceRow.id,
          // The owner's write, signed by the engine with the owner's key after the reload's sign-in.
          actor_membership_id: deviceRow.membership_id,
          created_at: new Date(now + index).toISOString(),
          synced_at: null,
          base_rev: null,
          failure_count: 0,
          next_retry_at: null,
        },
      },
    ]),
  );
  await device.page.reload();
  await login(device.page, { name: org.ownerName, pin: org.ownerPin });
  return created.map(({ id }) => id);
}
