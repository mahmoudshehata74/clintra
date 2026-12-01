/** Optional measurements in the general visit form. BMI is derived and never stored. */
export const VITAL_FIELDS = ["systolic", "diastolic", "pulse", "temperature", "weight", "height"] as const;
export type VitalField = (typeof VITAL_FIELDS)[number];
export type VisitVitals = Record<VitalField, number | null>;

export const EMPTY_VITALS: VisitVitals = {
  systolic: null, diastolic: null, pulse: null, temperature: null, weight: null, height: null,
};

export const VITAL_CONFIG: Readonly<Record<VitalField, { label: string; min: number; max: number; decimal: boolean; error: string }>> = {
  systolic: { label: "الضغط الانقباضي", min: 50, max: 260, decimal: false, error: "الضغط الانقباضي لازم يكون من 50 لـ 260" },
  diastolic: { label: "الضغط الانبساطي", min: 30, max: 160, decimal: false, error: "الضغط الانبساطي لازم يكون من 30 لـ 160" },
  pulse: { label: "النبض", min: 30, max: 220, decimal: false, error: "النبض لازم يكون من 30 لـ 220" },
  temperature: { label: "الحرارة", min: 34, max: 43, decimal: true, error: "الحرارة لازم تكون من 34.0 لـ 43.0" },
  weight: { label: "الوزن", min: 0.5, max: 300, decimal: true, error: "الوزن لازم يكون من 0.5 لـ 300" },
  height: { label: "الطول", min: 30, max: 250, decimal: false, error: "الطول لازم يكون من 30 لـ 250" },
};

function vitalInputValue(field: VitalField, value: number | null): string {
  return value === null ? "" : VITAL_CONFIG[field].decimal ? value.toFixed(1) : String(value);
}

export function vitalInputValues(vitals: VisitVitals): Record<VitalField, string> {
  return Object.fromEntries(VITAL_FIELDS.map((field) => [field, vitalInputValue(field, vitals[field])])) as Record<VitalField, string>;
}

/** Arabic UI text with Latin digits only; blank removes a measurement. */
export function parseVital(field: VitalField, input: string): number | null {
  const value = input.trim();
  if (!value) return null;
  const config = VITAL_CONFIG[field];
  if (!(config.decimal ? /^[0-9]+(?:\.[0-9])?$/.test(value) : /^[0-9]+$/.test(value))) {
    throw new Error(config.error);
  }
  const parsed = Number(value);
  if (parsed < config.min || parsed > config.max) throw new Error(config.error);
  return parsed;
}

export function readVitals(data: unknown): VisitVitals {
  const row = data && typeof data === "object" && !Array.isArray(data) ? data as Record<string, unknown> : {};
  return Object.fromEntries(VITAL_FIELDS.map((field) => [field,
    typeof row[field] === "number" && Number.isFinite(row[field]) ? row[field] : null,
  ])) as VisitVitals;
}

export function bmi(vitals: Pick<VisitVitals, "weight" | "height">): number | null {
  return vitals.weight !== null && vitals.height !== null && vitals.height > 0
    ? Math.round(vitals.weight / (vitals.height / 100) ** 2 * 10) / 10 : null;
}

/** Compact history line, including measurements entered on their own. */
export function vitalSummary(vitals: VisitVitals): string | null {
  const parts: string[] = [];
  if (vitals.systolic !== null && vitals.diastolic !== null) parts.push(`ضغط ${vitals.systolic}/${vitals.diastolic}`);
  else if (vitals.systolic !== null) parts.push(`ضغط انقباضي ${vitals.systolic}`);
  else if (vitals.diastolic !== null) parts.push(`ضغط انبساطي ${vitals.diastolic}`);
  if (vitals.pulse !== null) parts.push(`نبض ${vitals.pulse}`);
  if (vitals.temperature !== null) parts.push(`حرارة ${vitals.temperature.toFixed(1)}`);
  if (vitals.weight !== null) parts.push(`وزن ${vitals.weight.toFixed(1)}`);
  if (vitals.height !== null) parts.push(`طول ${vitals.height}`);
  return parts.length ? parts.join(" · ") : null;
}
