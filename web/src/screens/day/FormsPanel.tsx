import { useState } from "react";
import Ltr from "../../components/Ltr";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Field, { SelectInput, TextArea, TextInput } from "../../components/ui/Field";
import ToggleChip from "../../components/ui/ToggleChip";
import {
  archiveClinicForm,
  clearFormDraft,
  listClinicForms,
  loadFormDraft,
  newFormDraftIds,
  publishClinicForm,
  saveFormDraft,
  type ClinicFormRow,
} from "../../db/clinicForms";
import { db } from "../../db/database";
import type { Practitioner } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";
import {
  BUILDER_FIELD_TYPES,
  draftProblem,
  moveField,
  newField,
  newFieldKey,
  parseOptions,
  usedKeys,
  draftSchema,
  type BuilderFieldType,
  type FormDraft,
} from "../../domain/formBuilder";
import { FieldType, type FormField, type FormSchemaV2 } from "../../domain/formSchema";
import { id } from "../../domain/id";
import { resolveFormsServer } from "../../sync/formsServer";
import { useOnlineStatus } from "../../sync/useOnlineStatus";
import SpecialtyForm from "../visit/SpecialtyForm";
import { specialtyFormStrings } from "../visit/strings";
import { withDoctorPrefix } from "./doctorName";
import { DRAFT_PROBLEM_LINES, FIELD_TYPE_LABELS, formBuilderStrings as T, PUBLISH_FAILURE_LINES } from "./formBuilderStrings";
import { SetBody, SetList, SettingsFooter } from "./SettingsLayout";

interface FormsData {
  forms: ClinicFormRow[];
  practitioners: Practitioner[];
}

type Open = { kind: "edit"; templateId: string } | { kind: "view"; templateId: string } | null;

/**
 * الإعدادات ← النماذج (screen 28, docs/design-phase-2-4.md's P6), owner
 * only like the whole sheet: the forms a doctor can be given — the system
 * ones, to look at, and the clinic's own, to edit, publish online and
 * archive — and the builder.
 */
export default function FormsPanel({ orgId }: { orgId: string }) {
  const [open, setOpen] = useState<Open>(null);
  const data = useLiveQuery<FormsData>(async () => {
    const [forms, practitioners] = await Promise.all([listClinicForms(db, orgId), db.practitioners.toArray()]);
    return { forms, practitioners: practitioners.filter((row) => row.org_id === orgId && row.is_active) };
  }, [orgId]);
  if (!data) {
    return null;
  }

  if (open) {
    const form = data.forms.find((row) => row.template.id === open.templateId) ?? null;
    return (
      <FormBuilder
        key={open.templateId}
        orgId={orgId}
        templateId={open.templateId}
        form={form}
        readOnly={open.kind === "view"}
        practitioners={data.practitioners}
        onClose={() => setOpen(null)}
      />
    );
  }

  const known = new Set(data.forms.map((row) => row.template.id));
  const drafts = newFormDraftIds(known).map((draftId) => loadFormDraft(draftId)).filter((draft): draft is FormDraft => draft !== null);
  const doctorNames = (ids: readonly string[]) =>
    ids.map((doctorId) => data.practitioners.find((row) => row.id === doctorId)).filter(Boolean).map((row) => withDoctorPrefix(row!.full_name)).join("، ");

  return (
    <SetBody>
      <SetList>
        {data.forms.map((row) => (
          <FormListRow
            key={row.template.id}
            row={row}
            usedBy={doctorNames(row.practitionerIds)}
            onOpen={() => setOpen({ kind: row.isSystem ? "view" : "edit", templateId: row.template.id })}
          />
        ))}
        {drafts.map((draft) => (
          <li key={draft.templateId} className="grid grid-cols-[1fr_auto] items-center gap-3 rounded-card border border-dashed border-rule bg-card px-3.5 py-3">
            <div className="min-w-0">
              <p className="text-[13.5px] font-semibold text-text">
                {draft.name.trim() || T.untitled} <Badge appearance="dashed" tone="copper">{T.draftBadge}</Badge>
              </p>
            </div>
            <Button variant="outline" onClick={() => setOpen({ kind: "edit", templateId: draft.templateId })}>
              {T.edit}
            </Button>
          </li>
        ))}
      </SetList>
      <div className="mt-3 flex flex-col gap-2">
        <Button variant="dashed" className="min-h-11" onClick={() => setOpen({ kind: "edit", templateId: id() })}>
          {T.newForm}
        </Button>
        <p className="text-[12.5px] text-muted">{T.systemNote}</p>
      </div>
    </SetBody>
  );
}

