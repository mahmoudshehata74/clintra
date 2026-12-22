import { expect, test } from "@playwright/test";
import { contentSecurityPolicy } from "../src/contentSecurityPolicy";
import { CSP_PROBE_MARKER } from "./cspViolations";
import { gotoSeededDay } from "./support";

// The preview server sends the production policy (src/contentSecurityPolicy.ts)
// to every spec; cspViolations.ts fails the run on any violation the app
// itself causes. These checks break the policy on purpose, on a page whose
// address carries CSP_PROBE_MARKER so the teardown leaves their reports out.

test("the app is served with its Content-Security-Policy and runs under it", async ({ page }) => {
  const response = await page.goto("/");
  expect(response?.headers()["content-security-policy"]).toBe(
    contentSecurityPolicy({ apiOrigin: null, reportUri: "/__csp-report" }),
  );
  await gotoSeededDay(page);
  await expect(page.getByRole("navigation").first()).toBeVisible();
});

test("a script or style injected into the page does not run", async ({ page }) => {
  await page.goto(`/?${CSP_PROBE_MARKER}=1`);
  const result = await page.evaluate(async () => {
    const violations: string[] = [];
    document.addEventListener("securitypolicyviolation", (event) => violations.push(event.effectiveDirective));
    const script = document.createElement("script");
    script.textContent = "window.__injected = true;";
    document.head.append(script);
    const style = document.createElement("style");
    style.textContent = "html { outline: 7px solid red; }";
    document.head.append(style);
    const handler = document.createElement("div");
    handler.setAttribute("onclick", "window.__clicked = true;");
    document.body.append(handler);
    handler.click();
    await new Promise((resolve) => setTimeout(resolve, 100));
    return {
      injected: "__injected" in window,
      clicked: "__clicked" in window,
      outline: getComputedStyle(document.documentElement).outlineStyle,
      violations: [...new Set(violations)].sort(),
    };
  });
  expect(result).toEqual({
    injected: false,
    clicked: false,
    outline: "none",
    violations: ["script-src-attr", "script-src-elem", "style-src-elem"],
  });
});
