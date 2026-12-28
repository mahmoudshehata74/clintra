import { mkdirSync } from "node:fs";
import { join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { expect, test, type Page } from "@playwright/test";
import { bookAllStrings as BA } from "../src/screens/carePlan/strings";
import { formBuilderStrings as FB } from "../src/screens/day/formBuilderStrings";
import { followUpsStrings as FU } from "../src/screens/followUps/strings";
import { attachmentStrings as A, patientProfileStrings as PR } from "../src/screens/patient/strings";
import { weeklyStrings as W } from "../src/screens/reports/strings";
import { visitWorkspaceStrings as V } from "../src/screens/visit/strings";
import { reviewStrings as R } from "../src/visitReview/reviewModel";
import { closeSheet, gotoRealDay, karimInRoom, openDoctorDay, openProfileFromSearch, openVisitSheet, OWNER_NAME, OWNER_PIN, S, sidebar, SIDEBAR, SLOTS_DR } from "./support";

// The final screenshots of phases 2 and 4 (local/build/START.md, REPORT item 5): each new screen of the running demo
// app, as the design numbers them (local/build/clintra-screens-v2.html #s20–#s30), desktop and phone, light and dark,
// into local/build/shots/ as s20-desktop-light.png and so on. Screen 31 is the API's own page and 32 the panel's
// (their own captures). Opt-in like every capture: `playwright test --grep @screenshot e2e/final-shots.spec.ts`.
// FINAL_SHOTS_DIR moves them elsewhere; the default is the build notes' folder beside this repository's worktree.

const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };
const SHOTS = process.env.FINAL_SHOTS_DIR ?? resolve(fileURLToPath(new URL(".", import.meta.url)), "../../../build/shots");

async function shoot(page: Page, screen: number, project: string): Promise<void> {
  mkdirSync(SHOTS, { recursive: true });
  await page.evaluate(() => document.fonts.ready);
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme });
    await page.screenshot({ path: join(SHOTS, `s${screen}-${project}-${colorScheme}.png`), animations: "disabled" });
  }
  await page.emulateMedia({ colorScheme: "light" });
}

test("@screenshot s20 follow-ups", async ({ page }, info) => {
  await gotoRealDay(page, OWNER);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navFollowUps, exact: true }).click();
  await expect(page.getByRole("group", { name: FU.tabsLabel, exact: true })).toBeVisible();
  await shoot(page, 20, info.project.name);
});

test("@screenshot s21 weekly report", async ({ page }, info) => {
  await gotoRealDay(page, OWNER);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navReports, exact: true }).click();
  await expect(page.getByRole("button", { name: W.tabWeekly, exact: true })).toHaveAttribute("aria-pressed", "true");
  await shoot(page, 21, info.project.name);
});

test("@screenshot s22 morning summary", async ({ page }, info) => {
  await gotoRealDay(page, OWNER);
  await openDoctorDay(page);
  await shoot(page, 22, info.project.name);
});

test("@screenshot s23 visit with profile, pre-visit summary and review", async ({ page }, info) => {
  await karimInRoom(page);
  const sheet = await openVisitSheet(page);
  const complaint = sheet.getByPlaceholder(S.visitFormComplaintPlaceholder);
  await complaint.fill("تعب وخمول، ووزنه زاد 6 كيلو في 3 شهور");
  await complaint.blur();
  const diagnosis = sheet.getByPlaceholder(S.visitFormDiagnosisPlaceholder);
  await diagnosis.fill("أنيميا");
  await diagnosis.blur();
  const panel = sheet.locator("[data-review-panel]");
  await panel.getByRole("button", { name: R.go }).click();
  await expect(panel).toHaveAttribute("data-review-panel", "result");
  await shoot(page, 23, info.project.name);
});

test("@screenshot s24 prescription", async ({ page }, info) => {
  await karimInRoom(page);
  const sheet = await openVisitSheet(page);
  await sheet.getByRole("region", { name: V.rxHeading, exact: true }).scrollIntoViewIfNeeded();
  await shoot(page, 24, info.project.name);
});

