import { FieldType, FORM_LIMITS, validateDefinition, type FormField, type FormSchemaV2 } from "./formSchema";

/**
 * The form builder's model (screen 28, docs/design-phase-2-4.md's P6): a
 * clinic form being edited, its fields' keys, order and summaries. Pure, so
 * the screen holds no rules of its own.
 */

/** The field types the builder offers, in the design's order: the tooth chart stays a system form's. */
export const BUILDER_FIELD_TYPES = [
  FieldType.Text,
  FieldType.Textarea,
  FieldType.Number,
  FieldType.Scale,
  FieldType.Choice,
  FieldType.Multi,
  FieldType.YesNo,
  FieldType.Measures,
  FieldType.Heading,
] as const;
export type BuilderFieldType = (typeof BUILDER_FIELD_TYPES)[number];

export interface FormDraft {
  templateId: string;
  name: string;
  fields: FormField[];
  /** The doctors to fill it once published ("بيظهر عند"). */
  practitionerIds: string[];
}

/**
 * A key for a new field, generated once and never reused: `f_` and eight
 * random letters or digits, unlike every key any version of the form ever
 * had (a removed field's key does not come back for another field).
 */
export function newFieldKey(usedKeys: ReadonlySet<string>, random: () => number = Math.random): string {
  const alphabet = "abcdefghijklmnopqrstuvwxyz0123456789";
  for (;;) {
    const key = `f_${Array.from({ length: 8 }, () => alphabet[Math.floor(random() * alphabet.length)]).join("")}`;
    if (!usedKeys.has(key)) {
      return key;
    }
  }
}

/** A new field of a type, with what that type needs to be valid. */
export function newField(type: BuilderFieldType, label: string, key: string): FormField {
  switch (type) {
    case FieldType.Choice:
    case FieldType.Multi:
      return { key, label, type, options: [] };
    case FieldType.Number:
      return { key, label, type, min: 0, max: 1000 };
    case FieldType.Measures:
      return { key, label, type, min: 0, max: 180, rows: [] };
    default:
      return { key, label, type };
  }
}

/** The fields with one moved by `delta` places, staying within the list. */
export function moveField(fields: readonly FormField[], index: number, delta: -1 | 1): FormField[] {
  const target = index + delta;
  if (index < 0 || index >= fields.length || target < 0 || target >= fields.length) {
    return [...fields];
  }
  const next = [...fields];
  [next[index], next[target]] = [next[target], next[index]];
  return next;
}

/** The schema a draft publishes. */
export function draftSchema(draft: Pick<FormDraft, "fields">): FormSchemaV2 {
  return { version: 2, fields: draft.fields };
}

export type DraftProblem = "name" | "no_fields" | "too_many" | "label" | "options" | "range" | "other";

/** What stops a draft from being published, or null: the server checks the same (FormsController). */
export function draftProblem(draft: Pick<FormDraft, "name" | "fields">): DraftProblem | null {
  const name = draft.name.trim();
  if (name === "" || name.length > FORM_LIMITS.label) {
    return "name";
  }
  if (draft.fields.length === 0) {
    return "no_fields";
  }
  if (draft.fields.length > FORM_LIMITS.fields) {
    return "too_many";
  }
  const problem = validateDefinition(draftSchema(draft), { system: false });
  if (problem === null) {
    return null;
  }
  switch (problem.problem) {
    case "label":
      return "label";
    case "options":
      return "options";
    case "range":
      return "range";
    default:
      return "other";
  }
}

/** Options typed one per line or separated by "،" or ",": trimmed, empty ones and repeats dropped. */
export function parseOptions(text: string): string[] {
  return [...new Set(text.split(/[\n،,]/).map((option) => option.trim()).filter(Boolean))];
}

/** Every key the template's versions ever used: none of them is given to a new field. */
export function usedKeys(schemas: readonly unknown[], fields: readonly FormField[]): Set<string> {
  const keys = new Set(fields.map((field) => field.key));
  for (const schema of schemas) {
    for (const field of ((schema as { fields?: { key?: unknown }[] } | null)?.fields ?? [])) {
      if (typeof field.key === "string") {
        keys.add(field.key);
      }
    }
  }
  return keys;
}
