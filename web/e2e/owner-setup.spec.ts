import { readFileSync } from "node:fs";
import { expect, test, type Page } from "@playwright/test";
import { registrationStrings as activation } from "../src/auth/registrationStrings";
import { lockOverlay } from "./support";

/**
 * A clinic enforced from provisioning (POST /api/auth/owner-setup): the first
 * device creates the owner's account in one step, a reload in between comes
 * back to that step, and any other device waits — or, when the first device
 * is lost, the owner recovers there with a recovery code. The server is
 * mocked; tests/Feature/Identity/EnforcedFromProvisioningTest.php covers the
 * real one.
 */
const text = JSON.parse(readFileSync(new URL("../../contract/identity-strings.json", import.meta.url), "utf8")) as Record<string, string>;
const enforcedAt = "2026-12-20T10:00:00.000Z";
const password = "a long owner password";

async function enforcedClinic(page: Page, ownerSetup: "this_device" | "first_device") {
  const org_id = crypto.randomUUID();
  const location_id = crypto.randomUUID();
  const owner = {
    id: crypto.randomUUID(), org_id, user_id: crypto.randomUUID(), display_name: "منى الشريف", role: "owner",
    practitioner_id: null, location_scope: "all", practitioner_scope: "all", is_active: true, rev: 1,
    username: null as string | null, permissions: ["reports.view", "staff.manage"], pin_hash: null, pin_salt: null,
  };
  const server = { ownerUsername: null as string | null, registration: undefined as undefined | { body: Record<string, unknown>; proof: string | null } };

  await page.route("**/api/health", (route) => route.fulfill({ json: { time: new Date().toISOString() } }));
  await page.route("**/api/devices/register", (route) => {
    server.registration = { body: route.request().postDataJSON(), proof: route.request().headers()["x-clintra-device-proof"] ?? null };
    return route.fulfill({ json: {
      token: "1|owner-setup-fixture", device_id: server.registration.body.device_id, org_id, location_id, membership_id: owner.id,
      series: ownerSetup === "this_device" ? 1 : 2, identity_enforced_at: enforcedAt, owner_setup: ownerSetup,
      organization: { id: org_id, name: "عيادة تجريبية", plan_tier: "small", created_at: "2026-12-20T09:00:00Z" },
      memberships: [owner], users: [{ id: owner.user_id, full_name: owner.display_name, is_active: true }],
      locations: [{ id: location_id, org_id, name: "الفرع الرئيسي", is_active: true }], practitioners: [],
    } });
  });
  await page.route(/\/api\/(sync|audit)\/(bootstrap|pull|push)(\?.*)?$/, (route) => {
    if (route.request().method() === "POST") return route.fulfill({ json: { results: [] } });
    return route.fulfill({ json: {
      cursor: "0", has_more: false, rows: [], identity_enforced_at: enforcedAt,
      identity_memberships: [{ id: owner.id, username: server.ownerUsername, permissions: owner.permissions }],
    } });
  });

  await page.goto("/");
  const registration = page.getByRole("dialog", { name: activation.formAria });
  await registration.getByLabel(activation.phoneLabel).fill("+201001234567");
  await registration.getByLabel(activation.codeLabel).fill("CLT-7F3K-9QRT-4XWM-2BCD");
  await registration.getByRole("button", { name: activation.submitLabel }).click();
  await registration.getByRole("button", { name: activation.startLabel, exact: true }).click();
  return { owner, server };
}

function ownerDialog(page: Page) {
  return page.getByRole("dialog", { name: text.ownerSetupTitle });
}

