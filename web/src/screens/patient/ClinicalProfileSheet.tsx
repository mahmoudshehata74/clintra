import { useState, type FormEvent } from "react";
import Ltr from "../../components/Ltr";
import Button from "../../components/ui/Button";
import Field, { TextInput } from "../../components/ui/Field";
import { SheetPanelBody, SheetPanelFoot } from "../../components/ui/SheetPanel";
import ToggleChip from "../../components/ui/ToggleChip";
import { ClinicalProfileError, saveClinicalProfile } from "../../db/clinicalProfiles";
import { db } from "../../db/database";
import type { PatientClinicalProfile, ProfileMedication } from "../../db/types";
import Sheet from "../day/Sheet";
import SheetHeader from "../day/SheetHeader";
import { clinicalProfileStrings as C } from "./strings";

interface ClinicalProfileSheetProps {
  patientId: string;
  profile: PatientClinicalProfile | undefined;
  onDismiss: () => void;
}

function errorLine(error: unknown): string {
  switch (error instanceof Error ? error.message : "") {
    case ClinicalProfileError.AllergiesConflict:
      return C.errorConflict;
    case ClinicalProfileError.TooMany:
      return C.errorTooMany;
    case ClinicalProfileError.TooLong:
      return C.errorTooLong;
    case ClinicalProfileError.NotPractitioner:
      return C.errorNotPractitioner;
    case ClinicalProfileError.Stale:
      return C.errorStale;
    default:
      return C.errorFailed;
  }
}

/** A list of short entries, each with "شيل", and a field to add one. */
function EntryList({
  label,
  idPrefix,
  placeholder,
  entries,
  onChange,
  draft,
  onDraftChange,
  disabled = false,
}: {
  label: string;
  idPrefix: string;
  placeholder: string;
  entries: string[];
  onChange: (entries: string[]) => void;
  /** What is typed and not yet added: the sheet's save adds it too. */
  draft: string;
  onDraftChange: (draft: string) => void;
  disabled?: boolean;
}) {
  const setDraft = onDraftChange;
  function add() {
    if (draft.trim() !== "") {
      onChange([...entries, draft.trim()]);
      setDraft("");
    }
  }
  return (
    <div className="flex flex-col gap-2">
      <Field label={label} id={`${idPrefix}-new`}>
        <TextInput
          value={draft}
          placeholder={placeholder}
          disabled={disabled}
          onChange={(event) => setDraft(event.target.value)}
          onKeyDown={(event) => {
            if (event.key === "Enter") {
              event.preventDefault();
              add();
            }
          }}
        />
      </Field>
      <div className="flex flex-wrap gap-1.5">
        <Button variant="secondary" size="sm" className="min-h-11" disabled={disabled || draft.trim() === ""} onClick={add}>
          {C.add}
        </Button>
        {entries.map((entry, index) => (
          <Button
            key={`${entry}-${index}`}
            variant="plain"
            size="sm"
            className="min-h-11"
            aria-label={`${C.remove} ${entry}`}
            onClick={() => onChange(entries.filter((_, at) => at !== index))}
          >
            {entry} ×
          </Button>
        ))}
      </div>
    </div>
  );
}

/**
 * "عدّل" from the clinical strip: allergies (or "مفيش حساسية معروفة"),
 * chronic conditions and current medications (name and dose), saved
 * together (db/clinicalProfiles.ts).
 */
