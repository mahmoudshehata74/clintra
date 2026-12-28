/**
 * Specialty form definitions, schema version 2 (docs/design-phase-2-4.md,
 * P6): a definition's fields and the one validator every form's data goes
 * through — on the device before a save, and on the server
 * (App\Support\Forms\FormSchema) before a push lands. Both read the same
 * table of cases (contract/form-schema-cases.json).
 */

export const FORM_SCHEMA_VERSION = 2;

export const FieldType = {
  Text: "text",
  Textarea: "textarea",
  Number: "number",
  Scale: "scale",
  Choice: "choice",
  Multi: "multi",
  YesNo: "yesno",
  Measures: "measures",
  Heading: "heading",
  ToothChart: "tooth_chart",
} as const;
export type FieldType = (typeof FieldType)[keyof typeof FieldType];

export interface MeasureRow {
  label: string;
  /** The row is measured on each side (left and right). */
  side?: boolean;
}

export interface FormField {
  key: string;
  label: string;
  type: FieldType;
  /** number, scale, measures: show the first and the previous value from the patient's earlier forms. */
  compare?: boolean;
  /** number, measures */
  min?: number;
  max?: number;
  /** number */
  step?: number;
  unit?: string;
  /** choice, multi: 2 to 20. */
  options?: string[];
  /** measures: the rows it starts with. */
  rows?: MeasureRow[];
  /** measures: row labels offered to add. */
  suggestions?: string[];
  /** For measures and scale: whether a lower value is the better one (pain). */
  lowerIsBetter?: boolean;
}

export interface FormSchemaV2 {
  version: 2;
  fields: FormField[];
}

export const FORM_LIMITS = {
  fields: 30,
  label: 80,
  keyPattern: /^[a-z][a-z0-9_]{0,39}$/,
  optionsMin: 2,
  optionsMax: 20,
  text: 500,
  textarea: 4000,
  measureRows: 50,
  unit: 20,
  suggestions: 20,
  /** The whole form's data, as JSON, in bytes. */
  dataBytes: 64 * 1024,
} as const;

/** FDI tooth numbers: 32 permanent, 20 primary. */
export const PERMANENT_TEETH: readonly string[] = [11, 21, 31, 41].flatMap((first) =>
  Array.from({ length: 8 }, (_, index) => String(first + index)),
);
export const PRIMARY_TEETH: readonly string[] = [51, 61, 71, 81].flatMap((first) =>
  Array.from({ length: 5 }, (_, index) => String(first + index)),
);
const ALL_TEETH = new Set([...PERMANENT_TEETH, ...PRIMARY_TEETH]);

export const ToothFinding = {
  Caries: "caries",
  Filled: "filled",
  RootCanal: "root_canal",
  Crown: "crown",
  Implant: "implant",
  ToExtract: "to_extract",
  Missing: "missing",
} as const;
export type ToothFinding = (typeof ToothFinding)[keyof typeof ToothFinding];

/** Findings that name the tooth's surfaces. */
export const SURFACE_FINDINGS: ReadonlySet<string> = new Set([ToothFinding.Caries, ToothFinding.Filled]);
export const SURFACES = ["O", "M", "D", "B", "L"] as const;

export type FormProblem =
  /** The definition itself is not well formed. */
  | { kind: "definition"; field: string | null; problem: string }
  /** The data does not fit the definition. */
  | { kind: "data"; field: string | null; problem: string };

const isRecord = (value: unknown): value is Record<string, unknown> =>
  typeof value === "object" && value !== null && !Array.isArray(value);
const isText = (value: unknown, max: number): value is string => typeof value === "string" && value.length <= max;
const isNumber = (value: unknown): value is number => typeof value === "number" && Number.isFinite(value);

function definitionProblem(field: string | null, problem: string): FormProblem {
  return { kind: "definition", field, problem };
}

function dataProblem(field: string | null, problem: string): FormProblem {
  return { kind: "data", field, problem };
}

