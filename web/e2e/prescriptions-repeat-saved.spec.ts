import { expect, test, type Locator, type Page } from "@playwright/test";
import { addDaysToClinicDay, cairoInstant, todayInCairo } from "../src/domain/time";
import { formatSlashDayMonth } from "../src/domain/slashDate";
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

// Screen 24 (docs/design-phase-2-4.md's P3): in the visit, "كرّر آخر وصفة",
// the saved lists ("من المحفوظة", "احفظ دي") and the duration chips.

const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };
type StoredItem = { id: string; prescription_id: string; name: string; duration: string | null; duration_days: number | null; is_ongoing: boolean };
type Stored = Record<string, unknown> & { id: string };

const actions = (workspace: Locator) => rxSection(workspace);

/** The drug lines of Karim's prescription today (the demo has an earlier one of another patient's). */
async function karimsItems(page: Page): Promise<StoredItem[]> {
  const karim = (await readStore<Stored>(page, "patients")).find((patient) => patient.full_name === PATIENTS.karim)!;
  const visitIds = new Set((await readStore<Stored>(page, "visits"))
    .filter((visit) => visit.patient_id === karim.id && visit.visit_date === todayInCairo()).map((visit) => visit.id));
  const prescription = (await readStore<Stored>(page, "prescriptions")).find((row) => visitIds.has(row.visit_id as string))!;
  return (await readStore<StoredItem>(page, "prescription_items")).filter((item) => item.prescription_id === prescription.id);
}
const drugRow = (workspace: Locator, name: string) => rxSection(workspace).getByRole("listitem").filter({ hasText: name });

/** Adds a drug by its form, picking a duration chip. */
async function addDrugWithChip(workspace: Locator, name: string, instructions: string, chip: string): Promise<void> {
  await workspace.getByRole("button", { name: VISIT.rxAdd, exact: true }).click();
  await workspace.getByLabel(VISIT.rxNameLabel, { exact: true }).fill(name);
  await workspace.getByLabel(VISIT.rxInstructionsLabel, { exact: true }).fill(instructions);
  await workspace.getByRole("group", { name: VISIT.rxDurationChipsLabel, exact: true }).getByRole("button", { name: chip, exact: true }).click();
  await expect(workspace.getByLabel(VISIT.rxDurationLabel, { exact: true })).toHaveValue(chip);
  await workspace.getByRole("button", { name: VISIT.rxAddConfirm, exact: true }).click();
  await expect(drugRow(workspace, name)).toBeVisible();
}

/** Karim's earlier visit, a month ago, with a printed prescription of two drugs: written straight into the store. */
async function earlierPrescription(page: Page): Promise<string> {
  await syncSettled(page);
  const karim = (await readStore<Stored>(page, "patients")).find((patient) => patient.full_name === PATIENTS.karim)!;
  const today = (await readStore<Stored>(page, "visits")).find((visit) => visit.patient_id === karim.id && visit.visit_date === todayInCairo())!;
  const [device] = await readStore<{ series: number | null }>(page, "device");
  const day = addDaysToClinicDay(todayInCairo(), -30);
  const at = (time: string) => cairoInstant(day, time as `${number}:${number}`);
  const item = (position: number, name: string, duration: string, days: number) => ({
    store: "prescription_items",
    value: { id: `earlier-drug-${position}`, prescription_id: "earlier-rx", name, form: null, instructions: "قرص مرة يوميًا",
      duration, duration_days: days, is_ongoing: false, note: null, position, rev: 1 },
  });
  await putRows(page, [
    { store: "visits", value: { ...today, id: "earlier-visit", visit_date: day, position: 1, scheduled_at: at("10:00"),
      unique_scheduled_at: at("10:00"), status: "completed", arrived_at: at("09:55"), started_at: at("10:00"), ended_at: at("10:15"),
      created_at: at("08:00"), note: null } },
    { store: "prescriptions", value: { id: "earlier-rx", org_id: today.org_id, location_id: today.location_id, visit_id: "earlier-visit",
      patient_id: karim.id, practitioner_id: today.practitioner_id, series: device.series ?? 1, issued_year: Number(day.slice(0, 4)),
      number: 900, diagnosis: null, printed_at: at("10:14"), created_by: today.created_by, created_at: at("10:05"), rev: 1 } },
    item(1, "Amlodipine 5mg", "شهر", 30),
    item(2, "Omeprazole 20mg", "أسبوعين", 14),
  ]);
  return day;
}