export default function ClinicalProfileSheet({ patientId, profile, onDismiss }: ClinicalProfileSheetProps) {
  const [allergies, setAllergies] = useState<string[]>(profile?.allergies ?? []);
  const [allergyDraft, setAllergyDraft] = useState("");
  const [conditionDraft, setConditionDraft] = useState("");
  const [noneKnown, setNoneKnown] = useState(profile?.no_known_allergies ?? false);
  const [conditions, setConditions] = useState<string[]>(profile?.chronic_conditions ?? []);
  const [medications, setMedications] = useState<ProfileMedication[]>(profile?.current_medications ?? []);
  const [medName, setMedName] = useState("");
  const [medDose, setMedDose] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);

  async function save(event: FormEvent) {
    event.preventDefault();
    setError(null);
    setIsSaving(true);
    try {
      // An entry typed and not yet added with "أضف" is saved too, never dropped.
      const typedMedication = medName.trim() === "" ? [] : [{ name: medName, dose: medDose.trim() === "" ? null : medDose }];
      await saveClinicalProfile(
        db,
        patientId,
        {
          allergies: [...allergies, allergyDraft],
          noKnownAllergies: noneKnown,
          chronicConditions: [...conditions, conditionDraft],
          medications: [...medications, ...typedMedication],
        },
        profile?.rev ?? null,
      );
      onDismiss();
    } catch (caught) {
      setError(errorLine(caught));
    } finally {
      setIsSaving(false);
    }
  }

  function addMedication() {
    if (medName.trim() !== "") {
      setMedications([...medications, { name: medName.trim(), dose: medDose.trim() === "" ? null : medDose.trim() }]);
      setMedName("");
      setMedDose("");
    }
  }

  return (
    <Sheet onDismiss={onDismiss}>
      <SheetHeader title={C.sheetTitle} onDismiss={onDismiss} />
      <form data-support-write noValidate onSubmit={(event) => void save(event)} className="contents">
        <SheetPanelBody>
          <EntryList
            label={C.allergiesLabel}
            idPrefix="profile-allergy"
            placeholder={C.allergyPlaceholder}
            entries={allergies}
            onChange={setAllergies}
            draft={allergyDraft}
            onDraftChange={setAllergyDraft}
            disabled={noneKnown}
          />
          <div>
            <ToggleChip variant="chip" pressed={noneKnown} disabled={allergies.length > 0} onClick={() => setNoneKnown((value) => !value)}>
              {C.noneKnownToggle}
            </ToggleChip>
          </div>
          <EntryList label={C.conditionsLabel} idPrefix="profile-condition" placeholder={C.conditionPlaceholder} entries={conditions} onChange={setConditions} draft={conditionDraft} onDraftChange={setConditionDraft} />
          <div className="flex flex-col gap-2">
            <div className="grid grid-cols-1 gap-2 min-[420px]:grid-cols-2">
              <Field label={C.medicationsLabel} id="profile-medication-name">
                <TextInput
                  dir="ltr"
                  value={medName}
                  placeholder={C.medicationNamePlaceholder}
                  onChange={(event) => setMedName(event.target.value)}
                  onKeyDown={(event) => {
                    if (event.key === "Enter") {
                      event.preventDefault();
                      addMedication();
                    }
                  }}
                />
              </Field>
              <Field label={C.medicationDosePlaceholder} id="profile-medication-dose">
                <TextInput
                  value={medDose}
                  placeholder={C.medicationDosePlaceholder}
                  onChange={(event) => setMedDose(event.target.value)}
                  onKeyDown={(event) => {
                    if (event.key === "Enter") {
                      event.preventDefault();
                      addMedication();
                    }
                  }}
                />
              </Field>
            </div>
            <div className="flex flex-wrap gap-1.5">
              <Button variant="secondary" size="sm" className="min-h-11" disabled={medName.trim() === ""} onClick={addMedication}>
                {C.add}
              </Button>
              {medications.map((medication, index) => (
                <Button
                  key={`${medication.name}-${index}`}
                  variant="plain"
                  size="sm"
                  className="min-h-11"
                  aria-label={`${C.remove} ${medication.name}`}
                  onClick={() => setMedications(medications.filter((_, at) => at !== index))}
                >
                  <Ltr>{medication.dose ? `${medication.name} (${medication.dose})` : medication.name}</Ltr> ×
                </Button>
              ))}
            </div>
          </div>
          {error && (
            <p role="alert" className="text-[12.5px] text-danger">
              {error}
            </p>
          )}
        </SheetPanelBody>
        <SheetPanelFoot>
          <Button type="submit" variant="primary" disabled={isSaving}>
            {C.save}
          </Button>
          <Button variant="secondary" onClick={onDismiss}>
            {C.cancel}
          </Button>
        </SheetPanelFoot>
      </form>
    </Sheet>
  );
}