test("the first device binds its key at registration and, after a reload, still creates the owner's account in one step", async ({ page }) => {
  const { owner, server } = await enforcedClinic(page, "this_device");
  expect(server.registration?.body.device_public_key).toMatchObject({ kty: "EC", crv: "P-256" });
  expect(server.registration?.proof).toMatch(/^v1\.\d+\.[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]{86}$/);

  const dialog = ownerDialog(page);
  await expect(dialog).toBeVisible();
  await expect(lockOverlay(page)).toHaveCount(0);

  // Interrupted between registration and setup: the app comes back here.
  await page.reload();
  await expect(dialog).toBeVisible();

  let setupBody: Record<string, unknown> | undefined;
  await page.route("**/api/auth/owner-setup", (route) => {
    setupBody = route.request().postDataJSON();
    expect(route.request().headers()["x-clintra-device-proof"]).toMatch(/^v1\./);
    server.ownerUsername = "dr.sami";
    return route.fulfill({ json: {
      membership_id: owner.id, role: "owner", permissions: owner.permissions, display_name: owner.display_name,
      username: "dr.sami", pin_hash: setupBody?.pin_hash, pin_salt: setupBody?.pin_salt, rev: 2, must_change_password: false,
      credential_id: setupBody?.credential_id,
    } });
  });

  await dialog.getByLabel(text.username).fill("Dr.Sami");
  await dialog.getByLabel(text.password, { exact: true }).fill(password);
  await dialog.getByLabel(text.confirmPassword).fill(password);
  await dialog.getByLabel(text.pin, { exact: true }).fill("2468");
  await dialog.getByLabel(text.confirmPin).fill("1357");
  await dialog.getByRole("button", { name: text.save }).click();
  await expect(dialog.getByRole("alert")).toHaveText(text.pinMismatch);
  expect(setupBody).toBeUndefined();

  await dialog.getByLabel(text.confirmPin).fill("2468");
  await dialog.getByRole("button", { name: text.save }).click();
  await expect(dialog.locator("[data-owner-username]")).toHaveText("dr.sami");
  expect(setupBody).toMatchObject({ username: "Dr.Sami", password });
  expect(setupBody).not.toHaveProperty("pin");

  await dialog.getByRole("button", { name: text.ownerSetupContinue }).click();
  await expect(dialog).toHaveCount(0);
  await expect(lockOverlay(page)).toBeHidden();

  // Done for good: a reload never shows the setup again.
  await page.reload();
  await expect(page.getByRole("dialog", { name: text.ownerSetupTitle })).toHaveCount(0);
});

test("a refused setup keeps the screen with the server's message", async ({ page }) => {
  await enforcedClinic(page, "this_device");
  await page.route("**/api/auth/owner-setup", (route) => route.fulfill({ status: 409, json: {
    error: "username_taken", message: text.usernameTaken,
  } }));

  const dialog = ownerDialog(page);
  await dialog.getByLabel(text.username).fill("owner");
  await dialog.getByLabel(text.password, { exact: true }).fill(password);
  await dialog.getByLabel(text.confirmPassword).fill(password);
  await dialog.getByLabel(text.pin, { exact: true }).fill("2468");
  await dialog.getByLabel(text.confirmPin).fill("2468");
  await dialog.getByRole("button", { name: text.save }).click();

  await expect(dialog.getByRole("alert")).toHaveText(text.usernameTaken);
  await page.reload();
  await expect(dialog).toBeVisible();
});

test("a retry after a lost answer finds the account made: it says so and pulls at once to leave setup", async ({ page }) => {
  await enforcedClinic(page, "this_device");
  await page.route("**/api/auth/owner-setup", (route) => route.fulfill({ status: 409, json: {
    error: "owner_account_exists", message: text.ownerAccountExists,
  } }));

  const dialog = ownerDialog(page);
  await dialog.getByLabel(text.username).fill("owner");
  await dialog.getByLabel(text.password, { exact: true }).fill(password);
  await dialog.getByLabel(text.confirmPassword).fill(password);
  await dialog.getByLabel(text.pin, { exact: true }).fill("2468");
  await dialog.getByLabel(text.confirmPin).fill("2468");
  // The screen asks for a sync cycle itself, rather than leaving the owner on a screen with no sign-in until the timer.
  const pull = page.waitForRequest((request) => /\/api\/sync\/pull/.test(request.url()), { timeout: 5000 });
  await dialog.getByRole("button", { name: text.save }).click();

  await expect(dialog.getByRole("alert")).toHaveText(text.ownerSetupAlreadyDone);
  await pull;
});

