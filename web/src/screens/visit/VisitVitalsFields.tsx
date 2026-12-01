import { useEffect, useRef, useState } from "react";
import { isSupportMode } from "../../auth/supportMode";
import Field, { TextInput } from "../../components/ui/Field";
import { db } from "../../db/database";
import { saveVisitVital } from "../../db/visitForm";
import { bmi, parseVital, vitalInputValues, VITAL_CONFIG, VITAL_FIELDS, type VitalField, type VisitVitals } from "../../domain/vitals";

/** The shared editable/display fields used in the live visit and completed correction. */
export function VitalInputs({ values, onChange, errors = {}, readOnly = false, idPrefix = "visit-vital" }: {
  values: Record<VitalField, string>;
  onChange?: (field: VitalField, value: string) => void;
  errors?: Partial<Record<VitalField, string>>;
  readOnly?: boolean;
  idPrefix?: string;
}) {
  const weight = /^(?:[0-9]+)(?:\.[0-9])?$/.test(values.weight) && Number(values.weight) >= 0.5 && Number(values.weight) <= 300
    ? Number(values.weight) : null;
  const height = /^[0-9]+$/.test(values.height) && Number(values.height) >= 30 && Number(values.height) <= 250
    ? Number(values.height) : null;
  const calculated = bmi({ weight, height });
  return (
    <section aria-label="العلامات الحيوية" className="rounded-control border border-rule bg-field p-3">
      <p className="mb-3 text-xs font-bold text-text">العلامات الحيوية</p>
      <div className="grid grid-cols-2 gap-3 max-[600px]:grid-cols-1">
        {VITAL_FIELDS.map((field) => (
          <Field key={field} id={`${idPrefix}-${field}`} label={VITAL_CONFIG[field].label} error={errors[field]}>
            <TextInput dir="ltr" inputMode={VITAL_CONFIG[field].decimal ? "decimal" : "numeric"}
              value={values[field]} readOnly={readOnly} placeholder={field === "systolic" || field === "diastolic" ? "mmHg" : field === "temperature" ? "°C" : field === "pulse" ? "bpm" : field === "weight" ? "kg" : "cm"}
              onChange={(event) => onChange?.(field, event.target.value)} />
          </Field>
        ))}
      </div>
      {calculated !== null && <p className="mt-3 text-xs text-muted">مؤشر كتلة الجسم: <span dir="ltr" className="tabular-nums">{calculated.toFixed(1)}</span></p>}
    </section>
  );
}

export default function VisitVitalsFields({ visitId, stored, readOnly, pendingSaves }: {
  visitId: string;
  stored: VisitVitals;
  readOnly: boolean;
  pendingSaves: Set<Promise<boolean>>;
}) {
  const [values, setValues] = useState(() => vitalInputValues(stored));
  const [errors, setErrors] = useState<Partial<Record<VitalField, string>>>({});
  const focused = useRef<VitalField | null>(null);
  useEffect(() => {
    setValues((previous) => {
      const next = vitalInputValues(stored);
      if (focused.current) next[focused.current] = previous[focused.current];
      return next;
    });
  }, [stored]);

  async function save(field: VitalField) {
    focused.current = null;
    let parsed: number | null;
    try { parsed = parseVital(field, values[field]); }
    catch (error) { setErrors((previous) => ({ ...previous, [field]: (error as Error).message })); return; }
    if (parsed === stored[field]) return;
    const pending = saveVisitVital(db, visitId, field, values[field]).then(() => true, () => false);
    pendingSaves.add(pending);
    const ok = await pending;
    pendingSaves.delete(pending);
    setErrors((previous) => ({ ...previous, [field]: ok ? undefined : "ما اتحفظش، جرّب تاني" }));
  }

  const locked = readOnly || isSupportMode();
  return <div onBlurCapture={(event) => {
    const field = (event.target as HTMLElement).id.replace("visit-vital-", "") as VitalField;
    if (!locked && VITAL_FIELDS.includes(field)) void save(field);
  }} onFocusCapture={(event) => {
    const field = (event.target as HTMLElement).id.replace("visit-vital-", "") as VitalField;
    if (VITAL_FIELDS.includes(field)) focused.current = field;
  }}>
    <VitalInputs values={values} errors={errors} readOnly={locked} onChange={(field, value) => {
      setErrors((previous) => ({ ...previous, [field]: undefined }));
      setValues((previous) => ({ ...previous, [field]: value }));
    }} />
  </div>;
}
