import { useRef, useState, type FormEvent } from "react";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Field, { TextArea } from "../../components/ui/Field";
import { attemptSave } from "../../components/ui/attemptSave";
import { carePlanSessionLabelForVisit } from "../../db/carePlans";
import { db } from "../../db/database";
import { correctSpecialtyForm, earlierFormAnswers, findVisitSpecialtyForm, saveSpecialtyFormValue, SpecialtyFormError } from "../../db/specialtyForms";
import type { Visit } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";
import { VisitStatus } from "../../domain/visitStatus";
import SendMessageSheet from "../messages/SendMessageSheet";
import { correctionErrorMessage } from "./correctionModel";
import SpecialtyForm, { type EarlierAnswer } from "./SpecialtyForm";
import { specialtyFormStrings as F, visitCorrectionStrings as C } from "./strings";

/** The physiotherapy form's home exercises: what "ابعتها للمريض" sends (screen 27). */
const SEND_KEYS: Readonly<Record<string, ReadonlySet<string>>> = { physiotherapy: new Set(["home_exercises"]) };

interface VisitSpecialtyFormProps {
  visit: Visit;
  /** The visit's own practitioner on an open visit: the form saves as it is filled (the writer refuses anyone else). */
  canWrite: boolean;
  /** A completed visit the acting member may correct (db/visitCorrections.ts's canCorrectVisit). */
  canCorrect: boolean;
  /** The workspace's saves in flight, which "حفظ ومتابعة لاحقًا" and "إنهاء الكشف" wait for. */
  pendingSaves: Set<Promise<boolean>>;
}

/**
 * A visit's specialty form (docs/design-phase-2-4.md, P6; screens 26 and
 * 27), under the general form: its practitioner's form, if any, drawn by
 * SpecialtyForm with the patient's earlier answers for its compare lines and
 * the dental chart's start. Saved as it is filled while the visit is open;
 * once completed, read-only and changed only by a correction with a reason.
 */
export default function VisitSpecialtyForm({ visit, canWrite, canCorrect, pendingSaves }: VisitSpecialtyFormProps) {
  const [sending, setSending] = useState<string | null>(null);
  const [correcting, setCorrecting] = useState(false);
  // A typed value that does not fit holds "إنهاء الكشف" and "حفظ ومتابعة لاحقًا" back, as a failed save does,
  // until it is fixed: one settled-false entry per field in the workspace's pending saves.
  const held = useRef(new Map<string, Promise<boolean>>());
  const data = useLiveQuery(async () => {
    const form = await findVisitSpecialtyForm(db, visit);
    if (!form) {
      return null;
    }
    const [earlier, session] = await Promise.all([
      earlierFormAnswers(db, visit.patient_id, form.template.id, visit.visit_date, visit.id),
      carePlanSessionLabelForVisit(db, visit.id),
    ]);
    return { form, earlier, session };
  }, [visit]);
  if (!data) {
    return null;
  }

  const { form, earlier, session } = data;
  const stored = (form.row?.data as Record<string, unknown> | undefined) ?? {};
  const completed = visit.status === VisitStatus.Completed;
  const sendKeys = SEND_KEYS[form.template.key];
  const common = {
    idPrefix: `specialty-${visit.id}`,
    heading: form.template.name,
    schema: form.schema,
    earlier: earlier as Record<string, EarlierAnswer[]>,
    // What "في أول …" counts: a plan's sessions, else the form's own unit ("جلسة" for physiotherapy).
    unitWord: session ? F.session : form.template.unit_label || F.visitWord,
    badge: session,
    send: sendKeys ? { keys: sendKeys, onSend: (text: string) => setSending(text) } : undefined,
  };

  async function save(key: string, value: unknown): Promise<boolean> {
    const saving = attemptSave(() => saveSpecialtyFormValue(db, visit.id, key, value));
    pendingSaves.add(saving);
    const saved = await saving;
    pendingSaves.delete(saving);
    return saved;
  }

  return (
    <>
      {correcting ? (
        <SpecialtyCorrection visitId={visit.id} stored={stored} common={common} onDone={() => setCorrecting(false)} />
      ) : (
        <SpecialtyForm
          {...common}
          stored={stored}
          onSave={!completed && canWrite ? save : undefined}
          onValidity={(key, valid) => {
            const entry = held.current.get(key);
            if (valid && entry) {
              pendingSaves.delete(entry);
              held.current.delete(key);
            } else if (!valid && !entry) {
              const refused = Promise.resolve(false);
              held.current.set(key, refused);
              pendingSaves.add(refused);
            }
          }}
        />
      )}
      {completed && canCorrect && form.row && !correcting && (
        <div className="flex">
          <Button variant="secondary" size="sm" className="ms-auto min-h-11" onClick={() => setCorrecting(true)}>
            {C.correctAction} · {form.template.name}
          </Button>
        </div>
      )}
      {sending !== null && (
        <SendMessageSheet visitId={visit.id} start={{ templateKey: "custom", body: sending }} onDismiss={() => setSending(null)} />
      )}
    </>
  );
}

type CommonProps = Omit<Parameters<typeof SpecialtyForm>[0], "stored" | "onSave">;

/** The completed form opened for a correction: the answers as they stand, edited here, saved with a reason. */
function SpecialtyCorrection({ visitId, stored, common, onDone }: { visitId: string; stored: Record<string, unknown>; common: CommonProps; onDone: () => void }) {
  const [values, setValues] = useState<Record<string, unknown>>(stored);
  const [reason, setReason] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    setIsSaving(true);
    setError(null);
    try {
      await correctSpecialtyForm(db, visitId, values, reason);
      onDone();
    } catch (caught) {
      setError(caught instanceof Error && caught.message === SpecialtyFormError.InvalidValue ? F.invalidValue : correctionErrorMessage(caught));
    } finally {
      setIsSaving(false);
    }
  }

  return (
    <form
      data-support-write
      aria-label={`${C.formTitle} · ${common.heading}`}
      onSubmit={(event) => void submit(event)}
      className="flex flex-col gap-3 rounded-control border border-copper-line bg-card p-3"
      noValidate
    >
      <div className="flex items-center gap-2">
        <p className="text-xs font-bold text-copper-ink">{C.formTitle}</p>
        <Badge appearance="soft" tone="copper">{common.heading}</Badge>
      </div>
      <SpecialtyForm
        {...common}
        idPrefix={`${common.idPrefix}-correction`}
        send={undefined}
        stored={values}
        onSave={async (key, value) => {
          setValues((previous) => ({ ...previous, [key]: value }));
          return true;
        }}
      />
      <Field id={`${common.idPrefix}-correction-reason`} label={C.reasonLabel}>
        <TextArea value={reason} placeholder={C.reasonPlaceholder} onChange={(event) => setReason(event.target.value)} />
      </Field>
      {error && (
        <p role="alert" className="text-[12.5px] font-semibold text-danger">
          {error}
        </p>
      )}
      <div className="flex gap-2">
        <Button type="submit" variant="primary" size="sm" className="min-h-11 flex-1" disabled={isSaving}>
          {C.save}
        </Button>
        <Button variant="secondary" size="sm" className="min-h-11" disabled={isSaving} onClick={onDone}>
          {C.cancel}
        </Button>
      </div>
    </form>
  );
}
