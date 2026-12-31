import { execFile } from "node:child_process";
import { promisify } from "node:util";
import { fileURLToPath } from "node:url";
import { expect, test, type Page } from "@playwright/test";
import { shotDirectory } from "../e2e/browserArtifacts";
import { readStore, rowFor } from "../e2e/support";
import { todayInCairo } from "../src/domain/time";
import { bookQueue, eventually, openDevice, queueToday, setUpClinic, walkIn } from "./liveSupport";
import { API_PORT, provisionOrg, removeLiveOrgs, startApi, stopApi } from "./liveServer";

const exec = promisify(execFile);

/** The row's one-tap advance, to `status` (a completed queue row reads its end time, not a status word). */
async function advance(page: Page, name: string, status: string): Promise<void> {
  const row = rowFor(page, name);
  await row.locator("button").filter({ hasText: name }).click();
  await expect(row).toHaveAttribute("data-visit-status", status);
}

/** The page at `address`, read again until `read` gives `expected`, within 30 seconds (it reloads itself every 30 to 60). */
async function pageSays(page: Page, address: string, read: () => Promise<string>, expected: string): Promise<void> {
  await expect
    .poll(async () => {
      await page.goto(address);
      return read();
    }, { timeout: 30_000, intervals: [2_000] })
    .toBe(expected);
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

// START-3's live run: an urgent case taken early while somebody at home watches the page, and somebody who never
// came. Queue: 1 here, 2 at home (never comes), 3 here, 4 at home (watching), 5 here (the urgent case).
test("an urgent case taken early passes nobody waiting at home, and a patient who never came is not counted", async ({ browser }) => {
  await removeLiveOrgs();
  await startApi();
  const org = await provisionOrg();
  const a = await openDevice(browser, org, "A");
  const b = await openDevice(browser, org, "B");
  const page = await (await browser.newContext()).newPage();
  const [first, never, third, watching, urgent] = ["مريض تجريبي أول", "مريض تجريبي مجاش", "مريض تجريبي تالت", "مريض تجريبي في البيت", "مريض تجريبي مستعجل"];
  try {
    await setUpClinic(a);
    await queueToday(a, org);
    await walkIn(a, first);
    await bookQueue(a, never);
    await walkIn(a, third);
    await bookQueue(a, watching);
    await walkIn(a, urgent);
    await advance(a.page, first, "in_room");
    const visits = await readStore<{ id: string; visit_date: string; position: number }>(a.page, "visits");
    const mine = visits.filter((visit) => visit.visit_date === todayInCairo()).sort((x, y) => x.position - y.position)[3];
    await eventually([a, b], async () => rowFor(b.page, urgent).getAttribute("data-visit-status"), "arrived");
    await eventually([a, b], async () => rowFor(b.page, first).getAttribute("data-visit-status"), "in_room");

    const address = `http://127.0.0.1:${API_PORT}/r/${await linkFor(mine.id)}`;
    await page.goto(address);
    // The room, the one at home before them, and the one waiting in the clinic.
    await expect(page.locator(".ahead b")).toHaveText("3");

    // On B, the doctor finishes the first and takes the urgent case while the third waits: a jump, not a turn passed.
    await advance(b.page, first, "completed");
    await advance(b.page, urgent, "in_room");
    await pageSays(page, address, async () => (await page.locator(".ahead b").allTextContents()).join(""), "2");
    await expect(page.locator("body")).not.toContainText("دورك عدّى");

    // The urgent case is done and the third goes in: the one who never came is not ahead any more.
    await advance(b.page, urgent, "completed");
    await advance(b.page, third, "in_room");
    await pageSays(page, address, async () => (await page.locator("h1").allTextContents()).join(""), "إنت اللي بعده");
    await expect(page.locator("body")).not.toContainText("مريض تجريبي");
    await page.screenshot({ path: `${shotDirectory("e2e/admin-shots")}/turn-live-never-came.png` });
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