test("كرّر آخر وصفة copies the last prescription's drugs, leaves out one already written, offline, and keeps them after a reload", async ({ page }) => {
  await karimInRoom(page);
  const earlierDay = await earlierPrescription(page);
  await reloadAs(page, OWNER);
  const workspace = await openVisitSheet(page);
  await addDrugWithChip(workspace, "omeprazole 20MG", "كبسولة قبل الفطار", "أسبوع");

  await page.context().setOffline(true);
  await actions(workspace).getByRole("button", { name: `${VISIT.rxRepeatLast} · ${formatSlashDayMonth(earlierDay)}` }).click();
  await expect(rxSection(workspace).getByRole("status")).toHaveText(`${VISIT.rxAddedPrefix} دواء واحد، ودواء واحد ${VISIT.rxAlreadyThere}`);
  await expect(rxSection(workspace).getByRole("listitem")).toHaveCount(2);
  await expect(drugRow(workspace, "Amlodipine 5mg")).toContainText(`${VISIT.rxDurationPrefix} شهر`);

  await page.context().setOffline(false);
  await closeSheet(workspace);
  await syncSettled(page);
  await reloadAs(page, OWNER);
  const again = await openVisitSheet(page);
  await expect(rxSection(again).getByRole("listitem")).toHaveCount(2);
  const items = await karimsItems(page);
  expect(items.map((item) => [item.name, item.duration, item.duration_days, item.is_ongoing]).sort()).toEqual([
    ["Amlodipine 5mg", "شهر", 30, false],
    ["omeprazole 20MG", "أسبوع", 7, false],
  ]);
});

test("the duration chips fill the text and its days; مستمر has none", async ({ page }) => {
  await karimInRoom(page);
  const workspace = await openVisitSheet(page);
  await addDrugWithChip(workspace, "Levothyroxine 50mcg", "قرص الصبح على الريق", "مستمر");
  await addDrugWithChip(workspace, "Ferrous sulfate 325mg", "قرص مرة يوميًا", "شهر");
  // Typed text is read too: "10 days" is ten days.
  await workspace.getByRole("button", { name: VISIT.rxAdd, exact: true }).click();
  await workspace.getByLabel(VISIT.rxNameLabel, { exact: true }).fill("Azithromycin 500mg");
  await workspace.getByLabel(VISIT.rxInstructionsLabel, { exact: true }).fill("قرص مرة يوميًا");
  await workspace.getByLabel(VISIT.rxDurationLabel, { exact: true }).fill("3 days");
  await workspace.getByRole("button", { name: VISIT.rxAddConfirm, exact: true }).click();
  await expect(drugRow(workspace, "Azithromycin 500mg")).toBeVisible();

  const items = await karimsItems(page);
  expect(items.map((item) => [item.name, item.duration_days, item.is_ongoing]).sort()).toEqual([
    ["Azithromycin 500mg", 3, false],
    ["Ferrous sulfate 325mg", 30, false],
    ["Levothyroxine 50mcg", null, true],
  ]);
});

