import { readFileSync } from "node:fs";
import { expect, test, type Locator, type Page } from "@playwright/test";
import { registrationStrings as activation } from "../src/auth/registrationStrings";
import { followUpsStrings as FU } from "../src/screens/followUps/strings";
import { formBuilderStrings as FORMS } from "../src/screens/day/formBuilderStrings";
import { specialtyFormStrings as SPECIALTY } from "../src/screens/visit/strings";
import { attachmentStrings as ATT, clinicalProfileStrings as CLIN } from "../src/screens/patient/strings";
import { demoPicture } from "../src/domain/pngImage";
import { bookAllStrings as BOOK_ALL } from "../src/screens/carePlan/strings";
import { reportsStrings as R, weeklyStrings as W } from "../src/screens/reports/strings";
import { morningStrings as MORNING } from "../src/screens/doctor/strings";
import { turnStrings as TURN } from "../src/screens/turn/strings";
import { prepareAudit } from "./auditSupport";
import { layoutFindings } from "./layoutGuard";
import {
  advanceRowTo,
  AUTH,
  closeSheet,
  fillNewPlan,
  gotoRealDay,
  gotoSeededDay,
  karimInRoom,
  karimWorkspaceOnPlanDay,
  lockOverlay,
  login,
  MSG,
  openAuditLog,
  openMessagesPage,
  openRangeReports,
  openVisitSheet,
  OWNER_NAME,
  OWNER_PIN,
  PATIENTS,
  PLAN,
  PLAN_DIAGNOSIS,
  PLAN_GOAL,
  planSheet,
  PROFILE,
  profileTab,
  putRows,
  QUEUE_DR,
  readStore,
  reloadAs,
  rowFor,
  S,
  SEEDED_DAY,
  selectPractitioner,
  sidebar,
  SIDEBAR,
  SLOTS_DR,
  syncSettled,
  VISIT,
  ASSISTANT_NAME,
} from "./support";

// The layout guard: the main screens and their sheets, at every phone width
// and the tablet width, in light and in dark, with long Arabic names, each
// state measured by layoutGuard.ts. A finding is a layout to fix in the app,
// never a check to loosen. The widths are walked inside each test, so the
// guard runs once, on the desktop project.

const WIDTHS = [320, 360, 390, 412, 768] as const;
const THEMES = ["light", "dark"] as const;
const HEIGHT = 844;

/** What every seeded patient, service and the assistant are renamed to end with. */
const LONG_NAME_TAIL = "عبد الرحمن محمد عبد الحميد السيد الشرقاوي";
const LONG_SERVICE_TAIL = "وجلسة متابعة وتأهيل حركي متكاملة";
const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };

test.beforeEach(async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== "desktop", "the guard walks every width itself");
  await prepareAudit(page, "light");
  await page.setViewportSize({ width: 390, height: HEIGHT });
});

/** The top open dialog, or the page when none is open. */
function topLayer(page: Page): Locator {
  return page.getByRole("dialog").last();
}

/**
 * Measures `scope` at every width in both themes and asserts nothing was
 * found, listing every finding at once. Ends back at 390 px, light.
 */
async function guard(page: Page, label: string, scope: Locator = page.locator("body")): Promise<void> {
  const findings: string[] = [];
  for (const width of WIDTHS) {
    await page.setViewportSize({ width, height: HEIGHT });
    for (const theme of THEMES) {
      await page.emulateMedia({ colorScheme: theme });
      // Two frames: the resize's layout, then anything a resize observer set.
      await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      await expect(scope, `${label}: visible at ${width}px`).toBeVisible();
      for (const finding of await layoutFindings(scope)) {
        findings.push(`${width}px ${theme}: ${finding}`);
      }
    }
  }
  await page.setViewportSize({ width: 390, height: HEIGHT });
  await page.emulateMedia({ colorScheme: "light" });
  expect(findings, `${label}: layout findings`).toEqual([]);
}

