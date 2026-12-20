import { readFileSync } from "node:fs";
import { expect, test, type Page } from "@playwright/test";
import { registrationStrings as activation } from "../src/auth/registrationStrings";
import { AUTH, enterPin, lockOverlay } from "./support";

const text = JSON.parse(readFileSync(new URL("../../contract/identity-strings.json", import.meta.url), "utf8")) as Record<string, string>;
const pin = (JSON.parse(readFileSync(new URL("../../contract/pin-hash.json", import.meta.url), "utf8")) as
  { testVector: { pin: string; saltHex: string; hashHex: string } }).testVector;
const password = "a fixture password";
const autoAt = "2027-01-03T10:00:00.000Z";
const enforceAt = "2027-01-10T10:00:00.000Z";

/**
 * A registered clinic with a PIN for both members, whose server moves from the
 * grace period to enforcement. `olderApp`: the device was registered by an app
 * that sent no key, so its key is still unbound until a sign-in binds it.
 */
async function clinic(page: Page, { olderApp = false } = {}) {
  const org_id = crypto.randomUUID();
  const location_id = crypto.randomUUID();
  const owner = {
    id: crypto.randomUUID(), org_id, user_id: crypto.randomUUID(), display_name: "منى الشريف", role: "owner",
    practitioner_id: null, location_scope: "all", practitioner_scope: "all", is_active: true, rev: 1,
    pin_hash: pin.hashHex, pin_salt: pin.saltHex,
  };
  const staff = { ...owner, id: crypto.randomUUID(), user_id: crypto.randomUUID(), role: "assistant", display_name: "سارة حسن" };
  const server = { enforced: false, bound: false, blocked: true };

  await page.route("**/api/devices/register", (route) => {
    // The device key travels at registration, with a proof it signed.
    expect(route.request().postDataJSON().device_public_key).toMatchObject({ kty: "EC", crv: "P-256" });
    expect(route.request().postDataJSON().device_public_key).not.toHaveProperty("d");
    expect(route.request().headers()["x-clintra-device-proof"]).toMatch(/^v1\.\d+\.[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]{86}$/);
    return route.fulfill({ json: {
    token: "1|enforcement-fixture", device_id: route.request().postDataJSON().device_id, org_id, location_id, membership_id: owner.id, series: 1,
    organization: { id: org_id, name: "عيادة تجريبية", plan_tier: "small", created_at: "2026-11-20T10:00:00Z" },
    memberships: [owner, staff], users: [owner, staff].map((member) => ({ id: member.user_id, full_name: member.display_name, is_active: true })),
    locations: [{ id: location_id, org_id, name: "الفرع الرئيسي", is_active: true }], practitioners: [],
  } });
  });
  await page.route("**/api/health", (route) => route.fulfill({ json: { time: new Date().toISOString() } }));
  await page.route(/\/api\/(sync|audit)\/(bootstrap|pull|push)(\?.*)?$/, (route) => {
    if (server.enforced && !server.bound) {
      return route.fulfill({ status: 401, json: { error: "sign_in_required", message: "-", identity_enforced_at: enforceAt } });
    }
    if (route.request().method() === "POST") return route.fulfill({ json: { results: [] } });
    return route.fulfill({ json: {
      cursor: "0", has_more: false, rows: [],
      ...(server.enforced
        ? { identity_enforced_at: enforceAt, identity_memberships: [
          { id: owner.id, username: "owner", permissions: [] }, { id: staff.id, username: null, permissions: [] }] }
        : { identity_rollout_auto_at: autoAt, identity_rollout: {
          enforce_at: enforceAt, members: server.blocked ? [staff.id] : [],
          devices: server.blocked ? [{ id: "second", location_id, series: 2 }] : [],
        } }),
    } });
  });
  await page.route("**/api/auth/login", (route) => {
    // A key bound at registration is not sent again; an older app's device binds its key here.
    expect(route.request().postDataJSON()).toMatchObject({ username: "owner", password, device_public_key: olderApp ? { crv: "P-256" } : null });
    server.bound = true;
    return route.fulfill({ json: { ...owner, membership_id: owner.id, username: "owner", permissions: [], must_change_password: false } });
  });

  await page.goto("/");
  const registration = page.getByRole("dialog", { name: activation.formAria });
  await registration.getByLabel(activation.phoneLabel).fill("+201001234567");
  await registration.getByLabel(activation.codeLabel).fill("CLT-7F3K-9QRT-4XWM-2BCD");
  await registration.getByRole("button", { name: activation.submitLabel }).click();
  await registration.getByRole("button", { name: activation.startLabel, exact: true }).click();
  if (olderApp) {
    await page.evaluate(async () => {
      const request = indexedDB.open("clintra");
      const database: IDBDatabase = await new Promise((resolve, reject) => {
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
      });
      const store = database.transaction("device_keys", "readwrite").objectStore("device_keys");
      await new Promise<void>((resolve, reject) => {
        const all = store.getAll();
        all.onsuccess = () => {
          for (const key of all.result) store.put({ ...key, bound: false });
          resolve();
        };
        all.onerror = () => reject(all.error);
      });
      database.close();
    });
    await page.reload();
  }
  return server;
}

