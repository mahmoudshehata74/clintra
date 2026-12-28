import { expect, test, type Locator, type Page } from "@playwright/test";
import { clinicalProfileStrings as C } from "../src/screens/patient/strings";
import {
  ASSISTANT_NAME,
  closeSheet,
  DEV_SEED_PINS,
  karimInRoom,
  openVisitSheet,
  OWNER_NAME,
  OWNER_PIN,
  PATIENTS,
  putRows,
  readStore,
  reloadAs,
  rxSection,
  syncSettled,
  VISIT,
} from "./support";

// Screen 23 (docs/design-phase-2-4.md's P5): the clinical profile's strip
// under the patient's header, its editor, and the visit's new fields. The
// demo (?demo=1) gives كريم an allergy to penicillin, high blood pressure and
// Amlodipine (src/db/demoPhaseTwo.ts).

const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };
const DESK = { name: ASSISTANT_NAME, pin: DEV_SEED_PINS.assistant };

const strip = (scope: Locator | Page) => scope.getByRole("region", { name: C.stripLabel, exact: true });
type StoredForm = { visit_id: string; data: Record<string, unknown> };

test("the strip shows كريم's allergy in red, the doctor changes it offline to none known, and it holds after a reload", async ({ page }) => {
  await karimInRoom(page);
  const workspace = await openVisitSheet(page);
  await expect(strip(workspace).first()).toContainText(`${C.allergies}بنسلين`);
  await expect(strip(workspace).first()).toContainText("ضغط");
  await expect(strip(workspace).first()).toContainText("Amlodipine 5mg");

  await page.context().setOffline(true);
  await strip(workspace).first().getByRole("button", { name: C.edit, exact: true }).click();
  const editor = page.getByRole("dialog").filter({ has: page.getByRole("heading", { name: C.sheetTitle, exact: true }) });
  await editor.getByRole("button", { name: `${C.remove} بنسلين`, exact: true }).click();
  await editor.getByRole("button", { name: C.noneKnownToggle, exact: true }).click();
  await editor.getByLabel(C.conditionsLabel, { exact: true }).fill("سكر");
  await editor.getByRole("button", { name: C.add, exact: true }).nth(1).click();
  await editor.getByRole("button", { name: C.save, exact: true }).click();
  await expect(editor).toHaveCount(0);
  await expect(strip(workspace).first()).toContainText(C.noneKnown);
  await expect(strip(workspace).first()).toContainText("ضغط، سكر");

  await page.context().setOffline(false);
  await closeSheet(workspace);
  await syncSettled(page);
  await reloadAs(page, OWNER);
  const again = await openVisitSheet(page);
  await expect(strip(again).first()).toContainText(C.noneKnown);
  const profiles = await readStore<{ allergies: string[]; no_known_allergies: boolean; chronic_conditions: string[] }>(page, "patient_clinical_profiles");
  expect(profiles.some((row) => row.no_known_allergies && row.chronic_conditions.join() === "ضغط,سكر")).toBe(true);
});

test("the allergy stays in sight above the drug form", async ({ page }) => {
  await karimInRoom(page);
  const workspace = await openVisitSheet(page);
  await workspace.getByRole("button", { name: VISIT.rxAdd, exact: true }).click();
  await expect(strip(rxSection(workspace))).toContainText("بنسلين");
});

test("the visit takes exam, investigations and pregnancy where it is asked, and keeps them after a reload", async ({ page }) => {
  await karimInRoom(page);
  const workspace = await openVisitSheet(page);
  // كريم is a man: "حمل" is not asked.
  await expect(workspace.getByRole("group", { name: VISIT.pregnancyLabel, exact: true })).toHaveCount(0);
  await workspace.getByLabel(VISIT.examLabel, { exact: true }).fill("شحوب في الجلد");
  await workspace.getByLabel(VISIT.investigationsLabel, { exact: true }).click();
  await workspace.getByLabel(VISIT.investigationsLabel, { exact: true }).fill("Hb 9");
  await workspace.getByLabel(VISIT.examLabel, { exact: true }).click();
  await closeSheet(workspace);
  await syncSettled(page);
  await reloadAs(page, OWNER);
  const again = await openVisitSheet(page);
  await expect(again.getByLabel(VISIT.examLabel, { exact: true })).toHaveValue("شحوب في الجلد");
  await expect(again.getByLabel(VISIT.investigationsLabel, { exact: true })).toHaveValue("Hb 9");
  const forms = await readStore<StoredForm>(page, "visit_form_data");
  expect(forms.some((form) => form.data.exam === "شحوب في الجلد" && form.data.investigations === "Hb 9")).toBe(true);
});

test("a patient recorded female, of the age, is asked حمل, and the answer holds after a reload", async ({ page }) => {
  await karimInRoom(page);
  await syncSettled(page);
  const patients = await readStore<Record<string, unknown> & { full_name: string }>(page, "patients");
  const karim = patients.find((patient) => patient.full_name === PATIENTS.karim)!;
  await putRows(page, [{ store: "patients", value: { ...karim, gender: "female", birth_year: 1992 } }]);
  await reloadAs(page, OWNER);
  const workspace = await openVisitSheet(page);
  const pregnancy = workspace.getByRole("group", { name: VISIT.pregnancyLabel, exact: true });
  await pregnancy.getByRole("button", { name: VISIT.pregnancyNo, exact: true }).click();
  await expect(pregnancy.getByRole("button", { name: VISIT.pregnancyNo, exact: true })).toHaveAttribute("aria-pressed", "true");
  await closeSheet(workspace);
  await syncSettled(page);
  await reloadAs(page, OWNER);
  const again = await openVisitSheet(page);
  await expect(again.getByRole("group", { name: VISIT.pregnancyLabel, exact: true }).getByRole("button", { name: VISIT.pregnancyNo, exact: true }))
    .toHaveAttribute("aria-pressed", "true");
  const forms = await readStore<StoredForm>(page, "visit_form_data");
  expect(forms.some((form) => form.data.pregnancy === "no")).toBe(true);
});

test("the front desk sees neither the strip nor the new fields", async ({ page }) => {
  await karimInRoom(page);
  await syncSettled(page);
  await reloadAs(page, DESK);
  const workspace = await openVisitSheet(page);
  // The sheet has loaded its patient before anything is counted as absent.
  await expect(workspace).toContainText(PATIENTS.karim);
  await expect(strip(workspace)).toHaveCount(0);
  await expect(workspace.getByLabel(VISIT.examLabel, { exact: true })).toHaveCount(0);
});