function FormListRow({ row, usedBy, onOpen }: { row: ClinicFormRow; usedBy: string; onOpen: () => void }) {
  const [confirming, setConfirming] = useState(false);
  const [line, setLine] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const online = useOnlineStatus();

  async function archive() {
    setBusy(true);
    try {
      const result = await archiveClinicForm(db, await resolveFormsServer(db, row.template.org_id ?? ""), row.template.id, online);
      setLine(result.ok ? null : PUBLISH_FAILURE_LINES[result.reason]);
      setConfirming(false);
    } finally {
      setBusy(false);
    }
  }

  return (
    <li className="grid grid-cols-[1fr_auto] items-center gap-3 rounded-card border border-rule bg-card px-3.5 py-3">
      <div className="min-w-0">
        <p className="text-[13.5px] font-semibold text-text">
          {row.template.name} <Badge appearance="soft" tone={row.isSystem ? "neutral" : "green"}>{row.isSystem ? T.systemBadge : T.clinicBadge}</Badge>
        </p>
        <p className="mt-0.5 text-[11.5px] text-muted">
          {row.current && (
            <>
              {T.versionWord} <Ltr>{row.current.version}</Ltr>
              {" · "}
            </>
          )}
          {usedBy ? `${T.usedBy} ${usedBy}` : T.usedByNone}
        </p>
      </div>
      <div className="flex flex-wrap justify-end gap-1.5">
        <Button variant="outline" onClick={onOpen}>
          {row.isSystem ? T.view : T.edit}
        </Button>
        {!row.isSystem && !confirming && (
          <Button variant="plain" size="sm" className="min-h-11" onClick={() => setConfirming(true)}>
            {T.archive}
          </Button>
        )}
      </div>
      {confirming && (
        <div className="col-span-full flex flex-col gap-2 border-t border-hair pt-3">
          <p className="text-[12.5px] text-text">{T.archiveConfirm}</p>
          <div className="flex gap-2">
            <Button variant="danger" size="sm" className="min-h-11" disabled={busy} onClick={() => void archive()}>
              {T.archiveAction}
            </Button>
            <Button variant="secondary" size="sm" className="min-h-11" disabled={busy} onClick={() => setConfirming(false)}>
              {T.cancel}
            </Button>
          </div>
        </div>
      )}
      {line && (
        <p role="alert" className="col-span-full text-[12.5px] text-danger">
          {line}
        </p>
      )}
    </li>
  );
}

/** "اختيار واحد · دهنية، جافة" / "مقياس 0 – 10 · بيتقارن بالزيارة اللي فاتت": a field's row under its name. */
function fieldSummary(field: FormField): string {
  const parts: string[] = [FIELD_TYPE_LABELS[field.type]];
  if ((field.type === FieldType.Choice || field.type === FieldType.Multi) && field.options?.length) {
    parts.push(field.options.join("، "));
  }
  if ((field.type === FieldType.Number || field.type === FieldType.Measures) && field.min !== undefined && field.max !== undefined) {
    parts.push(`${field.min} – ${field.max}${field.unit ? ` ${field.unit}` : ""}`);
  }
  if (field.compare) {
    parts.push(T.compareLabel);
  }
  return parts.join(" · ");
}

interface FormBuilderProps {
  orgId: string;
  templateId: string;
  form: ClinicFormRow | null;
  readOnly: boolean;
  practitioners: Practitioner[];
  onClose: () => void;
}

