import { expect, test, type Locator, type Page } from "@playwright/test";
import { reviewStrings as R } from "../src/visitReview/reviewModel";
import { visitWorkspaceStrings as V } from "../src/screens/visit/strings";
import { shotDirectory } from "./browserArtifacts";
import { closeSheet, karimInRoom, openVisitSheet, putRows, readStore, reloadAs, S, OWNER_NAME, OWNER_PIN, syncSettled } from "./support";

// The visit review (AI.md; screens 23 and 30) on the demo clinic: no server
// is reached — the demo transport plays the canned answer ("مثال جاهز"), or
// one of screen 30's states named in sessionStorage. كريم agreed to the
// review (db/demoPhaseTwo.ts). The API's own rules are
// api/tests/Feature/Reviews/VisitReviewsTest.php's.

const OWNER = { name: OWNER_NAME, pin: OWNER_PIN };

const panelOf = (scope: Locator | Page) => scope.locator("[data-review-panel]");

/** كريم in the room, his visit open, with the demo playing `scenario`. */
async function openKarim(page: Page, scenario: string | null = null): Promise<Locator> {
  if (scenario) {
    await page.addInitScript((name) => sessionStorage.setItem("clintra.demoReview", name), scenario);
  }
  await karimInRoom(page);
  return openVisitSheet(page);
}

async function writeForm(sheet: Locator, complaint: string, diagnosis: string): Promise<void> {
  const complaintField = sheet.getByPlaceholder(S.visitFormComplaintPlaceholder);
  await complaintField.fill(complaint);
  await complaintField.blur();
  const diagnosisField = sheet.getByPlaceholder(S.visitFormDiagnosisPlaceholder);
  await diagnosisField.fill(diagnosis);
  await diagnosisField.blur();
}

/** The panel in light and dark, as screen 30 shows each state. */
async function shoot(page: Page, panel: Locator, state: string, project: string): Promise<void> {
  for (const colorScheme of ["light", "dark"] as const) {
    await page.emulateMedia({ colorScheme });
    await panel.screenshot({ path: `${shotDirectory("e2e/screenshots")}/s30-${state}-${project}-${colorScheme}.png`, animations: "disabled" });
  }
  await page.emulateMedia({ colorScheme: "light" });
}

test("the demo's review: waits for complaint and first impression, runs, answers, and adds a name to the diagnosis on the doctor's tap", async ({ page }, info) => {
  const sheet = await openKarim(page);
  const panel = panelOf(sheet);
  await expect(panel).toHaveAttribute("data-review-panel", "not_ready");
  await expect(panel.getByRole("button", { name: R.go })).toBeDisabled();
  await expect(panel).toContainText(R.notReady);
  await shoot(page, panel, "not-ready", info.project.name);

  await writeForm(sheet, "تعب وخمول، ووزنه زاد 6 كيلو في 3 شهور", "أنيميا");
  await expect(panel).toHaveAttribute("data-review-panel", "ready");
  await expect(panel).toContainText(R.remaining(412));
  await expect(panel).toContainText(R.demoTag);
  await shoot(page, panel, "ready", info.project.name);

  await panel.getByRole("button", { name: R.go }).click();
  await expect(panel).toHaveAttribute("data-review-panel", "result");
  await expect(panel).toContainText(R.noRedFlags);
  const first = panel.locator("[data-suggestion='0']");
  await expect(first).toContainText("قصور الغدة الدرقية");
  await expect(first).toContainText(R.rank.likely);
  await expect(panel).toContainText(R.disclaimer);
  await shoot(page, panel, "result", info.project.name);

  // Never into the visit by itself: the diagnosis changes only on the tap, appended to the doctor's own.
  await expect(sheet.getByPlaceholder(S.visitFormDiagnosisPlaceholder)).toHaveValue("أنيميا");
  await first.getByRole("button", { name: R.addToDiagnosis }).click();
  await expect(sheet.getByPlaceholder(S.visitFormDiagnosisPlaceholder)).toHaveValue("أنيميا، قصور الغدة الدرقية");
  await expect(first).toContainText(R.added);
  await panel.locator("[data-suggestion='1']").getByRole("button", { name: R.dismiss }).click();
  await expect(panel.locator("[data-suggestion='1']")).toContainText(R.dismissed);
  // Closing the visit is untouched by the panel.
  await expect(sheet.getByRole("button", { name: V.closeVisit })).toBeEnabled();
});

