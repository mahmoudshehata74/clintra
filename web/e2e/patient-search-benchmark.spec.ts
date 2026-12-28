import { randomUUID } from "node:crypto";
import { writeFileSync } from "node:fs";
import { expect, test, type Page } from "@playwright/test";
import type { Organization, Visit } from "../src/db/types";
import { gotoSeededDay, openBookingSheet, OWNER_NAME, OWNER_PIN, PATIENTS, reloadAs, rowFor, S, selectPractitioner, SLOTS_DR, syncSettled } from "./support";

/**
 * Manual benchmark, not part of any run: SEARCH_BENCHMARK=1 (and optionally
 * BENCH_CHROMIUM=<chrome.exe> to drive another Chromium build) runs it on the
 * desktop project. It times the booking sheet's patient search (typing to the
 * first visible result, the 120 ms debounce included) 15 times among 5,000
 * patients, without and with 200 attachments and then 20,000 completed visits (the attachments stay), each sample
 * cold (see measure); without and with the attachments it also times opening the day inside the page (see
 * measureDayOpen). It splits the in-page cost into the IndexedDB reads and the name normalisation. Results go to
 * the console and to BENCH_OUT (JSON) when set. BENCH_BASELINE=1 runs only the parts a checkout of main has (no
 * attachments table): docs/hardening.md's baseline is this file copied into such a checkout and run that way.
 */
test.skip(!process.env.SEARCH_BENCHMARK, "manual benchmark (SEARCH_BENCHMARK=1)");
if (process.env.BENCH_CHROMIUM) test.use({ launchOptions: { executablePath: process.env.BENCH_CHROMIUM } });

const SAMPLES = 15;
const TARGET = "زهراء اختبار الخمسة آلاف";

async function putRows(page: Page, storeName: string, rows: readonly unknown[]): Promise<void> {
  await page.evaluate(
    async ({ name, items }) => {
      const req = indexedDB.open("clintra");
      const database: IDBDatabase = await new Promise((resolve, reject) => {
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
      });
      try {
        await new Promise<void>((resolve, reject) => {
          const tx = database.transaction(name, "readwrite");
          for (const item of items) tx.objectStore(name).put(item);
          tx.oncomplete = () => resolve();
          tx.onerror = () => reject(tx.error);
        });
      } finally {
        database.close();
      }
    },
    { name: storeName, items: rows },
  );
}

async function readStore<T>(page: Page, storeName: string): Promise<T[]> {
  return page.evaluate(async (name) => {
    const req = indexedDB.open("clintra");
    const database: IDBDatabase = await new Promise((resolve, reject) => {
      req.onsuccess = () => resolve(req.result);
      req.onerror = () => reject(req.error);
    });
    try {
      return await new Promise<T[]>((resolve, reject) => {
        const getAll = database.transaction(name, "readonly").objectStore(name).getAll();
        getAll.onsuccess = () => resolve(getAll.result as T[]);
        getAll.onerror = () => reject(getAll.error);
      });
    } finally {
      database.close();
    }
  }, storeName);
}