/**
 * The builder (screen 28): name, the doctors it shows for, the fields in
 * order (▲ ▼, عدّل, شيل, ＋ ضيف حقل), the real renderer's preview, and the
 * run row — "انشر الإصدار N" (online only) and "احفظ مسودة" (this device).
 * A field's type is fixed once a published version has it: its key keeps
 * its type in every version (the server refuses otherwise).
 */
function FormBuilder({ orgId, templateId, form, readOnly, practitioners, onClose }: FormBuilderProps) {
  const online = useOnlineStatus();
  const [draft, setDraft] = useState<FormDraft>(
    () =>
      loadFormDraft(templateId) ?? {
        templateId,
        name: form?.template.name ?? "",
        fields: ((form?.current?.schema as FormSchemaV2 | undefined)?.fields ?? []).map((field) => ({ ...field })),
        practitionerIds: form?.practitionerIds ?? [],
      },
  );
  const [editing, setEditing] = useState<string | null>(null);
  const [line, setLine] = useState<{ text: string; error: boolean } | null>(null);
  const [busy, setBusy] = useState(false);
  const publishedKeys = usedKeys((form?.versions ?? []).map((version) => version.schema), []);
  const nextVersion = (form?.versions.reduce((last, version) => Math.max(last, version.version), 0) ?? 0) + 1;
  const problem = draftProblem(draft);
  const isSystem = form?.isSystem ?? false;
  const shownSchema: FormSchemaV2 = isSystem ? (form?.current?.schema as FormSchemaV2) : draftSchema(draft);

  function update(change: Partial<FormDraft>) {
    setDraft((before) => ({ ...before, ...change }));
    setLine(null);
  }

  function updateField(key: string, change: Partial<FormField>) {
    update({ fields: draft.fields.map((field) => (field.key === key ? { ...field, ...change } : field)) });
  }

  function addField() {
    const key = newFieldKey(usedKeys((form?.versions ?? []).map((version) => version.schema), draft.fields));
    update({ fields: [...draft.fields, newField(FieldType.Text, "", key)] });
    setEditing(key);
  }

  async function publish() {
    setBusy(true);
    try {
      const result = await publishClinicForm(db, await resolveFormsServer(db, orgId), draft, online);
      if (!result.ok) {
        const text = result.reason in DRAFT_PROBLEM_LINES
          ? DRAFT_PROBLEM_LINES[result.reason as keyof typeof DRAFT_PROBLEM_LINES]
          : PUBLISH_FAILURE_LINES[result.reason as keyof typeof PUBLISH_FAILURE_LINES];
        setLine({ text, error: true });
        return;
      }
      clearFormDraft(templateId);
      onClose();
    } finally {
      setBusy(false);
    }
  }

  const heading = draft.name.trim() || form?.template.name || T.untitled;

  return (
    <>
      <div className="flex items-center gap-2 border-b border-hair px-[18px] py-3">
        <h3 className="flex-1 text-[15px] font-bold text-text">{heading}</h3>
        <Badge appearance="soft" tone="copper">{isSystem ? T.systemBadge : `${T.draftBadge} · ${T.versionWord} ${nextVersion}`}</Badge>
        <Button variant="secondary" size="sm" className="min-h-11" onClick={onClose}>
          {T.close}
        </Button>
      </div>
      <div className="grid gap-4 p-[18px] min-[761px]:grid-cols-[1fr_minmax(0,340px)]">
        <div className="flex min-w-0 flex-col gap-3">
          {isSystem ? (
            <p className="text-[12.5px] text-muted">{T.systemNote}</p>
          ) : (
            <>
              <Field id={`form-${templateId}-name`} label={T.nameLabel}>
                <TextInput value={draft.name} maxLength={80} disabled={readOnly} onChange={(event) => update({ name: event.target.value })} />
              </Field>
              <div className="flex flex-col gap-1">
                <span id={`form-${templateId}-doctors`} className="text-xs font-bold text-muted">{T.usedBy}</span>
                <div role="group" aria-labelledby={`form-${templateId}-doctors`} className="flex flex-wrap gap-1.5">
                  {practitioners.map((doctor) => (
                    <ToggleChip
                      key={doctor.id}
                      variant="chip"
                      pressed={draft.practitionerIds.includes(doctor.id)}
                      onClick={() =>
                        update({
                          practitionerIds: draft.practitionerIds.includes(doctor.id)
                            ? draft.practitionerIds.filter((other) => other !== doctor.id)
                            : [...draft.practitionerIds, doctor.id],
                        })
                      }
                    >
                      {withDoctorPrefix(doctor.full_name)}
                    </ToggleChip>
                  ))}
                </div>
              </div>
              <div className="text-xs font-bold text-muted">{T.fieldsHeading}</div>
              <ol className="flex flex-col gap-2">
                {draft.fields.map((field, index) => (
                  <li key={field.key} className="rounded-card border border-rule bg-card px-3 py-2">
                    <div className="flex items-center gap-2">
                      <span className="flex flex-col gap-0.5">
                        <Button variant="plain" size="sm" className="min-h-11 min-w-11" aria-label={`${T.moveUp} ${field.label}`} disabled={index === 0}
                          onClick={() => update({ fields: moveField(draft.fields, index, -1) })}>
                          ▲
                        </Button>
                        <Button variant="plain" size="sm" className="min-h-11 min-w-11" aria-label={`${T.moveDown} ${field.label}`} disabled={index === draft.fields.length - 1}
                          onClick={() => update({ fields: moveField(draft.fields, index, 1) })}>
                          ▼
                        </Button>
                      </span>
                      <div className="min-w-0 flex-1">
                        <p className="text-[13.5px] font-semibold text-text">{field.label || T.fieldLabel}</p>
                        <p className="text-[11.5px] text-muted">{fieldSummary(field)}</p>
                      </div>
                      <Button variant="plain" size="sm" className="min-h-11" aria-label={`${T.editField} ${field.label}`}
                        onClick={() => setEditing(editing === field.key ? null : field.key)}>
                        {editing === field.key ? T.doneField : T.editField}
                      </Button>
                      <Button variant="danger" size="sm" className="min-h-11" aria-label={`${T.removeField} ${field.label}`}
                        onClick={() => update({ fields: draft.fields.filter((other) => other.key !== field.key) })}>
                        {T.removeField}
                      </Button>
                    </div>
                    {editing === field.key && (
                      <FieldEditor field={field} typeFixed={publishedKeys.has(field.key)} onChange={(change) => updateField(field.key, change)} />
                    )}
                  </li>
                ))}
              </ol>
              <Button variant="dashed" className="min-h-11" onClick={addField}>
                {T.addField}
              </Button>
              <p className="text-[12.5px] text-muted">{T.typesNote}</p>
            </>
          )}
        </div>
        {/* `.visit-aside`: the real renderer, nothing saved. */}
        <div className="flex min-w-0 flex-col gap-2 rounded-card bg-field p-3">
          <div className="text-xs font-bold text-muted">{T.previewHeading}</div>
          {shownSchema && shownSchema.fields.length > 0 && (
            <SpecialtyForm
              idPrefix={`preview-${templateId}`}
              heading={heading}
              schema={shownSchema}
              stored={{}}
              earlier={{}}
              unitWord={specialtyFormStrings.visitWord}
            />
          )}
        </div>
      </div>
      {!isSystem && (
        <SettingsFooter count={line?.text ?? (online ? T.oldVisitsNote : T.needsConnection)}>
          <Button variant="primary" disabled={busy || !online || problem !== null} onClick={() => void publish()}>
            {T.publish} <Ltr>{nextVersion}</Ltr>
          </Button>
          <Button
            variant="secondary"
            disabled={busy}
            onClick={() => setLine(saveFormDraft(draft) ? { text: T.draftSaved, error: false } : { text: T.draftNotSaved, error: true })}
          >
            {T.saveDraft}
          </Button>
          {problem !== null && (
            <p role="status" className="basis-full text-[12.5px] text-danger">
              {DRAFT_PROBLEM_LINES[problem]}
            </p>
          )}
        </SettingsFooter>
      )}
    </>
  );
}

