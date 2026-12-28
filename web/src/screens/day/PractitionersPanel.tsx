import { useState } from "react";
import Ltr from "../../components/Ltr";
import Button from "../../components/ui/Button";
import Field, { SelectInput, TextInput } from "../../components/ui/Field";
import { listClinicForms } from "../../db/clinicForms";
import { db } from "../../db/database";
import { PractitionerProfileError, setPractitionerForm, updatePractitionerProfile } from "../../db/practitioners";
import type { Practitioner, SpecialtyTemplate } from "../../db/types";
import { GENERAL_SPECIALTY_KEY } from "../../domain/specialtyTemplate";
import { formBuilderStrings as FB } from "./formBuilderStrings";
import { useLiveQuery } from "../../db/useLiveQuery";
import { practitionerTitleOf, syndicateNumberOf } from "../../domain/practitionerProfile";
import { SetBody, SetList, SetRow } from "./SettingsLayout";
import { dayScreenStrings as T } from "./strings";
import { useGuardedActingMembership } from "../../auth/useActingMembership";
import { Role } from "../../domain/role";

/**
 * The "الأطباء" settings tab: one row per practitioner of the org — name,
 * title, and "رقم النقابة N" or "من غير رقم نقابة" — each with "تعديل"
 * opening an inline form (the shared Field/TextInput) that applies on
 * "حفظ" only, the pattern StaffPanel's rows use. There is no prototype
 * screen for it: the settings layout (`.set-row` in a `.set-list`) and the
 * shared components only. Practitioners are created by provisioning, so
 * there is no add action. Owner-only, like the whole settings sheet; the
 * writer refuses anyone else too (db/practitioners.ts).
 */
export default function PractitionersPanel({ orgId }: { orgId: string }) {
  const actor = useGuardedActingMembership();
  const practitioners =
    useLiveQuery<Practitioner[]>(async () => {
      const rows = (await db.practitioners.toArray()).filter((practitioner) => practitioner.org_id === orgId);
      return rows.sort((a, b) => a.full_name.localeCompare(b.full_name, "ar"));
    }, [orgId]) ?? [];
  // The forms a doctor can be given: "general" (no specialty form) first, then
  // the system ones and the clinic's own (db/clinicForms.ts).
  const forms =
    useLiveQuery<SpecialtyTemplate[]>(async () => {
      const general = (await db.specialty_templates.toArray()).filter((template) => template.key === GENERAL_SPECIALTY_KEY);
      return [...general, ...(await listClinicForms(db, orgId)).map((row) => row.template)];
    }, [orgId]) ?? [];

  return (
    <SetBody>
      <SetList>
        {practitioners.map((practitioner) => (
          <PractitionerRow key={practitioner.id} practitioner={practitioner} forms={forms} canChooseForm={actor?.role === Role.Owner} />
        ))}
      </SetList>
      {actor?.role === Role.Owner && (
        <p className="mt-3 text-[12.5px] text-muted">لإضافة طبيب جديد كلّم فريق كلينترا</p>
      )}
    </SetBody>
  );
}

type FormField = "name" | "syndicate";

function errorMessageFor(caught: unknown): { field: FormField | null; message: string } {
  const code = caught instanceof Error ? caught.message : "";
  switch (code) {
    case PractitionerProfileError.NameRequired:
      return { field: "name", message: T.practitionerNameRequiredError };
    case PractitionerProfileError.SyndicateNumberTooLong:
      return { field: "syndicate", message: T.practitionerSyndicateTooLongError };
    default:
      return { field: null, message: T.practitionerSaveFailedError };
  }
}