test("@screenshot s25 book all sessions", async ({ page }, info) => {
  await gotoRealDay(page, OWNER);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navFollowUps, exact: true }).click();
  await page.getByRole("group", { name: FU.tabsLabel, exact: true }).getByRole("button", { name: new RegExp(`^${FU.tabStalled}`) }).click();
  await page.getByRole("list", { name: FU.tabStalled, exact: true }).getByRole("listitem").filter({ hasText: "ياسر محمد" })
    .getByRole("button", { name: FU.openPlan, exact: true }).click();
  await page.getByRole("button", { name: BA.open, exact: true }).click();
  await expect(page.getByRole("dialog").filter({ has: page.getByRole("heading", { name: `${BA.titlePrefix} ياسر محمد` }) })).toBeVisible();
  await shoot(page, 25, info.project.name);
});

async function giveOwnForm(page: Page, form: string): Promise<void> {
  await sidebar(page).getByRole("button", { name: SIDEBAR.navSettings, exact: true }).click();
  const settings = page.getByRole("dialog");
  await settings.getByRole("button", { name: S.settingsPractitionersTab, exact: true }).click();
  const row = settings.getByRole("listitem").filter({ hasText: SLOTS_DR });
  await row.getByLabel(FB.doctorFormLabel, { exact: true }).selectOption({ label: form });
  await expect(row.getByText(FB.doctorFormSaved, { exact: true })).toBeVisible();
  await closeSheet(settings);
}

for (const [screen, form] of [[26, "أسنان"], [27, "علاج طبيعي"]] as const) {
  test(`@screenshot s${screen} ${form} form`, async ({ page }, info) => {
    await karimInRoom(page);
    await giveOwnForm(page, form);
    const sheet = await openVisitSheet(page);
    await sheet.getByRole("region", { name: form, exact: true }).scrollIntoViewIfNeeded();
    await shoot(page, screen, info.project.name);
  });
}

test("@screenshot s28 form builder", async ({ page }, info) => {
  await gotoRealDay(page, OWNER);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navSettings, exact: true }).click();
  const settings = page.getByRole("dialog");
  await settings.getByRole("button", { name: FB.tab, exact: true }).click();
  await settings.getByRole("button", { name: FB.newForm, exact: true }).click();
  await settings.getByLabel(FB.nameLabel, { exact: true }).fill("متابعة السكر");
  await settings.getByRole("button", { name: FB.addField, exact: true }).click();
  await settings.getByLabel(FB.fieldLabel, { exact: true }).fill("السكر الصايم");
  await shoot(page, 28, info.project.name);
});

test("@screenshot s29 attachments", async ({ page }, info) => {
  await gotoRealDay(page, OWNER);
  await openProfileFromSearch(page, "سلوى", "سلوى إبراهيم");
  await page.getByRole("group", { name: PR.tabsLabel, exact: true }).getByRole("button", { name: new RegExp(`^${A.tab}`) }).click();
  await expect(page.getByRole("region", { name: `${A.headingPrefix} سلوى إبراهيم`, exact: true })).toBeVisible();
  await shoot(page, 29, info.project.name);
});

test("@screenshot s30 review red flag", async ({ page }, info) => {
  await page.addInitScript(() => sessionStorage.setItem("clintra.demoReview", "red_flag"));
  await karimInRoom(page);
  const sheet = await openVisitSheet(page);
  const complaint = sheet.getByPlaceholder(S.visitFormComplaintPlaceholder);
  await complaint.fill("ألم في الصدر واصل للدراع الشمال مع عرق");
  await complaint.blur();
  const diagnosis = sheet.getByPlaceholder(S.visitFormDiagnosisPlaceholder);
  await diagnosis.fill("شد عضلي");
  await diagnosis.blur();
  const panel = sheet.locator("[data-review-panel]");
  await panel.getByRole("button", { name: R.go }).click();
  await expect(panel).toHaveAttribute("data-review-panel", "result");
  await panel.scrollIntoViewIfNeeded();
  await shoot(page, 30, info.project.name);
});
