import { expect, test, type Page } from "@playwright/test";
import { messagesStrings as MSG } from "../src/screens/messages/strings";
import { morningStrings as M } from "../src/screens/doctor/strings";
import { shotDirectory } from "./browserArtifacts";
import { cairoInstant, todayInCairo } from "../src/domain/time";
import { bookFirstOpenSlot, gotoRealDay, openDoctorDay, openMessagesPage, OWNER_NAME, OWNER_PIN, PATIENTS, putRows, readStore, reloadAs, rowFor, S, selectPractitioner, sidebar, SIDEBAR, SLOTS_DR, syncSettled } from "./support";

// The confirmation link's answers and the automatic messages on the device
// (SPEC, P9): rows the server writes and devices only pull, put straight
// into the store as a pull would, then read after a reload (support.ts's
// direct-write rules). The link page itself and the queue are the API's
// tests (tests/Feature/Links, tests/Feature/Messages).

const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };

type StoredVisit = { id: string; org_id: string; location_id: string; patient_id: string; status: string; visit_date: string };

/** كريم booked into the slots doctor's first open slot today (as karimInRoom does, before arrival): his visit. */
async function bookedVisit(page: Page): Promise<{ visit: StoredVisit; name: string }> {
  const day = todayInCairo();
  await page.clock.install({ time: new Date(cairoInstant(day, "08:30")) });
  await gotoRealDay(page, OWNER);
  await selectPractitioner(page, SLOTS_DR);
  await bookFirstOpenSlot(page, PATIENTS.karim, "كشف عام");
  await syncSettled(page);
  const visits = await readStore<StoredVisit>(page, "visits");
  const patients = await readStore<{ id: string; full_name: string }>(page, "patients");
  const karim = patients.find((patient) => patient.full_name === PATIENTS.karim)!;
  const visit = visits.find((row) => row.patient_id === karim.id && row.visit_date === day && row.status === "booked")!;
  return { visit, name: PATIENTS.karim };
}

/**
 * A minute after the booking, by the page's pinned clock (08:30): the real clock may be earlier in the day, and an
 * answer older than the booking belongs to an earlier booking of the slot and is left out.
 */
function answeredAt(): string {
  return new Date(Date.parse(cairoInstant(todayInCairo(), "08:31"))).toISOString();
}

test("a patient who asked from the link to move shows on the day row and in the morning summary; the button opens the move sheet", async ({ page }, info) => {
  const { visit, name } = await bookedVisit(page);
  await putRows(page, [{ store: "visit_responses", value: { id: crypto.randomUUID(), org_id: visit.org_id, visit_id: visit.id, link_id: null,
    response: "postpone", created_at: answeredAt(), rev: 1 } }]);
  await reloadAs(page, OWNER);

  // The morning summary is the doctor's screen's first card.
  await openDoctorDay(page);
  await expect(page.getByRole("listitem").filter({ hasText: M.postponeRequests })).toContainText("1");
  await sidebar(page).getByRole("button", { name: SIDEBAR.navDay, exact: true }).click();
  await selectPractitioner(page, SLOTS_DR);
  const row = rowFor(page, name);
  const button = row.getByRole("button", { name: S.responsePostponeBadge, exact: true });
  await expect(button).toBeVisible();
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme });
    await row.screenshot({ path: `${shotDirectory("e2e/screenshots")}/p9-day-row-postpone-${info.project.name}-${colorScheme}.png` });
  }
  await page.emulateMedia({ colorScheme: "light" });
  await button.click();
  await expect(page.getByRole("dialog").getByText(S.moveSheetHeading)).toBeVisible();
});

test("an answer of هاجي is a quiet tag on the row", async ({ page }) => {
  const { visit, name } = await bookedVisit(page);
  await putRows(page, [{ store: "visit_responses", value: { id: crypto.randomUUID(), org_id: visit.org_id, visit_id: visit.id, link_id: null,
    response: "coming", created_at: answeredAt(), rev: 1 } }]);
  await reloadAs(page, OWNER);
  await expect(rowFor(page, name)).toContainText(S.responseComingBadge);
  await expect(rowFor(page, name).getByRole("button", { name: S.responsePostponeBadge })).toHaveCount(0);
});

test("the messages page lists automatic messages as تلقائي with how far each got", async ({ page }, info) => {
  const { visit, name } = await bookedVisit(page);
  const now = new Date().toISOString();
  await putRows(page, [{ store: "auto_messages", value: { id: crypto.randomUUID(), org_id: visit.org_id, location_id: visit.location_id,
    visit_id: visit.id, patient_id: visit.patient_id, template_key: "appointment_reminder", visit_at: now, status: "delivered", reason: null,
    sent_at: now, created_at: now, updated_at: now, rev: 1 } }]);
  await reloadAs(page, OWNER);
  await openMessagesPage(page);
  const list = page.locator("[data-auto-messages]");
  await expect(list.getByRole("heading", { name: MSG.autoHeading })).toBeVisible();
  const item = list.getByRole("listitem").filter({ hasText: name });
  await expect(item).toContainText(MSG.autoTag);
  await expect(item).toContainText(MSG.autoStatus.delivered);
  await list.screenshot({ path: `${shotDirectory("e2e/screenshots")}/p9-auto-messages-${info.project.name}.png` });
});