function PractitionerRow({ practitioner, forms, canChooseForm }: { practitioner: Practitioner; forms: SpecialtyTemplate[]; canChooseForm: boolean }) {
  const [editing, setEditing] = useState(false);
  const [fullName, setFullName] = useState("");
  const [title, setTitle] = useState("");
  const [syndicateNumber, setSyndicateNumber] = useState("");
  const [isSaving, setIsSaving] = useState(false);
  const [error, setError] = useState<{ field: FormField | null; message: string } | null>(null);

  const shownTitle = practitionerTitleOf(practitioner.title);
  const shownSyndicateNumber = syndicateNumberOf(practitioner.syndicate_number);
  const idPrefix = `practitioner-${practitioner.id}`;

  function startEditing() {
    setFullName(practitioner.full_name);
    setTitle(shownTitle ?? "");
    setSyndicateNumber(shownSyndicateNumber ?? "");
    setError(null);
    setEditing(true);
  }

  async function save() {
    setIsSaving(true);
    try {
      await updatePractitionerProfile(db, practitioner.id, {
        full_name: fullName,
        title,
        syndicate_number: syndicateNumber,
      });
      setEditing(false);
    } catch (caught) {
      setError(errorMessageFor(caught));
    } finally {
      setIsSaving(false);
    }
  }

  const editor = editing ? (
    <div className="flex flex-col gap-3">
      <Field
        label={T.practitionerNameLabel}
        id={`${idPrefix}-name`}
        error={error?.field === "name" ? error.message : undefined}
      >
        <TextInput
          type="text"
          value={fullName}
          onChange={(e) => {
            setFullName(e.target.value);
            setError(null);
          }}
        />
      </Field>
      <Field label={T.practitionerTitleLabel} id={`${idPrefix}-title`}>
        <TextInput
          type="text"
          placeholder={T.practitionerTitlePlaceholder}
          value={title}
          onChange={(e) => setTitle(e.target.value)}
        />
      </Field>
      <Field
        label={T.practitionerSyndicateLabel}
        id={`${idPrefix}-syndicate`}
        error={error?.field === "syndicate" ? error.message : undefined}
      >
        <TextInput
          type="text"
          dir="ltr"
          variant="mono"
          value={syndicateNumber}
          onChange={(e) => {
            setSyndicateNumber(e.target.value);
            setError(null);
          }}
        />
      </Field>
      {error?.field === null && (
        <p role="alert" className="text-[12.5px] text-danger">
          {error.message}
        </p>
      )}
      <div className="flex gap-2">
        <Button variant="primary" size="sm" className="flex-1" disabled={isSaving} onClick={() => void save()}>
          {T.settingsSaveAction}
        </Button>
        <Button variant="secondary" size="sm" disabled={isSaving} onClick={() => setEditing(false)}>
          {T.settingsCancelAction}
        </Button>
      </div>
    </div>
  ) : undefined;

  return (
    <SetRow layout="practitioner" muted={!practitioner.is_active} editor={editor}>
      <div className="min-w-0">
        <p className="text-[13.5px] font-semibold text-text">
          {practitioner.full_name}
          {/* The space is load-bearing: with none, Chrome joins the name's
              last letter to the title's first across the element boundary. */}{" "}
          {shownTitle && <span className="ms-1 text-[11px] font-medium text-muted">{shownTitle}</span>}
        </p>
        {shownSyndicateNumber ? (
          <p className="mt-0.5 text-[11.5px] text-muted">
            {T.practitionerSyndicatePrefix} <Ltr className="font-mono">{shownSyndicateNumber}</Ltr>
          </p>
        ) : (
          <p className="mt-0.5 text-[11.5px] text-muted">{T.practitionerNoSyndicate}</p>
        )}
      </div>
      {!editing && (
        <Button variant="outline" onClick={startEditing}>
          {T.hoursEditAction}
        </Button>
      )}
      {canChooseForm && forms.length > 1 && <PractitionerFormChoice practitioner={practitioner} forms={forms} />}
    </SetRow>
  );
}

/**
 * "نموذج الكشف": which specialty form the doctor fills under the diagnosis
 * (P6), applied on the change — an ordinary queued write, offline too. A
 * form archived since stays shown as the current choice until another is
 * picked.
 */
function PractitionerFormChoice({ practitioner, forms }: { practitioner: Practitioner; forms: SpecialtyTemplate[] }) {
  const [line, setLine] = useState<{ text: string; error: boolean } | null>(null);
  const id = `practitioner-${practitioner.id}-form`;
  const shown = forms.some((form) => form.id === practitioner.specialty_id) ? forms : [...forms, { id: practitioner.specialty_id, name: "—" } as SpecialtyTemplate];

  async function choose(templateId: string) {
    try {
      const changed = await setPractitionerForm(db, practitioner.id, templateId);
      setLine(changed === null ? null : { text: FB.doctorFormSaved, error: false });
    } catch {
      setLine({ text: T.practitionerSaveFailedError, error: true });
    }
  }

  return (
    <div className="col-span-full flex flex-col gap-1">
      <Field id={id} label={FB.doctorFormLabel}>
        <SelectInput value={practitioner.specialty_id} onChange={(event) => void choose(event.target.value)}>
          {shown.map((form) => (
            <option key={form.id} value={form.id}>
              {form.key === GENERAL_SPECIALTY_KEY ? FB.doctorFormGeneral : form.name}
            </option>
          ))}
        </SelectInput>
      </Field>
      {line && (
        <p role={line.error ? "alert" : "status"} className={`text-[12.5px] ${line.error ? "text-danger" : "text-muted"}`}>
          {line.text}
        </p>
      )}
    </div>
  );
}
