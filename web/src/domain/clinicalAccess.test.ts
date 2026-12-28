/// <reference types="node" />
import { readFileSync } from "node:fs";
import { describe, expect, it } from "vitest";
import { CLINICAL_ENTITIES, readsClinicalText } from "./clinicalAccess";
import { Role } from "./role";

describe("readsClinicalText", () => {
  it.each([
    [Role.Owner, null, true],
    [Role.Practitioner, "practitioner-1", true],
    [Role.Practitioner, null, true],
    [Role.Assistant, null, false],
    [Role.Manager, null, false],
    // A membership tied to a practitioner is that doctor's own.
    [Role.Assistant, "practitioner-1", true],
    [Role.Manager, "practitioner-1", true],
  ])("%s with practitioner %s reads clinical text: %s", (role, practitionerId, expected) => {
    expect(readsClinicalText({ role, practitioner_id: practitionerId })).toBe(expected);
  });

  it("reads nothing with nobody signed in", () => {
    expect(readsClinicalText(undefined)).toBe(false);
  });
});

describe("CLINICAL_ENTITIES", () => {
  it("is the server's own list of clinical tables (SupportAccess::CLINICAL_ENTITIES)", () => {
    const php = readFileSync(new URL("../../../api/app/Support/Sync/SupportAccess.php", import.meta.url), "utf8");
    const block = /CLINICAL_ENTITIES = \[([^\]]*)\]/.exec(php)![1];
    const server = [...block.matchAll(/'([a-z_]+)'/g)].map((match) => match[1]).sort();
    expect([...CLINICAL_ENTITIES].sort()).toEqual(server);
    expect(CLINICAL_ENTITIES).toContain("prescription_templates");
  });
});
