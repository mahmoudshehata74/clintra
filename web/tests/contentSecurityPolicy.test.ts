// @vitest-environment node
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { expect, test } from "vitest";
import { resolveConfig, type UserConfigFnObject } from "vite";
import { contentSecurityPolicy } from "../src/contentSecurityPolicy";
import viteConfig from "../vite.config";

const read = (path: string) => readFileSync(fileURLToPath(new URL(path, import.meta.url)), "utf8");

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

test("the Vercel demo sends the app host's headers, with no API origin", () => {
  const template = read("../../deploy/nginx/app.conf.template");
  const serverBlock = template.slice(template.indexOf("root "), template.indexOf("location "));
  const nginxHeaders = [...serverBlock.matchAll(/add_header ([\w-]+) (?:"([^"]*)"|(\S+)) always;/g)].map(
    ([, key, quoted, bare]) => ({ key, value: quoted ?? bare }),
  );
  const vercel = JSON.parse(read("../vercel.json")) as {
    headers: { source: string; headers: { key: string; value: string }[] }[];
  };
  // The demo has no real API, so the policy allows this origin only.
  expect(vercel.headers).toEqual([
    {
      source: "/(.*)",
      headers: nginxHeaders.map((header) =>
        header.key === "Content-Security-Policy"
          ? { key: header.key, value: contentSecurityPolicy({ apiOrigin: null }) }
          : header,
      ),
    },
  ]);
  expect(nginxHeaders.map((header) => header.key)).toContain("Content-Security-Policy");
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
  expect(directives.get("script-src")).toEqual(["'self'"]);
  expect(directives.get("style-src")).toEqual(["'self'"]);
  expect(directives.get("connect-src")).toEqual(["'self'", "https://api.example"]);
  expect(directives.get("object-src")).toEqual(["'none'"]);
  expect(directives.get("frame-ancestors")).toEqual(["'none'"]);
  expect(directives.get("base-uri")).toEqual(["'none'"]);
});

test("the browser tests' preview server sends the same policy, reporting violations", async () => {
  // The config module is imported with this file (tests/viteConfig.test.ts says why), then resolved by Vite.
  const own = await (viteConfig as UserConfigFnObject)({ command: "serve", mode: "e2e", isSsrBuild: false, isPreview: false });
  const config = await resolveConfig({ ...own, configFile: false, mode: "e2e" }, "serve", "e2e");
  expect(config.preview.headers?.["Content-Security-Policy"]).toBe(
    contentSecurityPolicy({ apiOrigin: null, reportUri: "/__csp-report" }),
  );
});
