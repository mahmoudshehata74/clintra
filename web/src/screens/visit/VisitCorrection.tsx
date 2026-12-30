import { useState, type FormEvent } from "react";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Field, { TextArea } from "../../components/ui/Field";
import { db } from "../../db/database";
import { correctVisitForm } from "../../db/visitCorrections";
import { parseVital, vitalInputValues, VITAL_FIELDS, type VitalField, type VisitVitals } from "../../domain/vitals";
import { Pregnancy, type VisitFormFieldKey, type VisitFormFieldValues } from "../../db/visitForm";
import ToggleGroup from "../../components/ui/ToggleGroup";
import { dayScreenStrings } from "../day/strings";
import CorrectionHistorySheet from "./CorrectionHistorySheet";
import { correctionErrorMessage, correctionHistoryLabel, PREGNANCY_LABELS } from "./correctionModel";
import { visitCorrectionStrings as T, visitWorkspaceStrings as W } from "./strings";
import { VitalInputs } from "./VisitVitalsFields";

const FIELDS: readonly { key: Exclude<VisitFormFieldKey, "pregnancy">; label: string; placeholder: string }[] = [
  { key: "complaint", label: dayScreenStrings.visitFormComplaintLabel, placeholder: dayScreenStrings.visitFormComplaintPlaceholder },
  { key: "exam", label: W.examLabel, placeholder: W.examPlaceholder },
  { key: "investigations", label: W.investigationsLabel, placeholder: W.investigationsPlaceholder },
  { key: "diagnosis", label: dayScreenStrings.visitFormDiagnosisLabel, placeholder: dayScreenStrings.visitFormDiagnosisPlaceholder },
];

interface CompletedVisitFieldsProps {
  visitId: string;
  /** The stored values, live. */
  stored: VisitFormFieldValues;
  /** "حمل" is asked of this patient (domain/clinicalProfile.ts): the correction offers its chips. */
  asksPregnancy: boolean;
  vitals: VisitVitals;
  showVitals: boolean;
  /** How many corrections the form has had. */
  revisionCount: number;
  /** The acting membership may correct (db/visitCorrections.ts's canCorrectVisit). */
  canCorrect: boolean;
  /** The acting membership reads clinical text: only then the chip and the history show. */
  showsHistory: boolean;
}

/**
 * A completed visit's complaint and diagnosis (docs/design-clinical-corrections.md
 * section 9): read only — the autosave stops at completion — with "تعديل"
 * for the visit's doctor and the owner, which opens "تعديل نموذج الزيارة":
 * both fields, "سبب التعديل" (required, 3 to 500 characters), "حفظ التعديل"
 * and "إلغاء"; a refusal shows as one line under the form
 * (correctionErrorMessage). With at least one correction, "تم التعديل" and
 * "سجل التعديلات ({n})" show to whoever reads clinical text.
 */
export default function CompletedVisitFields({ visitId, stored, asksPregnancy, vitals, showVitals, revisionCount, canCorrect, showsHistory }: CompletedVisitFieldsProps) {
  const [isEditing, setIsEditing] = useState(false);
  const [isHistoryOpen, setIsHistoryOpen] = useState(false);

  return (
    <>
      {isEditing ? (
        <CorrectionForm visitId={visitId} stored={stored} asksPregnancy={asksPregnancy} vitals={vitals} onDone={() => setIsEditing(false)} />
      ) : (
        <>
          {showVitals && <VitalInputs values={vitalInputValues(vitals)} readOnly />}
          {FIELDS.map((field) => (
            <Field key={field.key} id={`visit-form-${field.key}`} label={field.label}>
              <TextArea value={stored[field.key] ?? ""} placeholder={field.placeholder} readOnly />
            </Field>
          ))}
          {stored.pregnancy && (
            <p className="text-[12.5px] text-muted">
              {W.pregnancyLabel}: <b className="text-text">{PREGNANCY_LABELS[stored.pregnancy]}</b>
            </p>
          )}
        </>
      )}

      {((showsHistory && revisionCount > 0) || (canCorrect && !isEditing)) && (
        <div className="flex flex-wrap items-center gap-2">
          {showsHistory && revisionCount > 0 && (
            <>
              <Badge appearance="soft" tone="copper">
                {T.correctedChip}
              </Badge>
              <Button variant="secondary" size="sm" onClick={() => setIsHistoryOpen(true)}>
                {correctionHistoryLabel(revisionCount)}
              </Button>
            </>
          )}
          {canCorrect && !isEditing && (
            <Button variant="secondary" size="sm" className="ms-auto" onClick={() => setIsEditing(true)}>
              {T.correctAction}
            </Button>
          )}
        </div>
      )}

      {isHistoryOpen && <CorrectionHistorySheet visitId={visitId} onDismiss={() => setIsHistoryOpen(false)} />}
    </>
  );
}