type Stored = Record<string, unknown> & { id: string };

/**
 * Gives every patient a long name and a phone, every service a long name
 * and the assistant a long display name, written straight to the store,
 * then reloads as the owner. The names keep their seeded start, so the
 * shared helpers still find them; the phone gives the slot rows their
 * longest meta line (service · phone · "available again").
 */
async function lengthenNames(page: Page): Promise<void> {
  await syncSettled(page);
  const patients = await readStore<Stored & { full_name: string }>(page, "patients");
  const services = await readStore<Stored & { name: string }>(page, "services");
  const users = await readStore<Stored & { full_name: string }>(page, "users");
  const memberships = await readStore<Stored & { user_id: string; role: string }>(page, "memberships");
  const assistantUser = users.find((user) => user.full_name === ASSISTANT_NAME);
  const assistant = memberships.filter((membership) => membership.user_id === assistantUser?.id);
  // An extra visit at the slots doctor's first booked time: its row carries
  // the overbooked badge before its long service name.
  const visits = await readStore<Stored & { patient_id: string; status: string; visit_date: string; practitioner_id: string }>(page, "visits");
  const mona = patients.find((patient) => patient.full_name === PATIENTS.mona)!;
  const hoda = patients.find((patient) => patient.full_name === PATIENTS.hoda)!;
  const booked = visits.find((visit) => visit.patient_id === mona.id && visit.status === "booked" && visit.visit_date === SEEDED_DAY);
  const overbooked = booked ? [{ ...booked, id: "layout-guard-overbooked", patient_id: hoda.id, position: 99 }] : [];
  for (const visit of overbooked) {
    delete (visit as Record<string, unknown>).unique_scheduled_at;
  }
  await putRows(page, [
    ...overbooked.map((visit) => ({ store: "visits", value: visit })),
    ...patients.map((patient) => ({
      store: "patients",
      value: { ...patient, full_name: `${patient.full_name} ${LONG_NAME_TAIL}`, phone: patient.phone ?? "+201001234567" },
    })),
    ...services.map((service) => ({ store: "services", value: { ...service, name: `${service.name} ${LONG_SERVICE_TAIL}` } })),
    ...assistant.map((membership) => ({ store: "memberships", value: { ...membership, display_name: `${ASSISTANT_NAME} ${LONG_NAME_TAIL}` } })),
  ]);
  await reloadAs(page, OWNER);
}

async function seededDayWithLongNames(page: Page): Promise<void> {
  await gotoSeededDay(page, OWNER);
  await lengthenNames(page);
}

async function openFromMenu(page: Page, name: string, item: string): Promise<Locator> {
  await rowFor(page, name).first().getByRole("button", { name: S.menuOpenAriaLabel, exact: true }).click();
  await page.getByRole("menuitem", { name: item, exact: true }).click();
  const sheet = topLayer(page);
  await expect(sheet).toBeVisible();
  return sheet;
}

async function closeTop(page: Page): Promise<void> {
  const count = await page.getByRole("dialog").count();
  await page.keyboard.press("Escape");
  await expect(page.getByRole("dialog")).toHaveCount(count - 1);
}

