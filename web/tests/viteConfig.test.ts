// @vitest-environment node
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, beforeEach, expect, test, vi } from "vitest";
import { resolveConfig } from "vite";

const configFile = fileURLToPath(new URL("../vite.config.ts", import.meta.url));
let root: string;

beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), "clintra-vite-"));
  writeFileSync(join(root, ".env.local"), "VITE_API_BASE_URL=http://127.0.0.1:8000/api\n");
});

afterEach(() => {
  vi.unstubAllEnvs();
  rmSync(root, { recursive: true });
});

const apiBaseUrl = async (mode: string) =>
  (await resolveConfig({ configFile, root, mode }, "build", mode)).env.VITE_API_BASE_URL as string | undefined;

test("the e2e build never reads a developer's env files; an ordinary build still does", async () => {
  // Both configs resolve at once: each bundles vite.config.ts, which under the full parallel run took most of the
  // test's time when done one after the other.
  const [e2e, production] = await Promise.all([apiBaseUrl("e2e"), apiBaseUrl("production")]);
  expect(e2e).toBeUndefined();
  expect(production).toBe("http://127.0.0.1:8000/api");
});

test("every script and CI step that feeds the browser tests uses the e2e build", () => {
  const { scripts } = JSON.parse(readFileSync(new URL("../package.json", import.meta.url), "utf8")) as { scripts: Record<string, string> };
  expect(scripts["build:e2e"]).toContain("--mode e2e");
  for (const name of ["test:e2e", "test:e2e:screenshots", "test:compare"]) {
    expect(scripts[name]).toMatch(/^pnpm run build:e2e && /);
  }
  const ci = readFileSync(new URL("../../.github/workflows/ci.yml", import.meta.url), "utf8");
  const e2e = ci.slice(ci.indexOf("\n  e2e:"), ci.indexOf("\n  api:"));
  expect(e2e).toContain("run: pnpm build:e2e");
});