/** Medians of raw reads and of normalising every name, in the page (no React, no debounce). */
async function breakdown(page: Page): Promise<Record<string, number>> {
  return page.evaluate(async () => {
    const req = indexedDB.open("clintra");
    const database: IDBDatabase = await new Promise((resolve, reject) => {
      req.onsuccess = () => resolve(req.result);
      req.onerror = () => reject(req.error);
    });
    const getAll = (name: string) => new Promise<unknown[]>((resolve, reject) => {
      const request = database.transaction(name, "readonly").objectStore(name).getAll();
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
    // Same steps as domain/arabicText.ts normalizeArabicText.
    const fold: Record<string, string> = { "ى": "ي", "ة": "ه", "أ": "ا", "إ": "ا", "آ": "ا", "ٱ": "ا", "ؤ": "و", "ئ": "ي" };
    const normalize = (input: string) => input.replace(/[ؐ-ًؚ-ٰٟۖ-ۭ]/g, "")
      .replace(/[ىةأإآٱؤئ]/g, (c) => fold[c]).replace(/[٠-٩]/g, (d) => String(d.codePointAt(0)! - 0x0660))
      .replace(/\s+/g, " ").trim().toLowerCase();
    const median = (values: number[]) => values.sort((a, b) => a - b)[Math.floor(values.length / 2)];
    const patients: number[] = [], visits: number[] = [], names: number[] = [];
    let rows: Array<{ full_name: string }>;
    for (let i = 0; i < 9; i++) {
      let start = performance.now();
      rows = (await getAll("patients")) as Array<{ full_name: string }>;
      patients.push(performance.now() - start);
      start = performance.now();
      await getAll("visits");
      visits.push(performance.now() - start);
      start = performance.now();
      let hits = 0;
      for (const row of rows) if (normalize(row.full_name).includes("زهراء")) hits++;
      names.push(performance.now() - start);
      if (hits < 0) throw new Error("unreachable");
    }
    database.close();
    return { patientsGetAllMs: median(patients), visitsGetAllMs: median(visits), normalizeNamesMs: median(names) };
  });
}

/**
 * Opening the day, timed inside the page so neither the test driver nor its polling counts: from the reload's
 * navigation start to the first render of the day row holding Mona (the day renders under the lock screen,
 * App.tsx), read from performance.now() by an observer the init script installs on every navigation.
 */
async function installDayOpenProbe(page: Page): Promise<void> {
  await page.addInitScript((name: string) => {
    const probe = window as unknown as { __benchDayRowAt?: number };
    const observer = new MutationObserver((records) => {
      for (const record of records) {
        for (const node of record.addedNodes) {
          if (node instanceof Element && node.textContent?.includes(name)) {
            probe.__benchDayRowAt = performance.now();
            observer.disconnect();
            return;
          }
        }
      }
    });
    observer.observe(document, { childList: true, subtree: true });
  }, PATIENTS.mona);
}

async function measureDayOpen(page: Page): Promise<number[]> {
  const samples: number[] = [];
  for (let i = 0; i < SAMPLES; i++) {
    await reloadAs(page, { name: OWNER_NAME, pin: OWNER_PIN });
    await expect(rowFor(page, PATIENTS.mona)).toBeVisible();
    const at = await page.evaluate(() => (window as unknown as { __benchDayRowAt?: number }).__benchDayRowAt);
    if (at === undefined) throw new Error("the day row was never rendered");
    samples.push(Math.round(at));
  }
  return samples;
}

/**
 * Each sample is a cold search: a reload (signing in again past the lock) empties Dexie's query cache, as
 * any write or sync pull does in use, so the search reads the tables from IndexedDB again.
 */
async function measure(page: Page): Promise<number[]> {
  const samples: number[] = [];
  for (let i = 0; i < SAMPLES; i++) {
    await reloadAs(page, { name: OWNER_NAME, pin: OWNER_PIN });
    await openBookingSheet(page);
    const dialog = page.getByRole("dialog");
    const input = dialog.getByPlaceholder(S.bookingSearchPlaceholder);
    const start = Date.now();
    await input.fill(TARGET);
    await expect(dialog.getByText(TARGET, { exact: true })).toBeVisible();
    samples.push(Date.now() - start);
  }
  return samples;
}

test("patient search benchmark, 5,000 patients", async ({ page, browser }) => {
  test.setTimeout(600_000);
  await gotoSeededDay(page);
  await selectPractitioner(page, SLOTS_DR);
  await expect(rowFor(page, PATIENTS.mona)).toContainText(S.statusBooked);
  // Raw IndexedDB writes after the first pull settles (a pull would revert them), then a reload past the lock.
  await syncSettled(page);
  const [organization] = await readStore<Organization>(page, "organizations");
  const now = new Date().toISOString();
  const patients = Array.from({ length: 4995 }, (_, index) => ({
    id: randomUUID(), org_id: organization.id, full_name: index === 4994 ? TARGET : `مريض اختبار رقم ${index + 1}`,
    phone: null, gender: null, birth_year: null, note: null, created_at: now,
  }));
  await putRows(page, "patients", patients);
  expect((await readStore(page, "patients")).length).toBe(5000);
  const median = (values: number[]) => [...values].sort((a, b) => a - b)[Math.floor(values.length / 2)];
  const result: Record<string, unknown> = { chromium: browser.version() };

  await installDayOpenProbe(page);
  const few = await measure(page);
  const dayOpenFew = await measureDayOpen(page);
  result.fewVisits = { medianMs: median(few), samples: few, dayOpenMedianMs: median(dayOpenFew), dayOpenSamples: dayOpenFew,
    ...(await breakdown(page)) };

  if (!process.env.BENCH_BASELINE) {

  // Phases 2 and 4 (docs/hardening.md): 200 attachments' metadata must not slow the search or opening the day.
  const [location] = await readStore<{ id: string }>(page, "locations");
  const [owner] = await readStore<{ id: string }>(page, "memberships");
  await putRows(page, "attachments", Array.from({ length: 200 }, (_, index) => ({
    id: randomUUID(), org_id: organization.id, location_id: location.id, patient_id: patients[index].id, visit_id: null, kind: "lab",
    title: `تحليل ${index + 1}`, taken_on: "2026-12-01", mime: "image/jpeg", size_bytes: 1000, sha256: "a".repeat(64), width: 100, height: 100,
    has_thumb: false, created_by: owner.id, created_at: now, removed_at: null, removed_by: null, rev: 1,
  })));
  const withAttachments = await measure(page);
  const dayOpen = await measureDayOpen(page);
  result.withAttachments = { searchMedianMs: median(withAttachments), searchSamples: withAttachments,
    dayOpenMedianMs: median(dayOpen), dayOpenSamples: dayOpen };
  }

  const [template] = await readStore<Visit>(page, "visits");
  const visits = Array.from({ length: 20_000 }, (_, index) => ({
    ...template, id: randomUUID(), patient_id: patients[index % patients.length].id, practitioner_id: randomUUID(),
    status: "completed", visit_date: `2026-${String((index % 12) + 1).padStart(2, "0")}-${String((index % 28) + 1).padStart(2, "0")}`,
  }));
  await putRows(page, "visits", visits);
  const many = await measure(page);
  result.manyVisits = { medianMs: median(many), samples: many, ...(await breakdown(page)) };

  console.log(`[search-benchmark] ${JSON.stringify(result)}`);
  if (process.env.BENCH_OUT) writeFileSync(process.env.BENCH_OUT, JSON.stringify(result, null, 2));
});
