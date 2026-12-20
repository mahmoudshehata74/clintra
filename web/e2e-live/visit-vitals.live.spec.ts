import { expect, test } from "@playwright/test";
import { closeSheet, readStore, rowFor, S, visitSheet } from "../e2e/support";
import { bookNew, eventually, openDevice, pushed, setUpClinic } from "./liveSupport";
import { provisionOrg, removeLiveOrgs, startApi, stopApi } from "./liveServer";

test("A records arrival vitals and B pulls and shows them", async ({ browser }) => {
  await startApi();
  let orgId: string | undefined;
  try {
    const org = await provisionOrg({ legacy: true });
    orgId = org.orgId;
    const a = await openDevice(browser, org, "A");
    const b = await openDevice(browser, org, "B");
    try {
      await setUpClinic(a);
      await eventually([a, b], async () =>
        (await readStore<{ name: string }>(b.page, "services")).filter((service) => service.name === "كشف عام").length, 1);
      const patient = "Live Vitals Patient";
      await bookNew(a, patient);
      const row = rowFor(a.page, patient);
      await row.locator("button").filter({ hasText: patient }).click(); // booked to arrived
      await row.getByRole("button", { name: S.visitFormPillLabel, exact: true }).click();
      const aSheet = visitSheet(a.page);
      await aSheet.getByLabel("الضغط الانقباضي", { exact: true }).fill("120");
      await aSheet.getByLabel("الضغط الانقباضي", { exact: true }).blur();
      await aSheet.getByLabel("الضغط الانبساطي", { exact: true }).fill("80");
      await aSheet.getByLabel("الضغط الانبساطي", { exact: true }).blur();
      await aSheet.getByLabel("النبض", { exact: true }).fill("78");
      await aSheet.getByLabel("النبض", { exact: true }).blur();
      await closeSheet(aSheet);
      await eventually([a], () => pushed(a), true);
      await eventually([a, b], async () =>
        (await readStore<{ data: { pulse?: number } }>(b.page, "visit_form_data"))
          .some((form) => form.data.pulse === 78), true);
      await expect(rowFor(b.page, patient)).toBeVisible();
      await rowFor(b.page, patient).getByRole("button", { name: S.visitFormPillLabel, exact: true }).click();
      const bSheet = visitSheet(b.page);
      await expect(bSheet.getByLabel("الضغط الانقباضي", { exact: true })).toHaveValue("120");
      await expect(bSheet.getByLabel("الضغط الانبساطي", { exact: true })).toHaveValue("80");
      await expect(bSheet.getByLabel("النبض", { exact: true })).toHaveValue("78");
      expect(a.errors).toEqual([]);
      expect(b.errors).toEqual([]);
    } finally {
      await a.context.close();
      await b.context.close();
    }
  } finally {
    await stopApi();
    if (orgId) await removeLiveOrgs([orgId]);
  }
});