test("day, slots: the page and its sheets", async ({ page }) => {
  await seededDayWithLongNames(page);
  await expect(rowFor(page, PATIENTS.mona)).toContainText(S.statusBooked);
  await expect(page.getByText(S.overbookedRowBadge, { exact: true })).toBeVisible();
  await guard(page, "day slots page");

  await guard(page, "move sheet", await openFromMenu(page, PATIENTS.mona, S.moveMenuLabel));
  await closeTop(page);

  await rowFor(page, PATIENTS.yasmin).getByRole("button", { name: S.visitFormPillLabel, exact: true }).click();
  await expect(topLayer(page).getByPlaceholder(S.visitFormComplaintPlaceholder)).toBeVisible();
  await guard(page, "visit form sheet", topLayer(page));
  await closeTop(page);

  await page.getByRole("button", { name: S.bookingRunButtonLabel, exact: true }).click();
  const booking = topLayer(page);
  await booking.getByPlaceholder(S.bookingSearchPlaceholder).fill(PATIENTS.omar);
  const omar = booking.getByRole("button").filter({ hasText: PATIENTS.omar }).filter({ hasNotText: S.newPatientButtonPrefix }).first();
  await expect(omar).toBeVisible();
  await guard(page, "booking sheet, results", booking);
  await omar.click();
  await booking.getByRole("button", { name: /^\d{1,2}:\d{2}$/ }).first().click();
  await expect(booking.getByRole("button", { name: S.bookingConfirmButton, exact: true })).toBeVisible();
  await guard(page, "booking sheet, slot and service", booking);
  await closeTop(page);

  await advanceRowTo(page, PATIENTS.karim, S.statusInRoom);
  await advanceRowTo(page, PATIENTS.karim, S.statusCompleted);
  const invoice = await openFromMenu(page, PATIENTS.karim, S.invoiceMenuLabel);
  await expect(invoice.getByText(S.invoiceTotalLabel).first()).toBeVisible();
  await guard(page, "invoice sheet", invoice);
  await closeTop(page);

  await page.getByRole("button", { name: S.cashCloseButtonLabel, exact: true }).click();
  await guard(page, "cash close sheet", topLayer(page));
  await closeTop(page);

  await openAuditLog(page);
  await guard(page, "audit sheet", topLayer(page));
  await closeTop(page);
});

test("day, queue: the page with waiting rows", async ({ page }) => {
  await seededDayWithLongNames(page);
  await selectPractitioner(page, QUEUE_DR);
  await expect(page.getByText(S.queueSummaryCurrentTurnLabel)).toBeVisible();
  await expect(page.locator('[data-queue-row-kind="waiting"]').first()).toBeVisible();
  await guard(page, "day queue page");
});

test("patient profile: every tab", async ({ page }) => {
  await seededDayWithLongNames(page);
  const profile = await openFromMenu(page, PATIENTS.karim, PROFILE.menuLabel);
  for (const tab of [PROFILE.tabAll, PROFILE.tabVisits, PROFILE.tabRx, PROFILE.tabMessages, PROFILE.tabPayments, PROFILE.tabNotes]) {
    await profileTab(profile, tab).click();
    await expect(profileTab(profile, tab)).toHaveAttribute("aria-pressed", "true");
    await guard(page, `patient profile, ${tab} tab`, profile);
  }
});

test("settings: every tab", async ({ page }) => {
  await seededDayWithLongNames(page);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navSettings, exact: true }).click();
  const settings = topLayer(page);
  await expect(settings.getByText(S.settingsHoursTab, { exact: true })).toBeVisible();
  for (const tab of [S.settingsHoursTab, S.settingsServicesTab, S.settingsStaffTab, S.settingsPractitionersTab]) {
    await settings.getByRole("button", { name: tab, exact: true }).click();
    await guard(page, `settings, ${tab}`, settings);
  }
});

