import { describe, expect, it } from "vitest";
import { draftProblem, moveField, newField, newFieldKey, parseOptions, usedKeys } from "./formBuilder";
import { FieldType, type FormField } from "./formSchema";

const text = (key: string, label = "حقل"): FormField => ({ key, label, type: FieldType.Text });

describe("newFieldKey", () => {
  it("makes a key the schema accepts, never one already used by any version", () => {
    let calls = 0;
    // The first draw repeats a used key; the second is new.
    const draws = [0, 0, 0, 0, 0, 0, 0, 0, 0.5, 0.5, 0.5, 0.5, 0.5, 0.5, 0.5, 0.5];
    const key = newFieldKey(new Set(["f_aaaaaaaa"]), () => draws[calls++]);
    expect(key).toBe("f_ssssssss");
    expect(key).toMatch(/^[a-z][a-z0-9_]{0,39}$/);
  });

  it("collects the keys of every earlier version and the draft", () => {
    const keys = usedKeys([{ fields: [{ key: "gone" }, { key: "kept" }] }, null], [text("kept"), text("new")]);
    expect([...keys].sort()).toEqual(["gone", "kept", "new"]);
  });
});

describe("moveField", () => {
  it("moves a field up or down and stays put at either end", () => {
    const fields = [text("a"), text("b"), text("c")];
    expect(moveField(fields, 1, -1).map((field) => field.key)).toEqual(["b", "a", "c"]);
    expect(moveField(fields, 1, 1).map((field) => field.key)).toEqual(["a", "c", "b"]);
    expect(moveField(fields, 0, -1).map((field) => field.key)).toEqual(["a", "b", "c"]);
    expect(moveField(fields, 2, 1).map((field) => field.key)).toEqual(["a", "b", "c"]);
  });
});

describe("draftProblem", () => {
  it("needs a name, at least one field, at most 30, and valid fields", () => {
    expect(draftProblem({ name: " ", fields: [text("a")] })).toBe("name");
    expect(draftProblem({ name: "ن".repeat(81), fields: [text("a")] })).toBe("name");
    expect(draftProblem({ name: "جلدية", fields: [] })).toBe("no_fields");
    expect(draftProblem({ name: "جلدية", fields: Array.from({ length: 31 }, (_, index) => text(`f${index}`)) })).toBe("too_many");
    expect(draftProblem({ name: "جلدية", fields: [text("a", " ")] })).toBe("label");
    expect(draftProblem({ name: "جلدية", fields: [{ ...newField(FieldType.Choice, "نوع البشرة", "b"), options: ["دهنية"] }] })).toBe("options");
    expect(draftProblem({ name: "جلدية", fields: [{ ...newField(FieldType.Number, "الوزن", "w"), min: 10, max: 5 }] })).toBe("range");
    expect(draftProblem({ name: "جلدية", fields: Array.from({ length: 30 }, (_, index) => text(`f${index}`)) })).toBeNull();
  });
});

describe("parseOptions", () => {
  it("splits on lines and Arabic or Latin commas, dropping blanks and repeats", () => {
    expect(parseOptions("دهنية، جافة\nمختلطة, حساسة،، جافة")).toEqual(["دهنية", "جافة", "مختلطة", "حساسة"]);
    expect(parseOptions("")).toEqual([]);
  });
});
