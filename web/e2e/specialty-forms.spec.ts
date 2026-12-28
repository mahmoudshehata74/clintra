import { expect, test, type Locator, type Page } from "@playwright/test";
import { addDaysToClinicDay, cairoInstant, todayInCairo } from "../src/domain/time";
import { formBuilderStrings as B } from "../src/screens/day/formBuilderStrings";
import { specialtyFormStrings as F } from "../src/screens/visit/strings";
import {
  closeSheet,
  karimInRoom,
  MSG,
  openVisitSheet,
  OWNER_NAME,
  OWNER_PIN,
  PATIENTS,
  putRows,
  readStore,
  reloadAs,
  S,
  sidebar,
  SIDEBAR,
  SLOTS_DR,
  syncSettled,
} from "./support";

// Screens 26, 27 and 28 (docs/design-phase-2-4.md's P6): the doctor's
// specialty form in the visit, the dental chart, physiotherapy compared
// with earlier sessions, and the owner's forms in الإعدادات. The demo
// (?demo=1) gives the clinic a form of its own, "جلدية" (src/db/demoPhaseTwo.ts).

const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };
const DENTAL = "أسنان";
const PHYSIO = "علاج طبيعي";

type StoredForm = { visit_id: string; form_definition_id: string; data: Record<string, unknown> };

async function openSettingsTab(page: Page, tab: string): Promise<Locator> {
  await sidebar(page).getByRole("button", { name: SIDEBAR.navSettings, exact: true }).click();
  const settings = page.getByRole("dialog");
  await settings.getByRole("button", { name: tab, exact: true }).click();
  await expect(settings.getByRole("button", { name: tab, exact: true })).toHaveAttribute("aria-pressed", "true");
  return settings;
}

/** الإعدادات ← الأطباء: gives the slots doctor (the owner's own practitioner) a form, then closes settings. */
async function giveOwnForm(page: Page, form: string): Promise<void> {
  const settings = await openSettingsTab(page, S.settingsPractitionersTab);
  const row = settings.getByRole("listitem").filter({ hasText: SLOTS_DR });
  await row.getByLabel(B.doctorFormLabel, { exact: true }).selectOption({ label: form });
  await expect(row.getByText(B.doctorFormSaved, { exact: true })).toBeVisible();
  await closeSheet(settings);
}

const formRegion = (scope: Locator, name: string) => scope.getByRole("region", { name, exact: true });

test("the dentist marks a tooth offline, the arrow keys move along the chart, and the chart holds after a reload", async ({ page }) => {
  await karimInRoom(page);
  await giveOwnForm(page, DENTAL);
  const workspace = await openVisitSheet(page);
  const form = formRegion(workspace, DENTAL);
  const chart = form.getByRole("group", { name: F.chartLabel, exact: true });

  await page.context().setOffline(true);
  await chart.getByRole("button", { name: `${F.toothPrefix} 36: ${F.noFindings}`, exact: true }).click();
  await expect(form.getByText("ضرس أول سفلي شمال", { exact: true })).toBeVisible();
  await form.getByRole("group", { name: `${F.findingsHeading} ${F.toothPrefix} 36`, exact: true })
    .getByRole("button", { name: F.findingCaries, exact: true }).click();
  const surfaces = form.getByRole("group", { name: `${F.surface} ${F.toothPrefix} 36`, exact: true });
  await surfaces.getByRole("button", { name: F.surfaceO, exact: true }).click();
  await surfaces.getByRole("button", { name: F.surfaceM, exact: true }).click();
  const marked = `${F.toothPrefix} 36: ${F.findingCaries} (${F.surfaceO}، ${F.surfaceM}) · ${F.changedHere}`;
  await expect(chart.getByRole("button", { name: marked, exact: true })).toHaveAttribute("aria-pressed", "true");

  // One tab stop for the chart; the arrows move along the row as drawn and across the arches.
  await chart.getByRole("button", { name: marked, exact: true }).focus();
  await page.keyboard.press("ArrowRight");
  await expect(chart.getByRole("button", { name: `${F.toothPrefix} 37: ${F.noFindings}`, exact: true })).toBeFocused();
  await page.keyboard.press("ArrowUp");
  await expect(chart.getByRole("button", { name: `${F.toothPrefix} 27: ${F.noFindings}`, exact: true })).toBeFocused();

  await page.context().setOffline(false);
  await closeSheet(workspace);
  await syncSettled(page);
  await reloadAs(page, OWNER);
  const again = await openVisitSheet(page);
  await expect(formRegion(again, DENTAL).getByRole("button", { name: marked, exact: true })).toBeVisible();
  const forms = await readStore<StoredForm>(page, "visit_form_data");
  expect(forms.some((row) => JSON.stringify(row.data.teeth) === JSON.stringify({ "36": [{ finding: "caries", surfaces: ["O", "M"] }] }))).toBe(true);
});