test("other screens: patients, messages, reports, dashboard, doctor's day", async ({ page }) => {
  await seededDayWithLongNames(page);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navPatients, exact: true }).click();
  await page.getByPlaceholder(PROFILE.searchPlaceholder).fill("ي");
  await expect(page.getByRole("button").filter({ hasText: PATIENTS.karim }).first()).toBeVisible();
  await guard(page, "patients page, results");

  await openMessagesPage(page);
  await expect(page.getByRole("navigation", { name: MSG.templatesHeading })).toBeVisible();
  await guard(page, "messages page");

  await openRangeReports(page);
  await page.getByLabel(R.fromLabel, { exact: true }).fill(SEEDED_DAY);
  await page.getByLabel(R.toLabel, { exact: true }).fill(SEEDED_DAY);
  await page.getByRole("group", { name: R.reportsNavLabel, exact: true }).getByRole("button", { name: R.titleVisits, exact: true }).click();
  await expect(page.getByRole("region", { name: R.titleVisits, exact: true }).getByRole("table")).toBeVisible();
  await guard(page, "reports page, visits");

  await sidebar(page).getByRole("button", { name: SIDEBAR.navDashboard, exact: true }).click();
  await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navDashboard, exact: true })).toHaveAttribute("aria-current", "page");
  await guard(page, "dashboard");

  await sidebar(page).getByRole("button", { name: SIDEBAR.navDoctor, exact: true }).click();
  await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navDoctor, exact: true })).toHaveAttribute("aria-current", "page");
  await guard(page, "doctor's day");
});

test("follow-ups page: every tab", async ({ page }) => {
  // The demo's follow-ups are written on the real day (?demo=1), not the pinned seed day.
  await gotoRealDay(page, OWNER);
  await lengthenNames(page);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navFollowUps, exact: true }).click();
  const tabs = page.getByRole("group", { name: FU.tabsLabel, exact: true });
  for (const tab of [FU.tabOverdue, FU.tabWeek, FU.tabStalled, FU.tabLapsed]) {
    await tabs.getByRole("button", { name: new RegExp(`^${tab}`) }).click();
    await expect(tabs.getByRole("button", { name: new RegExp(`^${tab}`) })).toHaveAttribute("aria-pressed", "true");
    await expect(page.getByRole("list", { name: tab, exact: true }).getByRole("listitem").first()).toBeVisible();
    await guard(page, `follow-ups page, ${tab}`);
  }
  // A row asking which reason closes it.
  await tabs.getByRole("button", { name: new RegExp(`^${FU.tabOverdue}`) }).click();
  await page.getByRole("list", { name: FU.tabOverdue, exact: true }).getByRole("listitem").first()
    .getByRole("button", { name: FU.close, exact: true }).click();
  await expect(page.getByRole("group", { name: FU.closeQuestion, exact: true })).toBeVisible();
  await guard(page, "follow-ups page, closing a row");
  await page.getByRole("group", { name: FU.closeQuestion, exact: true }).getByRole("button", { name: FU.closeBack, exact: true }).click();

  // The booking sheet a row opens, with the patient chosen.
  await page.getByRole("list", { name: FU.tabOverdue, exact: true }).getByRole("listitem").first()
    .getByRole("button", { name: FU.book, exact: true }).click();
  const booking = page.getByRole("dialog").last();
  await expect(booking).toBeVisible();
  await guard(page, "follow-ups page, booking a patient");
});

test("visit sheet: the follow-up's other-date form", async ({ page }) => {
  await karimInRoom(page);
  const workspace = await openVisitSheet(page);
  const section = workspace.getByRole("region", { name: VISIT.followUpHeading, exact: true });
  await section.getByRole("button", { name: VISIT.followUpOtherDate, exact: true }).click();
  await expect(section.getByLabel(VISIT.followUpDateLabel, { exact: true })).toBeVisible();
  await guard(page, "visit sheet, follow-up date form");
});

test("weekly report and morning summary", async ({ page }) => {
  // The demo's history and follow-ups are written on the real day (?demo=1), not the pinned seed day.
  await gotoRealDay(page, OWNER);
  await lengthenNames(page);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navReports, exact: true }).click();
  const weekly = page.getByRole("region", { name: W.title, exact: true });
  await expect(weekly.getByText(W.countNote, { exact: true })).toBeVisible();
  await guard(page, "weekly report");
  await weekly.getByRole("group", { name: W.doctorLabel, exact: true }).getByRole("button").last().click();
  await guard(page, "weekly report, one doctor");

  await sidebar(page).getByRole("button", { name: SIDEBAR.navDoctor, exact: true }).click();
  await expect(page.getByRole("region", { name: MORNING.cardLabel, exact: true })).toBeVisible();
  await guard(page, "doctor's day, morning summary");
});

