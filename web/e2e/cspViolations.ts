import { existsSync, readFileSync, rmSync } from "node:fs";
import { fileURLToPath } from "node:url";

/** vite.config.ts's CSP_VIOLATION_LOG: the reports `vite preview` received. */
const LOG = fileURLToPath(new URL("../node_modules/.tmp/csp-violations.log", import.meta.url));

/** csp.spec.ts breaks the policy on purpose on pages carrying this marker. */
export const CSP_PROBE_MARKER = "csp-probe";

/**
 * Playwright's global setup: starts the run with no recorded violations and
 * returns the teardown, which fails the run when the app broke its own
 * Content-Security-Policy anywhere (src/contentSecurityPolicy.ts).
 */
export default function cspViolations(): () => void {
  rmSync(LOG, { force: true });
  return () => {
    const reports = existsSync(LOG)
      ? readFileSync(LOG, "utf8")
          .split("\n")
          .filter((line) => line.trim() !== "" && !line.includes(CSP_PROBE_MARKER))
      : [];
    if (reports.length > 0) {
      throw new Error(`The app broke its Content-Security-Policy ${reports.length} time(s):\n${reports.join("\n")}`);
    }
  };
}
