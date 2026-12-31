// @vitest-environment node
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { afterEach, beforeEach, expect, test, vi } from "vitest";
import { resolveConfig, type ConfigEnv, type UserConfigFnObject } from "vite";
import viteConfig from "../vite.config";

let root: string;

beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), "clintra-vite-"));
  writeFileSync(join(root, ".env.local"), "VITE_API_BASE_URL=http://127.0.0.1:8000/api\n");
});

afterEach(() => {
  vi.unstubAllEnvs();
  rmSync(root, { recursive: true });
});

// vite.config.ts is imported once with this file, not bundled and loaded again by Vite in each test: that load (the
// bundler, a temporary module, the plugins' native binaries) was nearly all of the tests' time, past 5 seconds in a
// full gate. Vite still resolves the config's own object for each mode, env files and all.
const apiBaseUrl = async (mode: string) => {
  const env: ConfigEnv = { command: "build", mode, isSsrBuild: false, isPreview: false };
  const config = await (viteConfig as UserConfigFnObject)(env);
  return (await resolveConfig({ ...config, configFile: false, root, mode }, "build", mode)).env.VITE_API_BASE_URL as string | undefined;
};

test("the e2e build never reads a developer's env files; an ordinary build still does", async () => {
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