test("visit sheet: the prescription's actions, drug form and saved lists", async ({ page }) => {
  await karimInRoom(page);
  await lengthenNames(page);
  const workspace = await openVisitSheet(page);
  await workspace.getByRole("button", { name: VISIT.rxAdd, exact: true }).click();
  await expect(workspace.getByRole("group", { name: VISIT.rxDurationChipsLabel, exact: true })).toBeVisible();
  await guard(page, "visit sheet, drug form with duration chips");
  await workspace.getByRole("button", { name: VISIT.rxCancel, exact: true }).click();
  await workspace.getByRole("button", { name: VISIT.rxFromSaved, exact: true }).click();
  const saved = page.getByRole("dialog").filter({ has: page.getByRole("heading", { name: VISIT.rxTemplatesTitle }) });
  await expect(saved.getByRole("listitem").first()).toBeVisible();
  await guard(page, "saved prescription lists");
  // The lists' own list: the visit sheet around it has its own "عدّل" (the clinical strip's).
  await saved.getByRole("list", { name: VISIT.rxTemplatesTitle, exact: true }).getByRole("button", { name: VISIT.rxTemplateEdit, exact: true }).first().click();
  await expect(saved.getByLabel(VISIT.rxSaveNameLabel, { exact: true })).toBeVisible();
  await guard(page, "saved prescription list, editing");
});

test("book all sessions sheet", async ({ page }) => {
  // The demo's stalled plan (ياسر محمد) has three suggested sessions.
  await gotoRealDay(page, OWNER);
  await lengthenNames(page);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navFollowUps, exact: true }).click();
  await page.getByRole("group", { name: FU.tabsLabel, exact: true }).getByRole("button", { name: new RegExp(`^${FU.tabStalled}`) }).click();
  await page.getByRole("list", { name: FU.tabStalled, exact: true }).getByRole("listitem").first()
    .getByRole("button", { name: FU.openPlan, exact: true }).click();
  await page.getByRole("button", { name: BOOK_ALL.open, exact: true }).click();
  const sheet = page.getByRole("dialog").last();
  await expect(sheet.getByRole("list", { name: BOOK_ALL.resultsLabel, exact: true }).getByRole("listitem").first()).toBeVisible();
  await guard(page, "book all sessions");
  await sheet.getByRole("button", { name: new RegExp(`^${BOOK_ALL.change} `) }).first().click();
  await expect(sheet.getByLabel(BOOK_ALL.changeDayLabel, { exact: true })).toBeVisible();
  await guard(page, "book all sessions, changing a row");
});

test("visit sheet: the clinical strip, its editor and the new fields", async ({ page }) => {
  await karimInRoom(page);
  await lengthenNames(page);
  const workspace = await openVisitSheet(page);
  await expect(workspace.getByRole("region", { name: CLIN.stripLabel, exact: true }).first()).toBeVisible();
  await expect(workspace.getByLabel(VISIT.examLabel, { exact: true })).toBeVisible();
  await guard(page, "visit sheet, clinical strip and exam fields");
  await workspace.getByRole("region", { name: CLIN.stripLabel, exact: true }).first().getByRole("button", { name: CLIN.edit, exact: true }).click();
  await expect(page.getByRole("heading", { name: CLIN.sheetTitle, exact: true })).toBeVisible();
  await guard(page, "clinical profile editor");
});

test("settings: the forms tab and the form builder", async ({ page }) => {
  await karimInRoom(page);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navSettings, exact: true }).click();
  const settings = topLayer(page);
  await settings.getByRole("button", { name: FORMS.tab, exact: true }).click();
  await expect(settings.getByRole("listitem").filter({ hasText: "جلدية" })).toBeVisible();
  await guard(page, "settings, forms", settings);
  await settings.getByRole("listitem").filter({ hasText: "جلدية" }).getByRole("button", { name: FORMS.edit, exact: true }).click();
  await settings.getByRole("button", { name: `${FORMS.editField} نوع البشرة`, exact: true }).click();
  await expect(settings.getByLabel(FORMS.optionsLabel, { exact: true })).toBeVisible();
  await guard(page, "form builder, a field open", settings);
});