test("the physiotherapy form reads the patient's earlier sessions beside today's", async ({ page }) => {
  await karimInRoom(page);
  await giveOwnForm(page, PHYSIO);
  // Two earlier sessions of كريم's, written straight to the store (e2e/support.ts's putRows): settled first, reloaded after.
  await syncSettled(page);
  const visits = await readStore<Record<string, unknown> & { id: string; patient_id: string; visit_date: string }>(page, "visits");
  const patients = await readStore<{ id: string; full_name: string }>(page, "patients");
  const karim = patients.find((row) => row.full_name === PATIENTS.karim)!;
  const today = visits.find((row) => row.patient_id === karim.id && row.visit_date === todayInCairo())!;
  const definitions = await readStore<{ id: string; template_id: string; is_current: boolean; schema: { fields: { key: string }[] } }>(page, "form_definitions");
  const physio = definitions.find((row) => row.is_current && row.schema.fields.some((field) => field.key === "range_of_motion"))!;
  const earlier = [
    { days: 14, pain: 7, bend: 85 },
    { days: 7, pain: 5, bend: 95 },
  ].flatMap(({ days, pain, bend }, index) => {
    const day = addDaysToClinicDay(todayInCairo(), -days);
    const { unique_scheduled_at: _slot, ...base } = today;
    void _slot;
    const visit = { ...base, id: crypto.randomUUID(), visit_date: day, position: 90 + index, scheduled_at: null, status: "completed",
      arrived_at: cairoInstant(day, "10:00"), started_at: cairoInstant(day, "10:05"), ended_at: cairoInstant(day, "10:20") };
    return [
      { store: "visits", value: visit },
      { store: "visit_form_data", value: { id: crypto.randomUUID(), visit_id: visit.id, form_definition_id: physio.id, rev: 1,
        data: { pain, range_of_motion: [{ label: "ثني الركبة", side: "right", value: bend }] } } },
    ];
  });
  await putRows(page, earlier);
  await reloadAs(page, OWNER);

  const form = formRegion(await openVisitSheet(page), PHYSIO);
  await expect(form).toContainText("كان 7 في أول جلسة، و5 المرة اللي فاتت");
  await expect(form).toContainText("كان 85 في أول جلسة، و95 المرة اللي فاتت");
  await form.getByRole("button", { name: "4", exact: true }).click();
  await expect(form).toContainText(`كان 7 في أول جلسة، و5 المرة اللي فاتت · ${F.better}`);
});