// Screen 30's answers, each in light and dark.
for (const state of [
  { scenario: "red_flag", expected: "result", text: `${R.mustExclude}: متلازمة شريانية حادة`, name: "red-flag" },
  { scenario: "thin", expected: "result", text: R.thin, name: "thin" },
  { scenario: "changed", expected: "result", text: R.changed, name: "changed" },
  { scenario: "failed", expected: "failed", text: R.failed, name: "failed" },
] as const) {
  test(`the review's ${state.name} state`, async ({ page }, info) => {
    const sheet = await openKarim(page, state.scenario);
    const panel = panelOf(sheet);
    await writeForm(sheet, "ألم في الصدر واصل للدراع الشمال مع عرق", "شد عضلي");
    await panel.getByRole("button", { name: R.go }).click();
    await expect(panel).toHaveAttribute("data-review-panel", state.expected);
    await expect(panel).toContainText(state.text);
    await shoot(page, panel, state.name, info.project.name);
  });
}

// Every failure leaves the visit working: the form, and closing it.
for (const [scenario, expected] of [["offline", "offline"], ["unavailable", "offline"], ["cap", "cap"]] as const) {
  test(`the review's ${scenario} state leaves the visit as usual`, async ({ page }, info) => {
    const sheet = await openKarim(page, scenario);
    const panel = panelOf(sheet);
    await writeForm(sheet, "صداع من يومين", "صداع توتري");
    await expect(panel).toHaveAttribute("data-review-panel", expected);
    await expect(panel).toContainText(scenario === "cap" ? R.cap(await pageNextMonth(page)) : R.offline);
    await expect(sheet.getByRole("button", { name: V.closeVisit })).toBeEnabled();
    await shoot(page, panel, scenario, info.project.name);
  });
}

test("a running review can be cancelled, and gives up after 90 s", async ({ page }, info) => {
  const sheet = await openKarim(page, "slow");
  const panel = panelOf(sheet);
  await writeForm(sheet, "كحة من أسبوع", "نزلة برد");
  await panel.getByRole("button", { name: R.go }).click();
  await expect(panel).toHaveAttribute("data-review-panel", "running");
  await expect(panel).toContainText(R.running);
  await shoot(page, panel, "running", info.project.name);
  await panel.getByRole("button", { name: R.cancel }).click();
  await expect(panel).toHaveAttribute("data-review-panel", "ready");

  await panel.getByRole("button", { name: R.go }).click();
  await expect(panel).toHaveAttribute("data-review-panel", "running");
  await page.clock.fastForward(91_000);
  await expect(panel).toHaveAttribute("data-review-panel", "timed_out");
  await expect(panel).toContainText(R.timedOut);
  await expect(panel.getByRole("button", { name: R.tryAgain })).toBeVisible();
});

test("a finished review is found again after leaving the visit and coming back", async ({ page }) => {
  const sheet = await openKarim(page);
  await writeForm(sheet, "تعب وخمول", "أنيميا");
  await panelOf(sheet).getByRole("button", { name: R.go }).click();
  await expect(panelOf(sheet)).toHaveAttribute("data-review-panel", "result");
  await closeSheet(sheet);
  const again = await openVisitSheet(page);
  await expect(panelOf(again)).toHaveAttribute("data-review-panel", "result");
  await expect(panelOf(again).locator("[data-suggestion='0']")).toContainText("قصور الغدة الدرقية");
});

test("polls that go unanswered (the connection dropped) still end after 90 s with another try", async ({ page }) => {
  const sheet = await openKarim(page, "poll_offline");
  const panel = panelOf(sheet);
  await writeForm(sheet, "كحة من أسبوع", "نزلة برد");
  await panel.getByRole("button", { name: R.go }).click();
  await expect(panel).toHaveAttribute("data-review-panel", "running");
  await page.clock.fastForward(91_000);
  await expect(panel).toHaveAttribute("data-review-panel", "timed_out");
  await expect(panel.getByRole("button", { name: R.tryAgain })).toBeVisible();
  await expect(sheet.getByRole("button", { name: V.closeVisit })).toBeEnabled();
});

