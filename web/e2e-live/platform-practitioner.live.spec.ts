import { execFileSync } from "node:child_process";
import { fileURLToPath } from "node:url";
import { expect, test } from "@playwright/test";
import { readStore, S, selectPractitioner, sidebar, SIDEBAR } from "../e2e/support";
import { bookNew, eventually, firstEmptySlotTime, openDevice, pushed, setUpClinic, type Device } from "./liveSupport";
import { ADMIN_PORT, provisionOrg, removeLiveOrgs, startAdmin, startApi, stopAdmin, stopApi } from "./liveServer";
import { todayInCairo, weekdayOf } from "../src/domain/time";

const api = fileURLToPath(new URL("../../api/", import.meta.url));
function fixtureCommand(command: string, id = "", extra = "") {
  return JSON.parse(execFileSync("php", [api + "scripts/panel-test-fixtures.php", command, id, extra], {
    cwd: api, env: { ...process.env, APP_ENV: "testing", DB_DATABASE: "clintra_test" }, encoding: "utf8", windowsHide: true,
  }));
}

async function doctorRows(device: Device, name: string): Promise<number> {
  return (await readStore<{ full_name: string }>(device.page, "practitioners"))
    .filter((row) => row.full_name === name).length;
}

test("both clinic devices pull a doctor added, stopped and restarted by the panel", async ({ browser }) => {
  await startApi();
  await startAdmin();
  let orgId: string | undefined;
  let admin: { id: string; email: string; password: string; recovery: string } | undefined;
  let others: string[] = [];
  try {
    const org = await provisionOrg();
    orgId = org.orgId;
    const a = await openDevice(browser, org, "A");
    const b = await openDevice(browser, org, "B");
    await setUpClinic(a);
    await eventually([a, b], async () =>
      (await readStore<{ name: string }>(b.page, "services"))
        .filter((service) => service.name === "كشف عام").length, 1);
    const panel = await browser.newContext({ baseURL: `http://127.0.0.1:${ADMIN_PORT}` });
    const page = await panel.newPage();
    const doctor = "Live B7 Doctor";
    try {
      admin = fixtureCommand("create");
      others = fixtureCommand("solo", admin.id).others;
      await page.goto("/panel/sign-in");
      await page.getByLabel("البريد الإلكتروني", { exact: true }).fill(admin.email);
      await page.getByLabel("كلمة السر", { exact: true }).fill(admin.password);
      await page.getByLabel("كود التحقق", { exact: true }).fill(admin.recovery);
      await page.getByRole("button", { name: "تسجيل الدخول", exact: true }).click();
      await page.goto(`/panel/clinic/${org.orgId}`);
      await page.getByLabel("الاسم", { exact: true }).fill(doctor);
      await page.getByLabel("اللقب أو التخصص", { exact: true }).fill("طب عام");
      await page.getByLabel("رقم النقابة", { exact: true }).fill("B7-123");
      await page.getByRole("checkbox", { name: "Main branch" }).check();
      await page.getByRole("button", { name: "إضافة طبيب", exact: true }).click();
      await page.locator(".step-up[open] [name=otp]").fill(fixtureCommand("otp", admin.id).otp);
      await page.locator(".step-up[open] [data-confirm-step-up]").click();
      await expect(page.locator("[data-practitioner-id]").filter({ hasText: doctor })).toBeVisible();

      await eventually([a, b], async () => [await doctorRows(a, doctor), await doctorRows(b, doctor)], [1, 1]);
      const [newDoctor] = (await readStore<{ id: string; full_name: string }>(a.page, "practitioners"))
        .filter((row) => row.full_name === doctor);
      await eventually([a, b], async () => Promise.all([a, b].map(async (device) =>
        (await readStore<{ practitioner_id: string }>(device.page, "practitioner_locations"))
          .filter((row) => row.practitioner_id === newDoctor.id).length)), [1, 1]);

      await selectPractitioner(a.page, doctor);
      await sidebar(a.page).getByRole("button", { name: SIDEBAR.navSettings, exact: true }).click();
      const settings = a.page.getByRole("dialog");
      const weekday = S.weekdayNames[weekdayOf(todayInCairo())];
      const today = settings.getByRole("listitem").filter({ hasText: weekday });
      await today.getByRole("button", { name: S.hoursEditAction, exact: true }).click();
      await today.getByRole("button", { name: S.hoursAddWorkingDayAction, exact: true }).click();
      await expect(today).not.toContainText(S.hoursModeDayOff);
      await a.page.keyboard.press("Escape");
      await eventually([a], () => pushed(a), true);
      await selectPractitioner(b.page, doctor);
      await eventually([b], async () =>
        (await readStore<{ practitioner_id: string }>(b.page, "schedules"))
          .filter((row) => row.practitioner_id === newDoctor.id).length, 1);
      const doctorCard = page.locator("[data-practitioner-id]").filter({ hasText: doctor });
      const changeState = async (label: string, otp: string) => {
        await doctorCard.getByRole("button", { name: label, exact: true }).click();
        await page.locator(".step-up[open] [name=otp]").fill(otp);
        await page.locator(".step-up[open] [data-confirm-step-up]").click();
      };
      const stopOtp = fixtureCommand("otp", admin.id, "1").otp;
      await changeState("إيقاف الطبيب", stopOtp);
      const readStates = () => Promise.all([a, b].map(async ({ page: devicePage }) =>
        (await readStore<{ id: string; is_active: boolean }>(devicePage, "practitioners"))
          .find((row) => row.id === newDoctor.id)?.is_active));
      await eventually([a, b], readStates, [false, false]);
      for (const device of [a, b]) {
        await expect(device.page.getByRole("button", { name: doctor, exact: true })).toHaveCount(0);
      }
      let startOtp = stopOtp;
      await expect.poll(() => (startOtp = fixtureCommand("otp", admin!.id, "1").otp), { timeout: 35_000 })
        .not.toBe(stopOtp);
      await changeState("تشغيل الطبيب", startOtp);
      await eventually([a, b], readStates, [true, true]);
      for (const device of [a, b]) {
        await expect(device.page.getByRole("button", { name: doctor, exact: true })).toBeVisible();
      }
      await selectPractitioner(b.page, doctor);
      await bookNew(b, "B7 patient", await firstEmptySlotTime(b));
      await eventually([b], () => pushed(b), true);
      expect(a.errors).toEqual([]);
      expect(b.errors).toEqual([]);
    } finally {
      await panel.close();
      await a.context.close();
      await b.context.close();
    }
  } finally {
    if (admin) {
      fixtureCommand("restore", admin.id, JSON.stringify(others));
      fixtureCommand("retire", admin.id);
    }
    await stopAdmin();
    await stopApi();
    if (orgId) await removeLiveOrgs([orgId]);
  }
});
