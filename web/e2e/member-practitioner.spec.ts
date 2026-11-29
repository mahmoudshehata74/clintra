import { expect, test } from "@playwright/test";
import { addDrug, closeSheet, karimInRoom, login, openVisitSheet,
  OWNER_NAME, OWNER_PIN, S, SIDEBAR, SLOTS_DR, sidebar } from "./support";

test("أنا الدكتور ده links the owner and restores doctor access and prescribing", async ({ page }) => {
  await karimInRoom(page);
  await page.evaluate(async () => {
    const opened = indexedDB.open("clintra");
    const database = await new Promise<IDBDatabase>((resolve, reject) => {
      opened.onsuccess = () => resolve(opened.result);
      opened.onerror = () => reject(opened.error);
    });
    await new Promise<void>((resolve, reject) => {
      const transaction = database.transaction("memberships", "readwrite");
      const store = transaction.objectStore("memberships");
      const rows = store.getAll();
      rows.onsuccess = () => {
        const owner = (rows.result as { role: string; practitioner_id: string | null; practitioner_scope: string }[])
          .find((row) => row.role === "owner");
        if (!owner) { reject(new Error("owner missing")); return; }
        owner.practitioner_id = null;
        owner.practitioner_scope = "all";
        store.put(owner);
      };
      transaction.oncomplete = () => resolve();
      transaction.onerror = () => reject(transaction.error);
    });
    database.close();
  });
  await page.reload();
  await login(page, { name: OWNER_NAME, pin: OWNER_PIN });
  await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navDoctor, exact: true })).toHaveCount(0);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navSettings, exact: true }).click();
  const settings = page.getByRole("dialog");
  await settings.getByRole("button", { name: S.settingsStaffTab, exact: true }).click();
  const ownerRow = settings.getByRole("listitem").filter({ hasText: OWNER_NAME });
  await ownerRow.getByRole("button", { name: "الطبيب المرتبط", exact: true }).click();
  await ownerRow.getByLabel("الطبيب المرتبط", { exact: true }).selectOption({ label: SLOTS_DR });
  await ownerRow.getByRole("button", { name: "حفظ الطبيب المرتبط" }).click();
  await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navDoctor, exact: true })).toBeVisible();
  await expect(sidebar(page).getByRole("button", { name: SIDEBAR.navVisit, exact: true })).toBeVisible();
  await closeSheet(settings);
  const visit = await openVisitSheet(page);
  await addDrug(visit, { name: "Ibuprofen 400mg", instructions: "قرص بعد الأكل" });
  await expect(visit).toContainText("Ibuprofen 400mg");
});