/** "تعديل نموذج الزيارة": the two fields from the stored text, the reason, save and cancel. */
function CorrectionForm({
  visitId,
  stored,
  asksPregnancy,
  vitals,
  onDone,
}: {
  visitId: string;
  stored: VisitFormFieldValues;
  asksPregnancy: boolean;
  vitals: VisitVitals;
  onDone: () => void;
}) {
  const [values, setValues] = useState<VisitFormFieldValues>(stored);
  const [vitalInputs, setVitalInputs] = useState(() => vitalInputValues(vitals));
  const [vitalErrors, setVitalErrors] = useState<Partial<Record<VitalField, string>>>({});
  const [reason, setReason] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setIsSaving(true);
    setError(null);
    try {
      const correctedVitals = {} as VisitVitals;
      const errors: Partial<Record<VitalField, string>> = {};
      for (const field of VITAL_FIELDS) {
        try { correctedVitals[field] = parseVital(field, vitalInputs[field]); }
        catch (problem) { errors[field] = (problem as Error).message; }
      }
      if (Object.keys(errors).length) {
        setVitalErrors(errors);
        return;
      }
      await correctVisitForm(db, visitId, values, reason, correctedVitals);
      onDone();
    } catch (caught) {
      setError(correctionErrorMessage(caught));
    } finally {
      setIsSaving(false);
    }
  }

  return (
    <form
      data-support-write
      aria-label={T.formTitle}
      onSubmit={(event) => void handleSubmit(event)}
      className="flex flex-col gap-3 rounded-control border border-copper-line bg-card p-3"
      noValidate
    >
      <p className="text-xs font-bold text-copper-ink">{T.formTitle}</p>
      <VitalInputs idPrefix="visit-correction-vital" values={vitalInputs} errors={vitalErrors}
        onChange={(field, value) => {
          setVitalInputs((previous) => ({ ...previous, [field]: value }));
          setVitalErrors((previous) => ({ ...previous, [field]: undefined }));
        }} />
      {(asksPregnancy || stored.pregnancy) && (
        <div className="flex flex-col gap-[5px]">
          <span className="text-[11px] font-bold tracking-[0.02em] text-muted">{W.pregnancyLabel}</span>
          <ToggleGroup
            variant="chip"
            label={W.pregnancyLabel}
            value={values.pregnancy ?? ""}
            onChange={(answer) => setValues((prev) => ({ ...prev, pregnancy: answer }))}
            options={[
              { value: Pregnancy.Yes, label: W.pregnancyYes },
              { value: Pregnancy.No, label: W.pregnancyNo },
              { value: Pregnancy.Unknown, label: W.pregnancyUnknown },
            ]}
          />
        </div>
      )}
      {FIELDS.map((field) => (
        <Field key={field.key} id={`visit-correction-${field.key}`} label={field.label}>
          <TextArea
            value={values[field.key] ?? ""}
            placeholder={field.placeholder}
            onChange={(event) => {
              const value = event.target.value;
              setValues((prev) => ({ ...prev, [field.key]: value }));
            }}
          />
        </Field>
      ))}
      <Field id="visit-correction-reason" label={T.reasonLabel}>
        <TextArea
          value={reason}
          placeholder={T.reasonPlaceholder}
          onChange={(event) => setReason(event.target.value)}
        />
      </Field>
      {error && (
        <p role="alert" className="text-[12.5px] font-semibold text-danger">
          {error}
        </p>
      )}
      <div className="flex gap-2">
        <Button type="submit" variant="primary" size="sm" className="flex-1" disabled={isSaving}>
          {T.save}
        </Button>
        <Button variant="secondary" size="sm" disabled={isSaving} onClick={onDone}>
          {T.cancel}
        </Button>
      </div>
    </form>
  );
}