async function unlock(page: Page, name: string) {
  await lockOverlay(page).getByRole("button", { name: new RegExp(name) }).click();
  await enterPin(page, pin.pin);
  await expect(lockOverlay(page)).toBeHidden();
}

test("during the grace period the owner sees who and which device blocks enforcement, and the date", async ({ page }) => {
  const server = await clinic(page);
  await unlock(page, "منى الشريف");

  const warning = page.locator("[data-rollout-warning]");
  await expect(warning).toContainText(text.rolloutDeadline);
  await expect(warning.locator("time")).toHaveText("10 يناير 2027");
  await expect(warning.getByRole("list", { name: text.rolloutUnnamedMembers }).getByRole("listitem")).toHaveText(["سارة حسن"]);
  await expect(warning.getByRole("list", { name: text.rolloutUnboundDevices }).getByRole("listitem")).toHaveText([`${text.device} 2 · الفرع الرئيسي`]);
  await expect(warning).toContainText(text.rolloutOwnerAction);
  expect(await warning.innerText()).not.toMatch(/[٠-٩۰-۹]/);

  // Once the owner has completed both, the next pull says nothing is left.
  server.blocked = false;
  await page.reload();
  await unlock(page, "منى الشريف");
  await expect(warning).toContainText(text.rolloutNothingLeft);
  await expect(warning.getByRole("list")).toHaveCount(0);
});

test("during the grace period staff see only the general notice", async ({ page }) => {
  await clinic(page);
  await unlock(page, "سارة حسن");

  await expect(page.getByText(text.rolloutWarning)).toBeVisible();
  await expect(page.locator("[data-rollout-warning]")).toHaveCount(0);
});

test("after enforcement an unbound device and a member without a username are told what happened and what the owner must do", async ({ page }) => {
  const server = await clinic(page, { olderApp: true });
  await unlock(page, "سارة حسن");
  await expect(page.getByText(text.rolloutWarning)).toBeVisible();

  server.enforced = true;
  const alert = page.locator("[data-enforced-member]");
  await expect(alert).toContainText(text.enforcedActingSignIn, { timeout: 20_000 });
  await expect(page.getByText(text.rolloutWarning)).toHaveCount(0);
  await expect(page.getByRole("button", { name: "إعادة التفعيل" })).toHaveCount(0);
  await alert.getByRole("button", { name: text.enforcedGoToSignIn }).click();

  const lock = lockOverlay(page);
  const notice = lock.locator("[data-enforced-lock]");
  await expect(notice).toContainText(text.enforcedDevice);
  await expect(lock.getByRole("button", { name: /سارة حسن/ })).toHaveCount(0);

  // The owner does what it says: one password sign-in on this device.
  await lock.getByRole("button", { name: text.signIn }).click();
  await lock.getByLabel(text.username).fill("owner");
  await lock.getByLabel(text.password, { exact: true }).fill(password);
  await lock.getByRole("button", { name: text.submitSignIn }).click();
  await expect(lock).toBeHidden();
  await expect(alert).toHaveCount(0);

  // Sync is back, so the device now knows who still has no username.
  await page.getByRole("button", { name: AUTH.lockButtonLabel, exact: true }).click();
  await expect(notice).toContainText(text.enforcedUnnamed);
  await expect(notice).toContainText("سارة حسن");
  await expect(notice).not.toContainText(text.enforcedDevice);
});
