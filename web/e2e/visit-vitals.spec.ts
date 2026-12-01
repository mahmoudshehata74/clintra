import { expect, test } from "@playwright/test";
import { shotDirectory } from "./browserArtifacts";
import {
  closeSheet, gotoSeededDay, openProfileFromSearch, OWNER_NAME, OWNER_PIN, PATIENTS,
  PROFILE, reloadAs, rowFor, S, selectPractitioner, SLOTS_DR, visitSheet,
} from "./support";

for (const colorScheme of ["light", "dark"] as const) {
  test(`assistant records arrival vitals and the doctor reads them in ${colorScheme}`, async ({ page }, testInfo) => {
    await page.emulateMedia({ colorScheme });
    await gotoSeededDay(page); // assistant
    await selectPractitioner(page, SLOTS_DR);
    await rowFor(page, PATIENTS.karim).getByRole("button", { name: S.visitFormPillLabel, exact: true }).click();
    const sheet = visitSheet(page);
    await expect(sheet.getByRole("region", { name: "العلامات الحيوية" })).toBeVisible();
    await expect(sheet.getByPlaceholder(S.visitFormDiagnosisPlaceholder)).toHaveCount(0);
    for (const [label, value] of [
      ["الضغط الانقباضي", "120"], ["الضغط الانبساطي", "80"], ["النبض", "78"],
      ["الحرارة", "37.0"], ["الوزن", "72.5"], ["الطول", "175"],
    ] as const) {
      const input = sheet.getByLabel(label, { exact: true });
      await input.fill(value);
      await input.blur();
      await expect(input).toHaveValue(value);
    }
    await expect(sheet).toContainText("مؤشر كتلة الجسم: 23.7");
    const shots = shotDirectory("e2e/vitals-shots");
    await sheet.getByRole("region", { name: "العلامات الحيوية" }).screenshot({ path: `${shots}/${testInfo.project.name}-${colorScheme}-assistant.png` });
    await closeSheet(sheet);

    const karim = rowFor(page, PATIENTS.karim);
    await karim.locator("button").filter({ hasText: PATIENTS.karim }).click(); // arrived to in room
    await karim.locator("button").filter({ hasText: PATIENTS.karim }).click(); // in room to completed

    await openProfileFromSearch(page, PATIENTS.karim, PATIENTS.karim);
    const timeline = page.getByRole("region", { name: PROFILE.timelineLabel, exact: true });
    await expect(timeline).toContainText("ضغط 120/80 · نبض 78 · حرارة 37.0 · وزن 72.5");
    await expect(timeline).not.toContainText("التهاب وتر الرضفة");

    await reloadAs(page, { name: OWNER_NAME, pin: OWNER_PIN });
    await selectPractitioner(page, SLOTS_DR);
    await rowFor(page, PATIENTS.karim).getByRole("button", { name: S.visitFormPillLabel, exact: true }).click();
    const doctorSheet = visitSheet(page);
    await expect(doctorSheet.getByLabel("النبض", { exact: true })).toHaveValue("78");
    await expect(doctorSheet.getByPlaceholder(S.visitFormDiagnosisPlaceholder)).toBeVisible();
    await doctorSheet.getByRole("button", { name: "تعديل", exact: true }).click();
    await doctorSheet.getByLabel("النبض", { exact: true }).last().fill("79");
    await doctorSheet.getByLabel("سبب التعديل", { exact: true }).fill("تصحيح القياس بعد مراجعة السجل");
    await doctorSheet.getByRole("button", { name: "حفظ التعديل", exact: true }).click();
    await expect(doctorSheet.getByLabel("النبض", { exact: true }).first()).toHaveValue("79");
    await expect(doctorSheet).toContainText("تم التعديل");
    await doctorSheet.getByRole("region", { name: "العلامات الحيوية" }).screenshot({ path: `${shots}/${testInfo.project.name}-${colorScheme}-doctor.png` });
  });
}