/**
 * A definition's problem, or null when it is well formed: version 2, 1 to 30
 * fields, each key generated once (`^[a-z][a-z0-9_]*$`, unique), a label of 1
 * to 80 characters, a known type, 2 to 20 distinct options for a choice, a
 * range that makes sense for a number, and the tooth chart only on a system
 * form.
 */
export function validateDefinition(schema: unknown, options: { system: boolean }): FormProblem | null {
  if (!isRecord(schema) || schema.version !== FORM_SCHEMA_VERSION || !Array.isArray(schema.fields)) {
    return definitionProblem(null, "shape");
  }
  const fields = schema.fields as unknown[];
  if (fields.length === 0 || fields.length > FORM_LIMITS.fields) {
    return definitionProblem(null, "field_count");
  }
  const keys = new Set<string>();
  for (const raw of fields) {
    if (!isRecord(raw)) {
      return definitionProblem(null, "shape");
    }
    const key = raw.key;
    if (typeof key !== "string" || !FORM_LIMITS.keyPattern.test(key) || keys.has(key)) {
      return definitionProblem(typeof key === "string" ? key : null, "key");
    }
    keys.add(key);
    if (typeof raw.label !== "string" || raw.label.trim() === "" || raw.label.length > FORM_LIMITS.label) {
      return definitionProblem(key, "label");
    }
    const type = raw.type;
    if (!Object.values(FieldType).includes(type as FieldType)) {
      return definitionProblem(key, "type");
    }
    if (type === FieldType.ToothChart && !options.system) {
      return definitionProblem(key, "tooth_chart_not_system");
    }
    if (!validAttributes(raw)) {
      return definitionProblem(key, "attributes");
    }
    if (type === FieldType.Choice || type === FieldType.Multi) {
      const list = raw.options;
      if (!Array.isArray(list) || list.length < FORM_LIMITS.optionsMin || list.length > FORM_LIMITS.optionsMax
        || !list.every((option) => typeof option === "string" && option.trim() !== "" && option.length <= FORM_LIMITS.label)
        || new Set(list).size !== list.length) {
        return definitionProblem(key, "options");
      }
    }
    if (type === FieldType.Number || type === FieldType.Measures) {
      const { min, max, step } = raw;
      if ((min !== undefined && !isNumber(min)) || (max !== undefined && !isNumber(max))
        || (isNumber(min) && isNumber(max) && min >= max) || (step !== undefined && (!isNumber(step) || step <= 0))) {
        return definitionProblem(key, "range");
      }
    }
    if (type === FieldType.Measures) {
      const rows = raw.rows ?? [];
      if (!Array.isArray(rows) || rows.length > FORM_LIMITS.measureRows
        || !rows.every((row) => isRecord(row) && typeof row.label === "string" && row.label.trim() !== "" && row.label.length <= FORM_LIMITS.label
          && (row.side === undefined || typeof row.side === "boolean"))) {
        return definitionProblem(key, "rows");
      }
    }
  }
  return null;
}

/**
 * The optional attributes the renderer reads, of their own type when
 * present: `unit` text of at most 20 characters, `compare` and
 * `lowerIsBetter` true or false, `suggestions` a list of at most 20 labels.
 */
function validAttributes(raw: Record<string, unknown>): boolean {
  if (raw.unit !== undefined && !isText(raw.unit, FORM_LIMITS.unit)) {
    return false;
  }
  if ((raw.compare !== undefined && typeof raw.compare !== "boolean") || (raw.lowerIsBetter !== undefined && typeof raw.lowerIsBetter !== "boolean")) {
    return false;
  }
  const suggestions = raw.suggestions;
  return suggestions === undefined || (Array.isArray(suggestions) && suggestions.length <= FORM_LIMITS.suggestions
    && suggestions.every((suggestion) => typeof suggestion === "string" && suggestion.trim() !== "" && suggestion.length <= FORM_LIMITS.label));
}

function stepFits(value: number, step: number | undefined, base: number): boolean {
  if (step === undefined) {
    return true;
  }
  const units = (value - base) / step;
  return Math.abs(units - Math.round(units)) < 1e-6;
}

