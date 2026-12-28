import { expect, type Locator, type Page } from "@playwright/test";
import type { DashboardData } from "../src/screens/reports/dashboardModel";
import { weeklyStrings as W } from "../src/screens/reports/strings";
import { buildWeeklyReport, type Delta, type WeekRange } from "../src/screens/reports/weeklyReportModel";
import { readStore } from "./support";

/** The weekly report's card (screen 21). */
export const weeklyCard = (page: Page) => page.getByRole("region", { name: W.title, exact: true });

/** The rows the report reads, straight from the device's store, and the practitioners by name. */
export async function deviceData(page: Page): Promise<{ data: DashboardData; orgId: string; practitionerIds: Map<string, string> }> {
  const [visits, patients, invoices, invoiceItems, payments, practitioners, services] = await Promise.all(
    ["visits", "patients", "invoices", "invoice_items", "payments", "practitioners", "services"].map((store) => readStore<never>(page, store)),
  );
  const data = { visits, patients, invoices, invoiceItems, payments, practitioners, services } as unknown as DashboardData;
  const named = data.practitioners as { id: string; full_name: string; org_id: string }[];
  return { data, orgId: named[0].org_id, practitionerIds: new Map(named.map((doctor) => [doctor.full_name, doctor.id])) };
}

/** A difference as the page reads it, its direction said in words for a screen reader too. */
function shownDelta(delta: Delta | null): string {
  if (!delta) {
    return W.noValue;
  }
  return delta.tone === "flat" ? delta.text : `${delta.text}، ${delta.tone === "good" ? W.srGood : W.srBad}`;
}

/**
 * Every row of the report, cell by cell and exactly, against the model run
 * on the device's own rows: the table above 600px, the stacked list below.
 * Returns the report so a caller can check more.
 */
export async function expectWeeklyRows(scope: Locator, data: DashboardData, orgId: string, week: WeekRange, practitionerId: string | null) {
  const report = buildWeeklyReport(data, orgId, week, practitionerId);
  const page = scope.page();
  const wide = page.viewportSize()!.width > 600;
  for (const row of report.rows) {
    const current = row.currentNote ? `${row.current} ${row.currentNote}` : row.current;
    if (wide) {
      const cells = scope.locator("tbody tr").filter({ has: page.getByRole("rowheader", { name: row.label, exact: true }) }).locator("td");
      await expect(cells.nth(0)).toHaveText(current);
      await expect(cells.nth(1)).toHaveText(row.previous);
      await expect(cells.nth(2)).toHaveText(shownDelta(row.delta));
    } else {
      const entry = scope.locator("dl > div").filter({ has: page.getByText(row.label, { exact: true }) });
      await expect(entry.locator("dd")).toHaveText(`${current} · ${W.colPrevious} ${row.previous} · ${shownDelta(row.delta)}`);
    }
  }
  for (const bar of report.bars) {
    await expect(scope.getByRole("listitem").filter({ has: page.getByText(bar.label, { exact: true }) })).toHaveCount(1);
  }
  return report;
}