test("a device the server does not take setup from moves to waiting, with recovery, instead of retrying forever", async ({ page }) => {
  await enforcedClinic(page, "this_device");
  await page.route("**/api/auth/owner-setup", (route) => route.fulfill({ status: 403, json: {
    error: "owner_setup_unavailable", message: text.ownerSetupUnavailable,
  } }));

  const dialog = ownerDialog(page);
  await dialog.getByLabel(text.username).fill("owner");
  await dialog.getByLabel(text.password, { exact: true }).fill(password);
  await dialog.getByLabel(text.confirmPassword).fill(password);
  await dialog.getByLabel(text.pin, { exact: true }).fill("2468");
  await dialog.getByLabel(text.confirmPin).fill("2468");
  await dialog.getByRole("button", { name: text.save }).click();

  await expect(dialog.getByRole("status")).toHaveText(text.ownerSetupElsewhere);
  await expect(dialog.getByRole("button", { name: text.recovery })).toBeVisible();
  await page.reload();
  await expect(dialog.getByRole("status")).toHaveText(text.ownerSetupElsewhere);
});

test("another device waits for the first one instead of a PIN screen, and offers sign-in once the account exists", async ({ page }) => {
  const { server } = await enforcedClinic(page, "first_device");

  const dialog = ownerDialog(page);
  await expect(dialog.getByRole("status")).toHaveText(text.ownerSetupElsewhere);
  await expect(page.getByText(text.unauthenticated, { exact: true })).toHaveCount(0);
  await expect(lockOverlay(page)).toHaveCount(0);

  // The first device created the account: the next start pulls it.
  server.ownerUsername = "dr.sami";
  await page.reload();
  await expect(dialog).toHaveCount(0);
  const lock = lockOverlay(page);
  await expect(lock.getByRole("button", { name: text.signIn })).toBeVisible();
  // Signing in with the account, not a PIN this device never had.
  await expect(lock.getByRole("button", { name: /منى الشريف/ })).toHaveCount(0);
});

test("with the first device lost, the owner recovers on another device with a recovery code, signs in and picks a PIN", async ({ page }) => {
  const { owner, server } = await enforcedClinic(page, "first_device");
  const dialog = ownerDialog(page);
  await expect(dialog.getByRole("status")).toHaveText(text.ownerSetupElsewhere);

  let recoveryBody: Record<string, unknown> | undefined;
  await page.route("**/api/auth/owner-recovery", (route) => {
    recoveryBody = route.request().postDataJSON();
    server.ownerUsername = "dr.sami";
    return route.fulfill({ json: { membership_id: owner.id, username: "dr.sami" } });
  });
  await page.route("**/api/auth/login", (route) => {
    expect(route.request().postDataJSON()).toMatchObject({ username: "dr.sami", password });
    return route.fulfill({ json: {
      membership_id: owner.id, role: "owner", permissions: owner.permissions, display_name: owner.display_name,
      username: "dr.sami", pin_hash: null, pin_salt: null, rev: 2, must_change_password: false,
    } });
  });

  await dialog.getByRole("button", { name: text.recovery }).click();
  await dialog.getByLabel(text.ownerPhone).fill("+201001234567");
  await dialog.getByLabel(text.recoveryCode).fill("CLT-AAAA-BBBB-CCCC-DDDD");
  await dialog.getByLabel(text.username).fill("dr.sami");
  await dialog.getByLabel(text.newPassword).fill(password);
  await dialog.getByRole("button", { name: text.save }).click();

  // The account now exists locally, but the screen stays until the PIN is chosen.
  await expect(dialog.getByLabel(text.pin, { exact: true })).toBeVisible();
  expect(recoveryBody).toMatchObject({ username: "dr.sami", code: "CLT-AAAA-BBBB-CCCC-DDDD" });
  await dialog.getByLabel(text.pin, { exact: true }).fill("2468");
  await dialog.getByLabel(text.confirmPin).fill("2468");
  await dialog.getByRole("button", { name: text.save }).click();

  await expect(dialog).toHaveCount(0);
  await expect(lockOverlay(page)).toBeHidden();
});