test("visit sheet: the dental chart and the physiotherapy form", async ({ page }) => {
  await karimInRoom(page);
  // Physiotherapy first, untouched: once the visit has a dental row it keeps the dental form.
  for (const form of ["علاج طبيعي", "أسنان"]) {
    await sidebar(page).getByRole("button", { name: SIDEBAR.navSettings, exact: true }).click();
    const settings = topLayer(page);
    await settings.getByRole("button", { name: S.settingsPractitionersTab, exact: true }).click();
    await settings.getByRole("listitem").filter({ hasText: SLOTS_DR }).getByLabel(FORMS.doctorFormLabel, { exact: true }).selectOption({ label: form });
    await expect(settings.getByText(FORMS.doctorFormSaved, { exact: true })).toBeVisible();
    await closeTop(page);
    const workspace = await openVisitSheet(page);
    const region = workspace.getByRole("region", { name: form, exact: true });
    if (form === "أسنان") {
      await region.getByRole("button", { name: `${SPECIALTY.toothPrefix} 36: ${SPECIALTY.noFindings}`, exact: true }).click();
      await region.getByRole("button", { name: SPECIALTY.findingCaries, exact: true }).click();
    }
    await expect(region).toBeVisible();
    // The tooth chart is the one sideways scroller a page may have (data-scroll-x).
    await guard(page, `visit sheet, ${form}`);
    await closeTop(page);
  }
});

test("attachments: the tab, the new attachment sheet and the viewer", async ({ page }) => {
  await karimInRoom(page);
  await lengthenNames(page);
  const workspace = await openVisitSheet(page);
  await workspace.getByRole("button", { name: ATT.visitButton, exact: true }).click();
  const panel = page.getByRole("region", { name: new RegExp(`^${ATT.headingPrefix} `) });
  await expect(panel).toBeVisible();
  await guard(page, "attachments tab");
  await panel.locator(`input[type=file][aria-label="${ATT.pickFile}"]`).setInputFiles({ name: "x.png", mimeType: "image/png", buffer: Buffer.from(demoPicture(400, 300)) });
  const sheet = page.getByRole("dialog").filter({ has: page.getByRole("heading", { name: ATT.newTitle, exact: true }) });
  await expect(sheet.getByRole("img", { name: ATT.previewLabel, exact: true })).toBeVisible();
  await guard(page, "new attachment sheet");
  await sheet.getByLabel(ATT.titleLabel, { exact: true }).fill("أشعة صدر بعد العلاج الطبيعي بأسبوعين");
  await sheet.getByRole("button", { name: ATT.save, exact: true }).click();
  await panel.getByRole("button", { name: new RegExp(`^أشعة صدر بعد`) }).click();
  await expect(page.getByRole("img", { name: "أشعة صدر بعد العلاج الطبيعي بأسبوعين", exact: true })).toBeVisible();
  await guard(page, "attachment viewer");
});

test("care plan sheet", async ({ page }) => {
  const workspace = await karimWorkspaceOnPlanDay(page);
  const plan = await fillNewPlan(page, workspace, PLAN_GOAL, [{ service: "كشف عام", count: "3", gap: "7" }]);
  await plan.getByLabel(PLAN.diagnosisField, { exact: true }).fill(PLAN_DIAGNOSIS);
  await plan.getByRole("button", { name: PLAN.startAction, exact: true }).click();
  await expect(plan.getByRole("heading", { name: PLAN.sessionsHeading, exact: true })).toBeVisible();
  await closeSheet(plan);
  await closeSheet(workspace);
  await lengthenNames(page);
  await rowFor(page, PATIENTS.karim).getByRole("button", { name: S.visitFormPillLabel, exact: true }).click();
  await topLayer(page).getByRole("button", { name: new RegExp(PLAN.badgePrefix) }).click();
  await expect(planSheet(page).getByRole("heading", { name: PLAN.sessionsHeading, exact: true })).toBeVisible();
  await guard(page, "care plan sheet", planSheet(page));
});

