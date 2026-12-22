import { describe, expect, it } from "vitest";
import indexHtml from "../index.html?raw";
import appearanceScript from "../public/appearance.js?raw";
import { APPEARANCE_MIRROR_KEY } from "./domain/appearance";

/** Runs the script against a stand-in localStorage and <html>, returning the data-theme it left. */
function runBootScript(stored: string | null | (() => never)): string | null {
  const attributes = new Map<string, string>();
  const localStorage = {
    getItem(key: string) {
      if (typeof stored === "function") stored();
      return key === APPEARANCE_MIRROR_KEY ? (stored as string | null) : null;
    },
  };
  const document = {
    documentElement: {
      setAttribute: (name: string, value: string) => attributes.set(name, value),
    },
  };
  new Function("localStorage", "document", appearanceScript)(localStorage, document);
  return attributes.get("data-theme") ?? null;
}

describe("the pre-paint appearance script (public/appearance.js)", () => {
  it("is loaded by index.html as a blocking script before the app, and the page has no inline script", () => {
    const scripts = [...indexHtml.matchAll(/<script([^>]*)>([\s\S]*?)<\/script>/g)];
    expect(scripts.map((match) => match[1].trim())).toEqual(['src="/appearance.js"', 'type="module" src="/src/main.tsx"']);
    expect(scripts.every((match) => match[2].trim() === "")).toBe(true);
  });

  it("sets data-theme from the mirror for an explicit choice", () => {
    expect(runBootScript("light")).toBe("light");
    expect(runBootScript("dark")).toBe("dark");
  });

  it("leaves auto, a missing or an unknown value to the system", () => {
    expect(runBootScript("auto")).toBeNull();
    expect(runBootScript(null)).toBeNull();
    expect(runBootScript("sepia")).toBeNull();
  });

  it("survives blocked storage", () => {
    expect(
      runBootScript(() => {
        throw new Error("SecurityError");
      }),
    ).toBeNull();
  });
});
