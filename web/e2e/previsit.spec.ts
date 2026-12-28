import { expect, test, type Page } from "@playwright/test";
import { addDaysToClinicDay, cairoInstant, todayInCairo } from "../src/domain/time";
import { previsitStrings as P } from "../src/domain/previsitSummary";
import { doctorDayStrings as D } from "../src/screens/doctor/strings";
import { attachmentStrings as A, patientProfileStrings as PR } from "../src/screens/patient/strings";
import {
  advanceRowTo,
  ASSISTANT_NAME,
  bookFirstOpenSlot,
  gotoRealDay,
  DEV_SEED_PINS,
  karimInRoom,
  openProfileFromSearch,
  openVisitSheet,
  OWNER_NAME,
  OWNER_PIN,
  putRows,
  PATIENTS,
  readStore,
  reloadAs,
  S,
  selectPractitioner,
  sidebar,
  SIDEBAR,
  SLOTS_DR,
  syncSettled,
} from "./support";

// Screen 23's `.pre` and the profile timeline (docs/design-phase-2-4.md's
// P8): what changed since the last completed visit, in the visit (a first
// visit's empty summary is domain/previsitSummary.test.ts's); and the
// timeline's attachments, follow-ups and specialty form lines, with the
// front desk's reading rule.

const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };
const DESK = { name: ASSISTANT_NAME, pin: DEV_SEED_PINS.assistant };

type StoredVisit = Record<string, unknown> & { id: string; patient_id: string; visit_date: string; position: number };

/** An earlier completed visit of كريم with his weight, and a lab picture added after it, written to the store. */
async function karimsHistory(page: Page): Promise<void> {
  await syncSettled(page);
  const patients = await readStore<{ id: string; full_name: string }>(page, "patients");
  const karim = patients.find((patient) => patient.full_name === "كريم فتحي")!;
  const visits = await readStore<StoredVisit>(page, "visits");
  const today = visits.find((visit) => visit.patient_id === karim.id && visit.visit_date === todayInCairo())!;
  const definitions = await readStore<{ id: string; template_id: string; is_current: boolean; schema: { fields: { key: string }[] } }>(page, "form_definitions");
  const general = definitions.find((row) => row.schema.fields.some((field) => field.key === "complaint"))!;
  const day = addDaysToClinicDay(todayInCairo(), -40);
  const { unique_scheduled_at: _slot, ...base } = today;
  void _slot;
  const earlier = { ...base, id: crypto.randomUUID(), visit_date: day, position: 95, scheduled_at: null, status: "completed",
    arrived_at: cairoInstant(day, "10:00"), started_at: cairoInstant(day, "10:05"), ended_at: cairoInstant(day, "10:20") };
  await putRows(page, [
    { store: "visits", value: earlier },
    { store: "visit_form_data", value: { id: crypto.randomUUID(), visit_id: earlier.id, form_definition_id: general.id, rev: 1,
      data: { complaint: "", diagnosis: "", weight: 68 } } },
    { store: "attachments", value: {
      id: crypto.randomUUID(), org_id: today.org_id, location_id: today.location_id, patient_id: karim.id, visit_id: null, kind: "lab",
      title: "صورة تحليل", taken_on: addDaysToClinicDay(todayInCairo(), -2), mime: "image/jpeg", size_bytes: 10, sha256: "a".repeat(64),
      width: null, height: null, has_thumb: false, created_by: today.created_by, created_at: new Date().toISOString(), removed_at: null, removed_by: null, rev: 1,
    } },
  ]);
}

test("the visit says what changed since the last visit, from the record, and opens the new attachment", async ({ page }) => {
  await karimInRoom(page);
  await karimsHistory(page);
  await reloadAs(page, OWNER);
  // Offline: the summary reads this device's rows only.
  await page.context().setOffline(true);
  const workspace = await openVisitSheet(page);
  await workspace.getByLabel("الوزن", { exact: true }).fill("74");
  await workspace.getByLabel("الوزن", { exact: true }).blur();
  // Headed by the last completed visit's day (the seed's own visits of كريم may be later than the one written here).
  const summary = workspace.getByRole("region", { name: new RegExp(`^${P.headingPrefix} \\(\\d+ / \\d+\\)$`) });
  await expect(summary).toContainText(`${P.weightUp} 6 ${P.kilo}`);
  await expect(summary).toContainText("68 ← 74");
  await expect(summary).toContainText(`${P.newAttachment} صورة تحليل`);
  await page.context().setOffline(false);
  await summary.getByRole("button", { name: new RegExp(`^${P.openAttachment} صورة تحليل`) }).click();
  await expect(page.getByRole("region", { name: `${A.headingPrefix} كريم فتحي`, exact: true })).toBeVisible();
});

test("the doctor's day shows the next patient's summary in the brief", async ({ page }) => {
  const at = (time: "08:30" | "09:00") => new Date(cairoInstant(todayInCairo(), time));
  await page.clock.install({ time: at("08:30") });
  await gotoRealDay(page, OWNER);
  await selectPractitioner(page, SLOTS_DR);
  await bookFirstOpenSlot(page, PATIENTS.karim, "كشف عام");
  await page.clock.setSystemTime(at("09:00"));
  await advanceRowTo(page, PATIENTS.karim, S.statusArrived);
  await karimsHistory(page);
  await reloadAs(page, OWNER);
  await sidebar(page).getByRole("button", { name: SIDEBAR.navDoctor, exact: true }).click();
  const brief = page.getByRole("region", { name: D.briefNextHeading, exact: true });
  await expect(brief).toContainText(PATIENTS.karim);
  await expect(brief.getByRole("region", { name: new RegExp(`^${P.headingPrefix}`) })).toContainText(`${P.newAttachment} صورة تحليل`);
});

test("the timeline shows سلوى's attachments with their thumbnail to the doctor, and title, kind and date only to the front desk", async ({ page }) => {
  await karimInRoom(page);
  await openProfileFromSearch(page, "سلوى", "سلوى إبراهيم");
  const xray = page.locator("[data-kind=att]").filter({ hasText: `${PR.attachmentTitlePrefix} أشعة صدر` });
  await expect(xray).toBeVisible();
  // The thumbnail is decorative (alt=""): the row's own text names it, so it is found as an image element, not a role.
  await expect(xray.locator("img")).toBeVisible();
  // Her follow-up, overdue since the demo's day 20 back.
  await expect(page.locator("[data-kind=fu]").first()).toContainText(PR.followUpWasDue);

  await reloadAs(page, DESK);
  await openProfileFromSearch(page, "سلوى", "سلوى إبراهيم");
  const deskRow = page.locator("[data-kind=att]").filter({ hasText: `${PR.attachmentTitlePrefix} أشعة صدر` });
  await expect(deskRow).toContainText(A.kindXray);
  await expect(deskRow.locator("img")).toHaveCount(0);
});