test("lock screen: picker and PIN pad", async ({ page }) => {
  await seededDayWithLongNames(page);
  await page.reload();
  const overlay = lockOverlay(page);
  await expect(overlay.getByRole("button", { name: new RegExp(ASSISTANT_NAME) })).toBeVisible();
  await guard(page, "lock picker", overlay);
  await overlay.getByRole("button", { name: new RegExp(ASSISTANT_NAME) }).click();
  await expect(overlay.getByRole("button", { name: "1", exact: true })).toBeVisible();
  await guard(page, "lock pad", overlay);
  await page.reload();
  await login(page, OWNER);
  await page.getByRole("button", { name: AUTH.lockButtonLabel, exact: true }).click();
  await expect(overlay.getByRole("button", { name: "1", exact: true })).toBeVisible();
  await guard(page, "re-lock pad", overlay);
});

test("the live turn: its cards, the patient's preview and the owner's settings tab", async ({ page }) => {
  // The demo's queue for today (db/demoTurn.ts): someone near, someone without a phone, and a doctor 40 minutes late.
  await gotoRealDay(page, OWNER);
  await lengthenNames(page);
  await selectPractitioner(page, QUEUE_DR);
  await expect(page.getByRole("region", { name: TURN.nearCardTitle, exact: true })).toBeVisible();
  await expect(page.getByRole("region", { name: TURN.lateListLabel, exact: true })).toBeVisible();
  await guard(page, "day queue, the turn's cards");

  await page.getByRole("button", { name: TURN.preview, exact: true }).click();
  const preview = page.getByRole("region", { name: TURN.previewTitle, exact: true });
  await expect(preview.getByTestId("patient-preview")).toBeVisible();
  await guard(page, "the patient's preview", preview);

  await page.getByRole("button", { name: S.settingsButtonLabel, exact: true }).click();
  const settings = topLayer(page);
  await settings.getByRole("button", { name: TURN.settingsTab, exact: true }).click();
  await expect(settings.getByRole("group", { name: TURN.nearTitle, exact: true })).toBeVisible();
  await guard(page, "settings, the turn", settings);
});

