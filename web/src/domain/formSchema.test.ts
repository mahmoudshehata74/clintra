import { describe, expect, it } from "vitest";
import cases from "../../../contract/form-schema-cases.json";
import { PERMANENT_TEETH, PRIMARY_TEETH, validateDefinition, validateFormData, type FormSchemaV2 } from "./formSchema";

// contract/form-schema-cases.json: the same table the API's FormSchemaTest runs.

/** "@repeat:ض:501" is 501 of "ض", so the file stays readable. */
function expand(value: unknown): unknown {
  if (typeof value === "string" && value.startsWith("@repeat:")) {
    const [, text, count] = value.split(":");
    return text.repeat(Number(count));
  }
  if (Array.isArray(value)) {
    return value.map(expand);
  }
  if (typeof value === "object" && value !== null) {
    return Object.fromEntries(Object.entries(value).map(([key, entry]) => [key, expand(entry)]));
  }
  return value;
}

const definitions = cases.definitions as unknown as Record<string, FormSchemaV2>;

describe("validateDefinition", () => {
  it.each(cases.definition_cases.map((entry) => [entry.name, entry] as const))("%s", (_name, entry) => {
    const schema = "schema" in entry ? expand(entry.schema) : definitions[entry.definition as string];
    expect(validateDefinition(schema, { system: entry.system })?.problem ?? null).toBe(entry.problem);
  });
});

describe("validateFormData", () => {
  it.each(cases.data_cases.map((entry) => [entry.name, entry] as const))("%s", (_name, entry) => {
    const problem = validateFormData(definitions[entry.definition], expand(entry.data));
    expect(problem?.problem ?? null).toBe(entry.problem);
    if (entry.problem !== null) {
      expect(problem?.field ?? null).toBe("field" in entry ? entry.field : null);
    }
  });
});

describe("FDI numbers", () => {
  it("are 32 permanent and 20 primary", () => {
    expect(PERMANENT_TEETH).toHaveLength(32);
    expect(PRIMARY_TEETH).toHaveLength(20);
    expect(PERMANENT_TEETH.slice(0, 8)).toEqual(["11", "12", "13", "14", "15", "16", "17", "18"]);
    expect(PRIMARY_TEETH.at(-1)).toBe("85");
  });
});
