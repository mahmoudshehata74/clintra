import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { expect, test, type Page } from "@playwright/test";
import { AUTH, lockOverlay, login } from "../e2e/support";
import { registrationStrings } from "../src/auth/registrationStrings";
import { accountSignIn, createOwnerAccount } from "./liveSupport";
import { ADMIN_PORT, mintCode, removeLiveOrgs, startAdmin, startApi, stopAdmin, stopApi, type LiveOrg } from "./liveServer";

const api = fileURLToPath(new URL("../../api/", import.meta.url));
const text = JSON.parse(readFileSync(new URL("../../contract/identity-strings.json", import.meta.url), "utf8")) as Record<string, string>;
function fixture(command: string, id = "", extra = "") {
  return JSON.parse(execFileSync("php", [api + "scripts/panel-test-fixtures.php", command, id, extra], {
    cwd: api, env: { ...process.env, APP_ENV: "testing", DB_DATABASE: "clintra_test" }, encoding: "utf8", windowsHide: true,
  }));
}

async function register(page: Page, code: string, phone: string, clinic: string) {
  await page.goto("/");
  const card = page.getByRole("dialog", { name: registrationStrings.formAria });
  await card.getByLabel(registrationStrings.codeLabel).fill(code);
  await card.getByLabel(registrationStrings.phoneLabel).fill(phone);
  const activation = page.waitForResponse((response) => response.url().endsWith("/api/devices/register"));
  await card.getByRole("button", { name: registrationStrings.submitLabel, exact: true }).click();
  const result = await activation;
  if (!result.ok()) {
    const sent = result.request().postDataJSON() as { activation_code?: string; phone?: string };
    throw new Error(`device registration returned ${result.status()}: ${(await result.json()).error ?? "unknown"}; code matches ${sent.activation_code === code}; phone matches ${sent.phone === phone}`);
  }
  await expect(page.getByText(`${registrationStrings.confirmationPrefix} ${clinic}`)).toBeVisible();
  await page.getByRole("button", { name: registrationStrings.startLabel, exact: true }).click();
}

test("panel clinic owner creates their account on the first device; another device waits, then signs in", async ({ browser }) => {
  await startApi();
  await startAdmin();
  let orgId: string | undefined;
  let admin: { id: string; email: string; password: string; recovery: string } | undefined;
  const contexts = [];
  try {
    admin = fixture("create");
    const panel = await browser.newContext({ baseURL: `http://127.0.0.1:${ADMIN_PORT}` });
    contexts.push(panel);
    const page = await panel.newPage();
    await page.goto("/panel/sign-in");
    await page.getByLabel("البريد الإلكتروني", { exact: true }).fill(admin.email);
    await page.getByLabel("كلمة السر", { exact: true }).fill(admin.password);
    await page.getByLabel("كود التحقق", { exact: true }).fill(admin.recovery);
    await page.getByRole("button", { name: "تسجيل الدخول", exact: true }).click();
    await page.goto("/panel/new-clinic");
    const suffix = String(Date.now()).slice(-8);
    const clinic = `Live Clinic ${suffix}`;
    const ownerName = "Live Panel Owner";
    const ownerPhone = `+2010${suffix}`;
    await page.locator('[name="org_name"]').fill(clinic);
    await page.locator('[name="org_specialty"]').selectOption("dental");
    await page.locator('[name="location_name"]').fill("Main branch");
    await page.locator('[name="location_address"]').fill("Nile Street, Cairo");
    await page.locator('[name="location_phone"]').fill("+201012345678");
    await page.locator('[name="practitioner_full_name"]').fill("Doctor Layla");
    await page.locator('[name="practitioner_title"]').fill("Dentist");
    await page.locator('[name="practitioner_syndicate_number"]').fill("12345");
    await page.locator('[name="owner_name"]').fill(ownerName);
    await page.locator('[name="owner_phone"]').fill(ownerPhone);
    await page.getByRole("button", { name: "إنشاء العيادة" }).click();
    await page.locator(".step-up[open] [name=otp]").fill(fixture("otp", admin.id).otp);
    await page.locator(".step-up[open] [data-confirm-step-up]").click();
    const firstCode = (await page.locator("[data-minted-code]").innerText()).trim();
    const detailLink = await page.locator('a[href*="/panel/clinic/"]').first().getAttribute("href");
    if (!detailLink) throw new Error("provision result has no clinic link");
    orgId = detailLink.match(/[0-9a-f-]{36}$/)?.[0];
    if (!orgId) throw new Error("provision result has no clinic ID");
    await page.goto(detailLink);
    const locationId = await page.locator('[name="location_ids[]"]').first().getAttribute("value");
    if (!locationId) throw new Error("clinic detail has no branch ID");
    const org: LiveOrg = {
      orgId, locationId, clinicName: clinic, ownerName, ownerPhone, ownerPin: "2468", legacy: false,
      ownerUsername: "panel.owner", ownerPassword: "Owner password for this live run", ownerReady: false,
    };
    expect(fixture("inspect-registration", admin.id, JSON.stringify({ org: orgId, phone: ownerPhone,
      code_hash: createHash("sha256").update(firstCode).digest("hex") }))).toEqual({
        owner_found: true, phone_matches: true, pin_empty: true,
        code_found: true, code_purpose: "device", code_unused: true, code_live: true,
      });

    const firstContext = await browser.newContext();
    const secondContext = await browser.newContext();
    contexts.push(firstContext, secondContext);
    const first = await firstContext.newPage();
    const second = await secondContext.newPage();
    // The first device creates the owner's account; the second waits for it
    // instead of offering a PIN nobody has.
    await register(first, firstCode, ownerPhone, clinic);
    await expect(first.getByRole("dialog", { name: text.ownerSetupTitle })).toBeVisible();
    await register(second, await mintCode(org), ownerPhone, clinic);
    const waiting = second.getByRole("dialog", { name: text.ownerSetupTitle });
    await expect(waiting.getByRole("status")).toHaveText(text.ownerSetupElsewhere);
    await createOwnerAccount(first, org);
    await expect(lockOverlay(first)).toHaveCount(0);

    // The second device pulls the account and offers sign-in.
    await expect.poll(async () => {
      await second.evaluate(() => document.dispatchEvent(new Event("visibilitychange")));
      return waiting.count();
    }, { timeout: 60_000 }).toBe(0);
    await accountSignIn(second, { username: org.ownerUsername, password: org.ownerPassword });
    await expect(lockOverlay(second)).toBeHidden();

    // Each device unlocks offline with the PIN the owner chose at setup.
    await secondContext.setOffline(true);
    await second.getByRole("button", { name: AUTH.lockButtonLabel, exact: true }).click();
    await login(second, { name: ownerName, pin: org.ownerPin });
    await first.getByRole("button", { name: AUTH.lockButtonLabel, exact: true }).click();
    await login(first, { name: ownerName, pin: org.ownerPin });
    await expect(page.locator("[data-minted-code]")).toHaveCount(0);
  } finally {
    for (const context of contexts.reverse()) await context.close();
    if (admin) fixture("retire", admin.id);
    await stopAdmin();
    await stopApi();
    if (orgId) await removeLiveOrgs([orgId]);
  }
});