test("owner setup", async ({ page }) => {
  const text = JSON.parse(readFileSync(new URL("../../contract/identity-strings.json", import.meta.url), "utf8")) as Record<string, string>;
  const enforcedAt = "2026-12-20T10:00:00.000Z";
  const org_id = crypto.randomUUID();
  const location_id = crypto.randomUUID();
  const owner = {
    id: crypto.randomUUID(), org_id, user_id: crypto.randomUUID(), display_name: `منى الشريف ${LONG_NAME_TAIL}`, role: "owner",
    practitioner_id: null, location_scope: "all", practitioner_scope: "all", is_active: true, rev: 1,
    username: null, permissions: ["reports.view", "staff.manage"], pin_hash: null, pin_salt: null,
  };
  await page.route("**/api/health", (route) => route.fulfill({ json: { time: new Date().toISOString() } }));
  await page.route("**/api/devices/register", (route) => {
    const body = route.request().postDataJSON();
    return route.fulfill({ json: {
      token: "1|layout-guard-fixture", device_id: body.device_id, org_id, location_id, membership_id: owner.id,
      series: 1, identity_enforced_at: enforcedAt, owner_setup: "this_device",
      organization: { id: org_id, name: `عيادة ${LONG_NAME_TAIL}`, plan_tier: "small", created_at: "2026-12-20T09:00:00Z" },
      memberships: [owner], users: [{ id: owner.user_id, full_name: owner.display_name, is_active: true }],
      locations: [{ id: location_id, org_id, name: "الفرع الرئيسي", is_active: true }], practitioners: [],
    } });
  });
  await page.route(/\/api\/(sync|audit)\/(bootstrap|pull|push)(\?.*)?$/, (route) => {
    if (route.request().method() === "POST") return route.fulfill({ json: { results: [] } });
    return route.fulfill({ json: {
      cursor: "0", has_more: false, rows: [], identity_enforced_at: enforcedAt,
      identity_memberships: [{ id: owner.id, username: null, permissions: owner.permissions }],
    } });
  });
  await page.goto("/");
  const registration = page.getByRole("dialog", { name: activation.formAria });
  await guard(page, "device activation", registration);
  await registration.getByLabel(activation.phoneLabel).fill("+201001234567");
  await registration.getByLabel(activation.codeLabel).fill("CLT-7F3K-9QRT-4XWM-2BCD");
  await registration.getByRole("button", { name: activation.submitLabel }).click();
  await registration.getByRole("button", { name: activation.startLabel, exact: true }).click();
  const setup = page.getByRole("dialog", { name: text.ownerSetupTitle });
  await expect(setup).toBeVisible();
  await guard(page, "owner setup", setup);
});

test("the bottom bar and the reports table fade at an edge with more past it, and the bar shows the current item", async ({ page }) => {
  await page.setViewportSize({ width: 360, height: HEIGHT });
  await gotoSeededDay(page, OWNER);
  const bar = sidebar(page);
  const fade = (edge: "start" | "end") => page.locator(`[data-scroll-fade="${edge}"]`);
  // On the day screen, the first items: more past the end only.
  await expect(fade("end")).toBeVisible();
  await expect(fade("start")).toHaveCount(0);

  // An item past the edge, once current, is scrolled into view. The click is
  // dispatched in the page: Playwright's own click would scroll it first.
  const dashboard = bar.getByRole("button", { name: SIDEBAR.navDashboard, exact: true });
  await expect(dashboard).not.toBeInViewport({ ratio: 1 });
  await dashboard.dispatchEvent("click");
  await expect(dashboard).toHaveAttribute("aria-current", "page");
  await expect(dashboard).toBeInViewport({ ratio: 1 });
  await expect(fade("start")).toBeVisible();
  await bar.evaluate((nav) => nav.scrollTo({ left: -nav.scrollWidth }));
  await expect(fade("start")).toBeVisible();
  await expect(fade("end")).toHaveCount(0);

  await bar.getByRole("button", { name: SIDEBAR.navReports, exact: true }).click();
  await page.getByRole("group", { name: W.pageTabsLabel, exact: true }).getByRole("button", { name: W.tabReports, exact: true }).click();
  // The visits report's table is wider than the phone: its end fades.
  await page.getByLabel(R.fromLabel, { exact: true }).fill(SEEDED_DAY);
  await page.getByLabel(R.toLabel, { exact: true }).fill(SEEDED_DAY);
  await page.getByRole("group", { name: R.reportsNavLabel, exact: true }).getByRole("button", { name: R.titleVisits, exact: true }).click();
  const table = page.getByRole("region", { name: R.titleVisits, exact: true });
  await expect(table.getByRole("table")).toBeVisible();
  await expect(table.locator('[data-scroll-fade="end"]')).toBeVisible();
  await expect(table.locator('[data-scroll-fade="start"]')).toHaveCount(0);
  await table.locator("[data-scroll-x]").evaluate((scroller) => scroller.scrollTo({ left: -scroller.scrollWidth }));
  await expect(table.locator('[data-scroll-fade="start"]')).toBeVisible();
  await expect(table.locator('[data-scroll-fade="end"]')).toHaveCount(0);
});
