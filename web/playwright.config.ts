import { defineConfig, devices } from "@playwright/test";
import { browserArtifacts } from "./e2e/browserArtifacts";

const artifacts = browserArtifacts("web");

// The preview server (vite preview) serves the built app from dist/. It runs
// on a dedicated, fixed port so the baseURL and webServer agree, and so a
// developer can leave one running between runs (reuseExistingServer locally).
const PORT = Number(process.env.CLINTRA_E2E_PORT ?? 4173);
const BASE_URL = `http://localhost:${PORT}`;

/**
 * End-to-end layer for the day screen and its sheets. Every spec drives the
 * real app in a real browser — the gap unit tests and code traces cannot
 * close, which is where this project's browser-only bugs have hidden before.
 *
 * Two projects run every interaction spec on both the desktop width and an
 * iPhone-14-class width (the closest stock profile to the clinic tablet
 * target); both use Chromium, since the app ships a single engine and these
 * are layout/interaction checks, not cross-browser-engine checks.
 *
 * The opt-in screenshot capture (screenshots.spec.ts, tagged @screenshot) is
 * excluded from the default run via --grep-invert in the test:e2e script, so
 * CI never runs it — see web/package.json and .github/workflows/ci.yml.
 *
 * The prototype comparison (compare.spec.ts) is ignored here outright and
 * runs only under its own config, playwright.compare.config.ts
 * (pnpm test:compare).
 */
export const COMPARE_SPEC = /compare\.spec\.ts/;

export default defineConfig({
  testDir: "./e2e",
  testIgnore: COMPARE_SPEC,
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  // The one CI retry stays for diagnosis (the second attempt's trace shows
  // whether a failure reproduces), but a test that fails and then passes is
  // still a failure: failOnFlakyTests turns a flaky result into a red run.
  retries: process.env.CI ? 1 : 0,
  failOnFlakyTests: !!process.env.CI,
  // A few flows (the overbook path fills the whole day booking-by-booking) are
  // deliberately heavy; capping workers keeps many parallel Chromium instances
  // from starving each other's CPU and turning that work into spurious
  // timeouts, and the raised ceilings give those flows room on a loaded runner.
  workers: process.env.CI ? 2 : 3,
  timeout: 60_000,
  expect: { timeout: 10_000 },
  // "list" is the normal human-readable console output; retrySummaryReporter
  // adds nothing on an ordinary all-first-try-green run, and exactly one
  // visible marker when a retry masked a first-attempt failure — see its
  // own doc comment.
  outputDir: artifacts.outputDir,
  reporter: [["list"], ["./e2e/retrySummaryReporter.ts"], artifacts.reporter],
  // The preview server sends the production Content-Security-Policy and logs
  // every violation a browser reports; the teardown fails a run that had any.
  globalSetup: "./e2e/cspViolations.ts",
  use: {
    baseURL: BASE_URL,
    // Interaction tests keep a screenshot and a trace only when something
    // actually fails, so a green run leaves no artefacts behind.
    screenshot: "only-on-failure",
    trace: "retain-on-failure",
  },
  projects: [
    {
      name: "desktop",
      use: { ...devices["Desktop Chrome"], viewport: { width: 1280, height: 800 } },
    },
    {
      name: "mobile",
      // iPhone 14 is 390×844 at dpr 3 — matched explicitly rather than via a
      // named device so the viewport stays the documented layout target even
      // if Playwright's bundled descriptor changes.
      use: { ...devices["Desktop Chrome"], viewport: { width: 390, height: 844 }, isMobile: false },
      // hardening.spec.ts measures wall-clock time against the
      // specification's own numeric limits. Running it a second time here
      // would not exercise a different code path (same Chromium engine, same
      // app) — it would only double CPU contention between parallel workers,
      // which is exactly what skews a timing measurement. It runs once, on
      // "desktop", below.
      // A project's testIgnore replaces the top-level one, so it repeats it.
      testIgnore: [/hardening\.spec\.ts/, COMPARE_SPEC],
    },
  ],
  webServer: {
    // Serves the already-built dist/. The test:e2e script runs `pnpm build:e2e`
    // before invoking Playwright, so dist/ is always fresh for a local run;
    // CI builds in its own step before this server starts.
    command: `pnpm exec vite preview --port ${PORT} --strictPort`,
    url: BASE_URL,
    reuseExistingServer: !process.env.CI,
    timeout: 120_000,
  },
});
