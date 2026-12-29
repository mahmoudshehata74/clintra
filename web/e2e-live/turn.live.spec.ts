import { execFile } from "node:child_process";
import { promisify } from "node:util";
import { fileURLToPath } from "node:url";
import { expect, test, type Page } from "@playwright/test";
import { shotDirectory } from "../e2e/browserArtifacts";
import { readStore, rowFor } from "../e2e/support";
import { todayInCairo } from "../src/domain/time";
import { eventually, openDevice, queueToday, setUpClinic, walkIn } from "./liveSupport";
import { API_PORT, provisionOrg, removeLiveOrgs, startApi, stopApi } from "./liveServer";

const exec = promisify(execFile);

/** The row's one-tap advance, to `status` (a completed queue row reads its end time, not a status word). */
async function advance(page: Page, name: string, status: string): Promise<void> {
  const row = rowFor(page, name);
  await row.locator("button").filter({ hasText: name }).click();
  await expect(row).toHaveAttribute("data-visit-status", status);
}

/** A link for one of the live clinic's visits (turnFixture.php): its token. */
async function linkFor(visitId: string): Promise<string> {
  const { stdout } = await exec("php", [fileURLToPath(new URL("./turnFixture.php", import.meta.url)), visitId], {
    cwd: fileURLToPath(new URL("../../api/", import.meta.url)),
    env: { ...process.env, DB_DATABASE: "clintra_test" },
  });
  return stdout.trim();
}

// TURN.md's live run: two devices of one clinic and the patient's page, against
// the real API. The doctor calls the next patient on one device; the page's
// number drops within 30 seconds (the page reloads itself every 30 to 60).
test("the doctor calls the next patient on one device, and the patient's page drops within 30 seconds", async ({ browser }) => {
  await removeLiveOrgs();
  await startApi();
  const org = await provisionOrg();
  const a = await openDevice(browser, org, "A");
  const b = await openDevice(browser, org, "B");
  const page = await (await browser.newContext()).newPage();
  try {
    await setUpClinic(a);
    await queueToday(a, org);
    for (const name of ["مريض تجريبي أول", "مريض تجريبي تاني", "مريض تجريبي تالت"]) {
      await walkIn(a, name);
    }
    await advance(a.page, "مريض تجريبي أول", "in_room");
    const visits = await readStore<{ id: string; patient_id: string; visit_date: string; position: number }>(a.page, "visits");
    const third = visits.filter((visit) => visit.visit_date === todayInCairo()).sort((x, y) => y.position - x.position)[0];
    // B has the whole queue, the room included, by pull.
    await eventually([a, b], async () => rowFor(b.page, "مريض تجريبي أول").getAttribute("data-visit-status"), "in_room");

    const token = await linkFor(third.id);
    const address = `http://127.0.0.1:${API_PORT}/r/${token}`;
    await page.goto(address);
    await expect(page.locator(".ahead b")).toHaveText("2");
    await expect(page.locator("body")).not.toContainText("مريض تجريبي");

    // On B, the doctor finishes the first patient and calls the second in.
    await advance(b.page, "مريض تجريبي أول", "completed");
    await advance(b.page, "مريض تجريبي تاني", "in_room");
    const called = Date.now();
    await expect
      .poll(async () => {
        await page.goto(address);
        return page.locator("body").innerText();
      }, { timeout: 30_000, intervals: [2_000] })
      .toContain("إنت اللي بعده");
    expect(Date.now() - called).toBeLessThan(30_000);
    await page.screenshot({ path: `${shotDirectory("e2e/admin-shots")}/turn-live-next.png` });
    expect(a.errors).toEqual([]);
    expect(b.errors).toEqual([]);
  } finally {
    await page.context().close();
    await a.context.close();
    await b.context.close();
    await stopApi();
    await removeLiveOrgs([org.orgId]);
  }
});