test("a suggestion added while the diagnosis is still being typed keeps what was typed", async ({ page }) => {
  const sheet = await openKarim(page);
  await writeForm(sheet, "تعب وخمول", "أنيميا");
  const panel = panelOf(sheet);
  await panel.getByRole("button", { name: R.go }).click();
  await expect(panel).toHaveAttribute("data-review-panel", "result");
  const diagnosis = sheet.getByPlaceholder(S.visitFormDiagnosisPlaceholder);
  await diagnosis.fill("أنيميا وضعف عام");
  await panel.locator("[data-suggestion='0']").getByRole("button", { name: R.addToDiagnosis }).click();
  await expect(diagnosis).toHaveValue("أنيميا وضعف عام، قصور الغدة الدرقية");
});

test("consent is asked once per patient; a refusal is shown and can be changed", async ({ page }, info) => {
  // The scenario lets the demo show the panel for a patient without a recorded answer.
  await page.addInitScript(() => sessionStorage.setItem("clintra.demoReview", "consent"));
  await karimInRoom(page);
  await syncSettled(page);
  const patients = await readStore<{ id: string; full_name: string }>(page, "patients");
  const karim = patients.find((patient) => patient.full_name === "كريم فتحي")!;
  const profiles = await readStore<Record<string, unknown> & { patient_id: string }>(page, "patient_clinical_profiles");
  const profile = profiles.find((row) => row.patient_id === karim.id)!;
  await putRows(page, [{ store: "patient_clinical_profiles", value: { ...profile, review_consent: null, review_consent_by: null, review_consent_at: null } }]);
  await reloadAs(page, OWNER);
  const sheet = await openVisitSheet(page);
  const panel = panelOf(sheet);
  await writeForm(sheet, "تعب وخمول", "أنيميا");
  await expect(panel).toHaveAttribute("data-review-panel", "consent");
  await expect(panel).toContainText(R.consentAsk);
  await shoot(page, panel, "consent", info.project.name);

  await panel.getByRole("button", { name: R.consentNo }).click();
  await expect(panel).toHaveAttribute("data-review-panel", "consent_refused");
  await expect(panel).toContainText(R.consentRefused);
  await shoot(page, panel, "consent-refused", info.project.name);
  // Recorded on the profile, like the rest of it: queued for sync.
  await expect.poll(async () => (await readStore<{ patient_id: string; review_consent: string | null }>(page, "patient_clinical_profiles"))
    .find((row) => row.patient_id === karim.id)?.review_consent).toBe("no");

  await panel.getByRole("button", { name: R.changeMind }).click();
  await expect(panel).toHaveAttribute("data-review-panel", "result");
});

test("silent mode: the answer waits for the visit to be closed, then the doctor judges it", async ({ page }, info) => {
  const sheet = await openKarim(page, "silent");
  const panel = panelOf(sheet);
  await writeForm(sheet, "تعب وخمول", "أنيميا");
  await panel.getByRole("button", { name: R.go }).click();
  await expect(panel).toHaveAttribute("data-review-panel", "silent_waiting");
  await expect(panel).toContainText(R.silentWaiting);
  await shoot(page, panel, "silent-waiting", info.project.name);

  await sheet.getByRole("button", { name: V.closeVisit }).click();
  await expect(sheet.getByRole("button", { name: V.closeVisit })).toHaveCount(0);
  const closed = panelOf(sheet);
  await expect(closed).toHaveAttribute("data-review-panel", "silent_done");
  await expect(closed).toContainText("قصور الغدة الدرقية");
  await closed.getByRole("button", { name: R.judgements.useful }).click();
  await expect(closed.getByRole("button", { name: R.judgements.useful })).toHaveAttribute("aria-pressed", "true");
  await shoot(page, closed, "silent-done", info.project.name);
});

/** The first of next month in Cairo by the page's own clock (karimInRoom pins it). */
function pageNextMonth(page: Page): Promise<string> {
  return page.evaluate(() => {
    const [year, month] = new Intl.DateTimeFormat("en-CA", { timeZone: "Africa/Cairo", year: "numeric", month: "2-digit" })
      .format(new Date()).split("-").map(Number);
    return month === 12 ? `${year + 1}-01-01` : `${year}-${String(month + 1).padStart(2, "0")}-01`;
  });
}