/** One field's settings: its name, its type (fixed once published), and what that type takes. */
function FieldEditor({ field, typeFixed, onChange }: { field: FormField; typeFixed: boolean; onChange: (change: Partial<FormField>) => void }) {
  const [optionsText, setOptionsText] = useState((field.options ?? []).join("\n"));
  const [rowsText, setRowsText] = useState((field.rows ?? []).map((row) => row.label).join("\n"));
  const prefix = `field-${field.key}`;
  const numberOrUndefined = (text: string) => (text.trim() === "" || !Number.isFinite(Number(text)) ? undefined : Number(text));

  return (
    <div className="mt-2 flex flex-col gap-3 border-t border-hair pt-3">
      <Field id={`${prefix}-label`} label={T.fieldLabel}>
        <TextInput value={field.label} maxLength={80} onChange={(event) => onChange({ label: event.target.value })} />
      </Field>
      <Field id={`${prefix}-type`} label={T.fieldType}>
        <SelectInput
          value={field.type}
          disabled={typeFixed}
          onChange={(event) => {
            const type = event.target.value as BuilderFieldType;
            const fresh = newField(type, field.label, field.key);
            onChange({ ...fresh, options: fresh.options, min: fresh.min, max: fresh.max, rows: fresh.rows, unit: undefined, compare: undefined, lowerIsBetter: undefined });
            setOptionsText("");
            setRowsText("");
          }}
        >
          {BUILDER_FIELD_TYPES.map((type) => (
            <option key={type} value={type}>
              {FIELD_TYPE_LABELS[type]}
            </option>
          ))}
        </SelectInput>
      </Field>
      {(field.type === FieldType.Choice || field.type === FieldType.Multi) && (
        <Field id={`${prefix}-options`} label={T.optionsLabel} hint={T.optionsHint}>
          <TextArea
            value={optionsText}
            onChange={(event) => {
              setOptionsText(event.target.value);
              onChange({ options: parseOptions(event.target.value) });
            }}
          />
        </Field>
      )}
      {(field.type === FieldType.Number || field.type === FieldType.Measures) && (
        <div className="grid grid-cols-3 gap-2">
          <Field id={`${prefix}-min`} label={T.minLabel}>
            <TextInput inputMode="decimal" dir="ltr" defaultValue={field.min ?? ""} onChange={(event) => onChange({ min: numberOrUndefined(event.target.value) })} />
          </Field>
          <Field id={`${prefix}-max`} label={T.maxLabel}>
            <TextInput inputMode="decimal" dir="ltr" defaultValue={field.max ?? ""} onChange={(event) => onChange({ max: numberOrUndefined(event.target.value) })} />
          </Field>
          <Field id={`${prefix}-unit`} label={T.unitLabel}>
            <TextInput dir="ltr" maxLength={20} defaultValue={field.unit ?? ""} onChange={(event) => onChange({ unit: event.target.value.trim() || undefined })} />
          </Field>
        </div>
      )}
      {field.type === FieldType.Measures && (
        <Field id={`${prefix}-rows`} label={T.rowsLabel} hint={T.optionsHint}>
          <TextArea
            value={rowsText}
            onChange={(event) => {
              setRowsText(event.target.value);
              onChange({ rows: parseOptions(event.target.value).map((label) => ({ label, side: true })) });
            }}
          />
        </Field>
      )}
      {(field.type === FieldType.Number || field.type === FieldType.Scale || field.type === FieldType.Measures) && (
        <div className="flex flex-wrap gap-1.5">
          <ToggleChip variant="chip" pressed={field.compare === true} onClick={() => onChange({ compare: field.compare ? undefined : true })}>
            {T.compareLabel}
          </ToggleChip>
          <ToggleChip variant="chip" pressed={field.lowerIsBetter === true} onClick={() => onChange({ lowerIsBetter: field.lowerIsBetter ? undefined : true })}>
            {T.lowerBetterLabel}
          </ToggleChip>
        </div>
      )}
    </div>
  );
}