test("احفظ دي saves the list offline, kept after a reload; من المحفوظة adds it back, edits and removes it", async ({ page }) => {
  await karimInRoom(page);
  let workspace = await openVisitSheet(page);
  await addDrugWithChip(workspace, "Amlodipine 5mg", "قرص مرة يوميًا", "شهر");
  await addDrugWithChip(workspace, "Bisoprolol 2.5mg", "قرص الصبح", "مستمر");

  await page.context().setOffline(true);
  await actions(workspace).getByRole("button", { name: VISIT.rxSaveThis, exact: true }).click();
  await workspace.getByLabel(VISIT.rxSaveNameLabel, { exact: true }).fill("متابعة الضغط");
  await workspace.getByRole("button", { name: VISIT.rxSaveConfirm, exact: true }).click();
  await expect(rxSection(workspace).getByRole("status")).toHaveText(VISIT.rxSaved);
  await page.context().setOffline(false);
  await closeSheet(workspace);
  await syncSettled(page);
  await reloadAs(page, OWNER);
  workspace = await openVisitSheet(page);

  // A drug taken out of the prescription comes back from the saved list; the other is not doubled.
  await drugRow(workspace, "Bisoprolol 2.5mg").getByRole("button", { name: VISIT.rxRemove, exact: true }).click();
  await expect(drugRow(workspace, "Bisoprolol 2.5mg")).toHaveCount(0);
  await actions(workspace).getByRole("button", { name: VISIT.rxFromSaved, exact: true }).click();
  const sheet = page.getByRole("dialog").filter({ has: page.getByRole("heading", { name: VISIT.rxTemplatesTitle }) });
  // The demo doctor already keeps two lists; this one is found by its own name.
  const listNamed = (name: string) => sheet.getByRole("listitem").filter({ has: page.getByText(name, { exact: true }) });
  const saved = listNamed("متابعة الضغط");
  await expect(saved).toContainText("Amlodipine 5mg · Bisoprolol 2.5mg");
  await saved.getByRole("button", { name: VISIT.rxTemplateAdd, exact: true }).click();
  await expect(sheet).toHaveCount(0);
  await expect(rxSection(workspace).getByRole("status")).toHaveText(`${VISIT.rxAddedPrefix} دواء واحد، ودواء واحد ${VISIT.rxAlreadyThere}`);
  await expect(rxSection(workspace).getByRole("listitem")).toHaveCount(2);

  // عدّل: rename it and take a drug out; then remove the list.
  await actions(workspace).getByRole("button", { name: VISIT.rxFromSaved, exact: true }).click();
  await listNamed("متابعة الضغط").getByRole("button", { name: VISIT.rxTemplateEdit, exact: true }).click();
  await sheet.getByLabel(VISIT.rxSaveNameLabel, { exact: true }).fill("متابعة الضغط · أول شهر");
  await sheet.getByRole("listitem").filter({ hasText: "Bisoprolol 2.5mg" }).getByRole("button", { name: VISIT.rxTemplateRemoveDrug, exact: true }).click();
  await sheet.getByRole("button", { name: VISIT.rxTemplateSave, exact: true }).click();
  const renamed = listNamed("متابعة الضغط · أول شهر");
  await expect(renamed).toContainText("Amlodipine 5mg");
  await expect(renamed).not.toContainText("Bisoprolol");
  await renamed.getByRole("button", { name: VISIT.rxTemplateEdit, exact: true }).click();
  await sheet.getByRole("button", { name: VISIT.rxTemplateArchive, exact: true }).click();
  await expect(renamed).toHaveCount(0);
  await expect(listNamed("ضغط: أول شهر")).toBeVisible();

  await syncSettled(page);
  const stored = (await readStore<{ name: string; archived_at: string | null }>(page, "prescription_templates"))
    .find((row) => row.name === "متابعة الضغط · أول شهر")!;
  expect(stored.archived_at).not.toBeNull();
});

test("the front desk sees the prescription but none of its doctor's actions", async ({ page }) => {
  await karimInRoom(page);
  const workspace = await openVisitSheet(page);
  await addDrugWithChip(workspace, "Amlodipine 5mg", "قرص مرة يوميًا", "شهر");
  await closeSheet(workspace);
  await syncSettled(page);

  await reloadAs(page, { name: ASSISTANT_NAME, pin: DEV_SEED_PINS.assistant });
  const asDesk = await openVisitSheet(page);
  await expect(drugRow(asDesk, "Amlodipine 5mg")).toBeVisible();
  for (const label of [VISIT.rxFromSaved, VISIT.rxSaveThis]) {
    await expect(asDesk.getByRole("button", { name: label, exact: true })).toHaveCount(0);
  }
  await expect(asDesk.getByRole("button", { name: new RegExp(`^${VISIT.rxRepeatLast}`) })).toHaveCount(0);
});
