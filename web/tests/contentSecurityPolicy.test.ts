// @vitest-environment node
import { createHash } from "node:crypto";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { expect, test } from "vitest";
import { resolveConfig } from "vite";
import { APPEARANCE_SCRIPT_HASH, contentSecurityPolicy } from "../src/contentSecurityPolicy";

const read = (path: string) => readFileSync(fileURLToPath(new URL(path, import.meta.url)), "utf8");

test("the policy's script hash is index.html's one inline script", () => {
  const inline = [...read("../index.html").matchAll(/<script>([\s\S]*?)<\/script>/g)].map((match) => match[1]);
  expect(inline).toHaveLength(1);
  expect(APPEARANCE_SCRIPT_HASH).toBe(`sha256-${createHash("sha256").update(inline[0], "utf8").digest("base64")}`);
});

test("every response of the app host carries exactly the policy, with the API host as its API origin", () => {
  const template = read("../../deploy/nginx/app.conf.template");
  const policy = contentSecurityPolicy({ apiOrigin: "https://${API_HOST}" });
  // nginx drops the server's add_header lines in a location that has its own,
  // so each block of headers must carry the policy.
  const headerBlocks = template.match(/add_header Referrer-Policy/g) ?? [];
  const policies = [...template.matchAll(/add_header Content-Security-Policy "([^"]*)" always;/g)].map((match) => match[1]);
  expect(headerBlocks.length).toBeGreaterThan(0);
  expect(policies).toEqual(headerBlocks.map(() => policy));
});

test("the policy runs nothing but the app's own scripts and styles", () => {
  const directives = new Map(
    contentSecurityPolicy({ apiOrigin: "https://api.example" })
      .split("; ")
      .map((directive) => {
        const [name, ...values] = directive.split(" ");
        return [name, values] as const;
      }),
  );
  expect(directives.get("script-src")).toEqual(["'self'", `'${APPEARANCE_SCRIPT_HASH}'`]);
  expect(directives.get("style-src")).toEqual(["'self'"]);
  expect(directives.get("connect-src")).toEqual(["'self'", "https://api.example"]);
  expect(directives.get("object-src")).toEqual(["'none'"]);
  expect(directives.get("frame-ancestors")).toEqual(["'none'"]);
  expect(directives.get("base-uri")).toEqual(["'none'"]);
});

test("the browser tests' preview server sends the same policy, reporting violations", async () => {
  const configFile = fileURLToPath(new URL("../vite.config.ts", import.meta.url));
  const config = await resolveConfig({ configFile, mode: "e2e" }, "serve", "e2e");
  expect(config.preview.headers?.["Content-Security-Policy"]).toBe(
    contentSecurityPolicy({ apiOrigin: null, reportUri: "/__csp-report" }),
  );
});