test("the physiotherapist fills pain, a measure and what was done, and sends the home exercises", async ({ page }) => {
  await karimInRoom(page);
  await giveOwnForm(page, PHYSIO);
  const workspace = await openVisitSheet(page);
  const form = formRegion(workspace, PHYSIO);
  await form.getByRole("button", { name: "4", exact: true }).click();
  await expect(form.getByRole("button", { name: "4", exact: true })).toHaveAttribute("aria-pressed", "true");
  const bend = form.getByLabel(`${F.measureValue} ثني الركبة ${F.sideRight}`, { exact: true });
  await bend.fill("110");
  await bend.blur();
  await form.getByRole("button", { name: "تمارين تقوية", exact: true }).click();
  const exercises = form.getByLabel("تمارين البيت", { exact: true });
  await exercises.fill("رفع الساق مفرودة 3 × 10");
  await exercises.blur();

  await form.getByRole("button", { name: F.sendExercises, exact: true }).click();
  const send = page.getByRole("dialog").filter({ has: page.getByRole("heading", { name: MSG.sendSheetTitle, exact: true }) });
  await expect(send.getByLabel(MSG.sendBodyLabel, { exact: true })).toHaveValue("رفع الساق مفرودة 3 × 10");
  await closeSheet(send);

  await closeSheet(workspace);
  await syncSettled(page);
  await reloadAs(page, OWNER);
  const again = formRegion(await openVisitSheet(page), PHYSIO);
  await expect(again.getByRole("button", { name: "4", exact: true })).toHaveAttribute("aria-pressed", "true");
  await expect(again.getByLabel(`${F.measureValue} ثني الركبة ${F.sideRight}`, { exact: true })).toHaveValue("110");
  await expect(again.getByRole("button", { name: "تمارين تقوية", exact: true })).toHaveAttribute("aria-pressed", "true");
});

test("the owner builds a form, keeps a draft while offline, publishes it online, and archives the clinic's old one", async ({ page }) => {
  await karimInRoom(page);
  const settings = await openSettingsTab(page, B.tab);
  await expect(settings.getByRole("listitem").filter({ hasText: "جلدية" })).toContainText(B.clinicBadge);
  await settings.getByRole("button", { name: B.newForm, exact: true }).click();
  await settings.getByLabel(B.nameLabel, { exact: true }).fill("متابعة السكر");
  await settings.getByRole("button", { name: B.addField, exact: true }).click();
  await settings.getByLabel(B.fieldLabel, { exact: true }).fill("السكر الصايم");
  await settings.getByLabel(B.fieldType, { exact: true }).selectOption({ label: "رقم" });
  // The preview is the visit's own renderer.
  await expect(settings.getByRole("region", { name: "متابعة السكر", exact: true }).getByLabel("السكر الصايم", { exact: true })).toBeVisible();

  await page.context().setOffline(true);
  const publish = settings.getByRole("button", { name: `${B.publish} 1`, exact: true });
  await expect(publish).toBeDisabled();
  await expect(settings).toContainText(B.needsConnection);
  await settings.getByRole("button", { name: B.saveDraft, exact: true }).click();
  await expect(settings).toContainText(B.draftSaved);
  await page.context().setOffline(false);

  await expect(publish).toBeEnabled();
  await publish.click();
  const published = settings.getByRole("listitem").filter({ hasText: "متابعة السكر" });
  await expect(published).toContainText(`${B.versionWord} 1`);
  const templates = await readStore<{ name: string; org_id: string | null }>(page, "specialty_templates");
  expect(templates.filter((row) => row.org_id !== null).map((row) => row.name).sort()).toEqual(["جلدية", "متابعة السكر"]);

  const old = settings.getByRole("listitem").filter({ hasText: "جلدية" });
  await old.getByRole("button", { name: B.archive, exact: true }).click();
  await old.getByRole("button", { name: B.archiveAction, exact: true }).click();
  await expect(settings.getByRole("listitem").filter({ hasText: "جلدية" })).toHaveCount(0);

  // The new form is a doctor's to pick now.
  await settings.getByRole("button", { name: S.settingsPractitionersTab, exact: true }).click();
  const choice = settings.getByRole("listitem").filter({ hasText: SLOTS_DR }).getByLabel(B.doctorFormLabel, { exact: true });
  await expect(choice.locator("option", { hasText: "متابعة السكر" })).toHaveCount(1);
  await expect(choice.locator("option", { hasText: "جلدية" })).toHaveCount(0);
});
