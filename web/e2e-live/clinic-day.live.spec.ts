import { expect, test, type Page } from "@playwright/test";
import { formatAppBarDate } from "../src/components/appBarDate";
import { shotDirectory } from "../e2e/browserArtifacts";
import { login, readStore, rowFor, S, setTimeField, sidebar, SIDEBAR } from "../e2e/support";
import { addDaysToClinicDay, clinicDay, clinicInstant, weekdayOf } from "../src/domain/time";
import { eventually, openDevice, queueToday, setUpClinic, walkIn, type Device } from "./liveSupport";
import { provisionOrg, removeLiveOrgs, startApi, stopApi, type LiveOrg } from "./liveServer";

/**
 * START-5's live run: an evening clinic, 20:00 to 01:00, on two devices against the real API, with both pages' clocks
 * pinned (timers keep running, so sync does) at 23:50 and then at 00:30 the next morning. The queue goes on across
 * midnight on both devices: the next number, a call, and every visit on the evening's day. The server refuses an op
 * dated after its own clock (future_dated_created_at), so the evening played is the same weekday a week ago: every op
 * is in the past, and the weekday the setup helpers use is the evening's.
 */
const DAY = addDaysToClinicDay(clinicDay(), -7);

async function pin(devices: readonly Device[], time: string): Promise<void> {
  for (const device of devices) {
    await device.page.clock.setFixedTime(new Date(clinicInstant(DAY, time)));
  }
}

async function reopen(device: Device, org: LiveOrg, queue = true): Promise<void> {
  await device.page.reload();
  await login(device.page, { name: org.ownerName, pin: org.ownerPin });
  await sidebar(device.page).getByRole("button", { name: SIDEBAR.navDay, exact: true }).click();
  if (queue) {
    await expect(device.page.getByText(S.queueSummaryCurrentTurnLabel)).toBeVisible();
  }
}

async function advance(page: Page, name: string, status: string): Promise<void> {
  const row = rowFor(page, name);
  await row.locator("button").filter({ hasText: name }).click();
  await expect(row).toHaveAttribute("data-visit-status", status);
}

test("an evening queue goes on past midnight on two devices, on the evening's day", async ({ browser }) => {
  test.setTimeout(240_000);
  await removeLiveOrgs();
  await startApi();
  const org = await provisionOrg();
  const a = await openDevice(browser, org, "A");
  const b = await openDevice(browser, org, "B");
  const [first, second, late] = ["مريض سهرة أول", "مريض سهرة تاني", "مريض بعد نص الليل"];
  try {
    await pin([a, b], "21:00");
    await reopen(a, org, false);
    await reopen(b, org, false);
    await setUpClinic(a);
    // Today's hours: 20:00 to 01:00, through the settings; the server takes an end before the start as the next morning.
    await sidebar(a.page).getByRole("button", { name: SIDEBAR.navSettings, exact: true }).click();
    const settings = a.page.getByRole("dialog");
    const today = settings.getByRole("listitem").filter({ hasText: S.weekdayNames[weekdayOf(DAY)] });
    await today.getByRole("button", { name: S.hoursEditAction, exact: true }).click();
    await setTimeField(today, S.hoursStartLabel, "20:00");
    await setTimeField(today, S.hoursEndLabel, "01:00");
    await today.getByRole("button", { name: S.settingsSaveAction, exact: true }).click();
    await expect(today).toContainText("20:00 — 01:00");
    await a.page.keyboard.press("Escape");
    await queueToday(a, org);
    // B has the evening's hours by pull.
    await eventually([a, b], async () => (await readStore<{ start_time: string; end_time: string; weekday: number }>(b.page, "schedules"))
      .filter((row) => row.weekday === weekdayOf(DAY)).map((row) => `${row.start_time.slice(0, 5)}-${row.end_time.slice(0, 5)}`).join(), "20:00-01:00");

    await pin([a, b], "23:50");
    await reopen(b, org);
    await walkIn(a, first);
    await walkIn(a, second);
    await advance(a.page, first, "in_room");
    await eventually([a, b], async () => rowFor(b.page, first).getAttribute("data-visit-status"), "in_room");

    // 00:30: both devices are still on the evening, and the queue goes on from it.
    await pin([a, b], "00:30");
    await reopen(a, org);
    await reopen(b, org);
    for (const device of [a, b]) {
      await expect(device.page.getByRole("banner")).toContainText(formatAppBarDate(DAY).dateLine);
      await expect(rowFor(device.page, first)).toHaveAttribute("data-visit-status", "in_room");
      await expect(rowFor(device.page, second)).toHaveAttribute("data-visit-status", "arrived");
    }
    await walkIn(b, late);
    await eventually([a, b], async () => rowFor(a.page, late).getAttribute("data-visit-status"), "arrived");
    await advance(a.page, first, "completed");
    await advance(a.page, second, "in_room");
    await eventually([a, b], async () => rowFor(b.page, second).getAttribute("data-visit-status"), "in_room");

    // Every visit, the one made after midnight too, is on the evening's day, with the next number.
    await eventually([a, b], async () => {
      const visits = await readStore<{ visit_date: string; position: number; patient_id: string }>(a.page, "visits");
      return visits.map((visit) => `${visit.visit_date}#${visit.position}`).sort().join(" ");
    }, `${DAY}#1 ${DAY}#2 ${DAY}#3`);
    await a.page.screenshot({ path: `${shotDirectory("e2e/admin-shots")}/clinic-day-live-0030.png` });
    expect(a.errors).toEqual([]);
    expect(b.errors).toEqual([]);
  } finally {
    await a.context.close();
    await b.context.close();
    await stopApi();
    await removeLiveOrgs([org.orgId]);
  }
});