function inRange(value: number, field: FormField): boolean {
  return (field.min === undefined || value >= field.min) && (field.max === undefined || value <= field.max);
}

/** A tooth chart's value: tooth number (FDI) => its findings; an empty chart comes back from the server as []. */
function validTeeth(value: unknown): boolean {
  if (Array.isArray(value) && value.length === 0) {
    return true;
  }
  if (!isRecord(value)) {
    return false;
  }
  return Object.entries(value).every(([tooth, findings]) => {
    if (!ALL_TEETH.has(tooth) || !Array.isArray(findings) || findings.length > Object.keys(ToothFinding).length) {
      return false;
    }
    return findings.every((entry) => {
      if (!isRecord(entry) || Object.keys(entry).some((key) => key !== "finding" && key !== "surfaces")) {
        return false;
      }
      if (!Object.values(ToothFinding).includes(entry.finding as ToothFinding)) {
        return false;
      }
      if (entry.surfaces === undefined) {
        return true;
      }
      return SURFACE_FINDINGS.has(entry.finding as string) && Array.isArray(entry.surfaces)
        && entry.surfaces.every((surface) => (SURFACES as readonly unknown[]).includes(surface))
        && new Set(entry.surfaces).size === entry.surfaces.length;
    });
  });
}

/** One field's value against its field, null when it fits (null itself always fits: an empty answer). */
function fieldValueProblem(field: FormField, value: unknown): string | null {
  if (value === null) {
    return null;
  }
  switch (field.type) {
    case FieldType.Text:
      return isText(value, FORM_LIMITS.text) ? null : "text";
    case FieldType.Textarea:
      return isText(value, FORM_LIMITS.textarea) ? null : "text";
    case FieldType.Number:
      return isNumber(value) && inRange(value, field) && stepFits(value, field.step, field.min ?? 0) ? null : "number";
    case FieldType.Scale:
      return Number.isInteger(value) && (value as number) >= 0 && (value as number) <= 10 ? null : "scale";
    case FieldType.Choice:
      return typeof value === "string" && (field.options ?? []).includes(value) ? null : "choice";
    case FieldType.Multi:
      return Array.isArray(value) && value.every((option) => typeof option === "string" && (field.options ?? []).includes(option))
        && new Set(value).size === value.length ? null : "multi";
    case FieldType.YesNo:
      return typeof value === "boolean" ? null : "yesno";
    case FieldType.Measures:
      return Array.isArray(value) && value.length <= FORM_LIMITS.measureRows && value.every((row) =>
        isRecord(row) && Object.keys(row).every((key) => key === "label" || key === "side" || key === "value")
        && typeof row.label === "string" && row.label.trim() !== "" && row.label.length <= FORM_LIMITS.label
        && (row.side === undefined || row.side === null || row.side === "left" || row.side === "right")
        && (row.value === undefined || row.value === null || (isNumber(row.value) && inRange(row.value, field))),
      ) ? null : "measures";
    case FieldType.ToothChart:
      return validTeeth(value) ? null : "tooth_chart";
    default:
      return "type";
  }
}

/**
 * A form's data against its definition, null when it fits: an object of the
 * definition's keys only (a heading holds none), each value null or of its
 * field's type and range, the whole at most 64 KB as JSON. The server
 * answers any problem as `invalid_form_value`.
 */
export function validateFormData(schema: FormSchemaV2, data: unknown): FormProblem | null {
  if (!isRecord(data)) {
    return dataProblem(null, "shape");
  }
  if (new TextEncoder().encode(JSON.stringify(data)).length > FORM_LIMITS.dataBytes) {
    return dataProblem(null, "size");
  }
  const fields = new Map(schema.fields.filter((field) => field.type !== FieldType.Heading).map((field) => [field.key, field]));
  for (const [key, value] of Object.entries(data)) {
    const field = fields.get(key);
    if (!field) {
      return dataProblem(key, "unknown_key");
    }
    const problem = fieldValueProblem(field, value);
    if (problem !== null) {
      return dataProblem(key, problem);
    }
  }
  return null;
}
