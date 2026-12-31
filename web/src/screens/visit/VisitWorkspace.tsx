import { useEffect, useRef, useState, type FormEvent, lazy, Suspense } from "react";
import { useGuardedActingMembership } from "../../auth/useActingMembership";
import { isSupportMode } from "../../auth/supportMode";
import Ltr from "../../components/Ltr";
import { saveFailedStrings } from "../../components/strings";
import { attemptSave } from "../../components/ui/attemptSave";
import RxDoseText from "./RxDoseText";
import SlashDate from "../../components/SlashDate";
import ToggleGroup from "../../components/ui/ToggleGroup";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import { CardFooter } from "../../components/ui/Card";
import Field, { TextArea, TextInput } from "../../components/ui/Field";
import { db } from "../../db/database";
import {
  addPrescriptionItem,
  removePrescriptionItem,
  updatePrescriptionItem,
  type PrescriptionItemFields,
} from "../../db/prescriptions";
import type { Patient, Prescription, PrescriptionItem, Visit } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";
import {
  EMPTY_VISIT_FORM_VALUES,
  findGeneralFormDefinition,
  Pregnancy,
  readVisitFormValues,
  saveVisitFormField,
  VISIT_FORM_TEXT_KEYS,
  type VisitFormFieldKey,
  type VisitFormFieldValues,
} from "../../db/visitForm";
import { canCorrectVisit } from "../../db/visitCorrections";
import { readsClinicalText } from "../../domain/clinicalAccess";
import { asksPregnancy } from "../../domain/clinicalProfile";
import { readVitals, type VisitVitals } from "../../domain/vitals";
import { DURATION_CHIPS, durationChipOf } from "../../domain/rxDuration";
import { formatSlashDayMonth } from "../../domain/slashDate";
import { calendarDayInCairo, clinicDay } from "../../domain/time";
import { itemValuesOf, pickLastPrescription, repeatLastPrescription } from "../../db/prescriptions";
import { saveTemplate } from "../../db/prescriptionTemplates";
import PrescriptionTemplatesSheet from "./PrescriptionTemplatesSheet";
import { VisitStatus } from "../../domain/visitStatus";
import CarePlanEntry from "../carePlan/CarePlanEntry";
import { dayScreenStrings } from "../day/strings";
import ClinicalStrip from "../patient/ClinicalStrip";
import PatientProfileSheet from "../patient/PatientProfileSheet";
import type { ProfileTab } from "../patient/profileModel";
import { attachmentStrings, patientProfileStrings } from "../patient/strings";
import PrescriptionPrintSheet from "../prescription/PrescriptionPrintSheet";
import { computeRxPrintState } from "../prescription/printModel";
import { visitWorkspaceStrings as T } from "./strings";
import CompletedVisitFields from "./VisitCorrection";
// A chunk of its own (phases 2 and 4): loaded when it is first shown.
const VisitSpecialtyForm = lazy(() => import("./VisitSpecialtyForm"));
import PrevisitSummaryCard from "./PrevisitSummaryCard";
// A chunk of its own (phases 2 and 4): loaded when it is first shown.
const VisitReviewPanel = lazy(() => import("./VisitReviewPanel"));
import FollowUpChips from "./FollowUpChips";
import VisitVitalsFields from "./VisitVitalsFields";
import {
  buildVisitHistory,
  computeRxAccess,
  addedLine,
  countPhrase,
  priorCompletedVisits,
  RX_COUNT_FORMS,
  rxDoseLine,
  rxErrorMessage,
  sessionLengthPhrase,
  sessionMinutes,
  sortRxItems,
  summarizePatient,
  visitHistoryHeading,
  VISIT_HISTORY_LIMIT,
  type RxErrorMessage,
} from "./workspace";

/** How the caller closes the visit — its own write path and cooldown, unchanged. */
export interface VisitCompletion {
  onComplete: (visit: Visit) => void;
  isCoolingDown: (visitId: string) => boolean;
  /** The caller's own explained failure (device_series_unknown), shown in the run row. */
  error?: string | null;
}

interface VisitWorkspaceProps {
  visitId: string;
  /** "sheet" pins the run row to the bottom of the sheet's own scroll; "page" leaves it at the end of the card. */
  layout: "sheet" | "page";
  /** "حفظ ومتابعة لاحقًا", once the field being typed into has been saved. */
  onClose: () => void;
  completion: VisitCompletion;
}

interface WorkspaceData {
  visit: Visit;
  patient: Patient | undefined;
  values: VisitFormFieldValues;
  vitals: VisitVitals;
  prior: Visit[];
  formValuesByVisitId: Map<string, VisitFormFieldValues>;
  vitalsByVisitId: Map<string, VisitVitals>;
  drugNamesByVisitId: Map<string, string[]>;
  prescription: Prescription | undefined;
  items: PrescriptionItem[];
  /** How many corrections the visit's form has had (visit_form_revisions). */
  revisionCount: number;
}

/** How long the muted "اتحفظ" hint stays under a field after its autosave commits. */
const SAVED_INDICATOR_MS = 2000;

/** The text fields in screen 23's order; "حمل" sits between the investigations and the diagnosis. */
type TextFieldKey = Exclude<VisitFormFieldKey, "pregnancy">;

const FIELD_CONFIG: readonly { key: TextFieldKey; label: string; placeholder: string }[] = [
  {
    key: "complaint",
    label: dayScreenStrings.visitFormComplaintLabel,
    placeholder: dayScreenStrings.visitFormComplaintPlaceholder,
  },
  { key: "exam", label: T.examLabel, placeholder: T.examPlaceholder },
  { key: "investigations", label: T.investigationsLabel, placeholder: T.investigationsPlaceholder },
  {
    key: "diagnosis",
    label: dayScreenStrings.visitFormDiagnosisLabel,
    placeholder: dayScreenStrings.visitFormDiagnosisPlaceholder,
  },
];

const PREGNANCY_OPTIONS: readonly { value: Pregnancy; label: string }[] = [
  { value: Pregnancy.Yes, label: T.pregnancyYes },
  { value: Pregnancy.No, label: T.pregnancyNo },
  { value: Pregnancy.Unknown, label: T.pregnancyUnknown },
];

const NO_FIELDS: Record<VisitFormFieldKey, boolean> = { complaint: false, exam: false, investigations: false, pregnancy: false, diagnosis: false };

/**
 * The visit workspace (reference screen 10, "الزيارة — النموذج المتكامل")
 * without its assistant panel (`.visit-aside` — no AI in v1, see
 * docs/design-rule.md): `.pt-summary` (its `.quick` buttons open the
 * patient profile, screen 18, on "زيارات" or "مدفوعات"), then the single
 * `.visit-main` column (`.plan-badge` or "ابدأ خطة رعاية" —
 * screens/carePlan/CarePlanEntry.tsx — `.visit-history`, the two `.field`s,
 * `.rx-section`), then `.runrow`.
 * Hosted by VisitFormSheet and by the "الزيارة الحالية" page.
 *
 * Reads everything itself via liveQuery; the host only names the visit and
 * how it closes. Complaint and diagnosis autosave per field on blur until
 * the visit is completed; after that they read only, and the visit's doctor
 * or the owner changes them by "تعديل", with a reason (VisitCorrection.tsx,
 * db/visitCorrections.ts). Every prescription write goes through
 * db/prescriptions.ts, whose own rules the controls mirror (computeRxAccess,
 * and computeRxPrintState for the print button).
 */
export default function VisitWorkspace({ visitId, layout, onClose, completion }: VisitWorkspaceProps) {
  const identityAccess = useIdentityAccess();
  const actingMembership = useGuardedActingMembership();
  const actingPractitionerId = actingMembership?.practitioner_id ?? null;
  // Saves still in flight, so "حفظ ومتابعة لاحقًا" can wait for them; one
  // Set for the component's lifetime, mutated only from event handlers.
  const [pendingSaves] = useState(() => new Set<Promise<boolean>>());
  // The session length runs live while in the room; nothing else re-renders
  // it, so this ticks once a minute (the doctor's day's own pattern).
  const [, forceMinuteTick] = useState(0);
  const [profileTab, setProfileTab] = useState<ProfileTab | null>(null);

  useEffect(() => {
    const interval = setInterval(() => forceMinuteTick((tick) => tick + 1), 60_000);
    return () => clearInterval(interval);
  }, []);

  const data = useLiveQuery<WorkspaceData | null>(async () => {
    const visit = await db.visits.get(visitId);
    if (!visit) {
      return null;
    }
    const [patient, formDefinition, allVisits, patientPrescriptions] = await Promise.all([
      db.patients.get(visit.patient_id),
      findGeneralFormDefinition(db),
      db.visits.toArray(),
      db.prescriptions.where("patient_id").equals(visit.patient_id).toArray(),
    ]);
    const prior = priorCompletedVisits(
      allVisits.filter((candidate) => candidate.patient_id === visit.patient_id),
      visit,
    );
    const shownVisitIds = [visit.id, ...prior.slice(0, VISIT_HISTORY_LIMIT).map((candidate) => candidate.id)];
    const shownPrescriptions = patientPrescriptions.filter((rx) => shownVisitIds.includes(rx.visit_id));
    const [formRows, itemRows, revisionCount] = await Promise.all([
      db.visit_form_data.where("visit_id").anyOf(shownVisitIds).toArray(),
      shownPrescriptions.length > 0
        ? db.prescription_items
            .where("prescription_id")
            .anyOf(shownPrescriptions.map((rx) => rx.id))
            .toArray()
        : Promise.resolve([]),
      db.visit_form_revisions.where("visit_id").equals(visit.id).count(),
    ]);

    const formValuesByVisitId = new Map<string, VisitFormFieldValues>();
    const vitalsByVisitId = new Map<string, VisitVitals>();
    for (const row of formRows) {
      if (row.form_definition_id === formDefinition.id) {
        formValuesByVisitId.set(row.visit_id, readVisitFormValues(row));
        vitalsByVisitId.set(row.visit_id, readVitals(row.data));
      }
    }
    const itemsByPrescriptionId = new Map<string, PrescriptionItem[]>();
    for (const item of itemRows) {
      itemsByPrescriptionId.set(item.prescription_id, [...(itemsByPrescriptionId.get(item.prescription_id) ?? []), item]);
    }
    const drugNamesByVisitId = new Map<string, string[]>();
    for (const rx of shownPrescriptions) {
      drugNamesByVisitId.set(
        rx.visit_id,
        sortRxItems(itemsByPrescriptionId.get(rx.id) ?? []).map((item) => item.name),
      );
    }
    const prescription = shownPrescriptions.find((rx) => rx.visit_id === visit.id);

    return {
      visit,
      patient,
      values: formValuesByVisitId.get(visit.id) ?? EMPTY_VISIT_FORM_VALUES,
      vitals: vitalsByVisitId.get(visit.id) ?? readVitals(null),
      prior,
      formValuesByVisitId,
      vitalsByVisitId,
      drugNamesByVisitId,
      prescription,
      items: prescription ? sortRxItems(itemsByPrescriptionId.get(prescription.id) ?? []) : [],
      revisionCount,
    };
  }, [visitId]);

  if (!data) {
    return <p className="px-5 py-[18px] text-muted">{T.loadingLabel}</p>;
  }

  const { visit } = data;
  const now = new Date();
  const summary = summarizePatient(data.patient, data.prior, now);
  const canReadClinical = identityAccess.allows("clinical.view", readsClinicalText(actingMembership));
  const completed = visit.status === VisitStatus.Completed;
  const history = buildVisitHistory(data.prior,
    canReadClinical ? data.formValuesByVisitId : new Map(),
    canReadClinical ? data.drugNamesByVisitId : new Map(), data.vitalsByVisitId);
  const access = computeRxAccess(actingPractitionerId, visit, data.prescription, data.items.length);
  const canWriteClinical = !identityAccess.enforced || (actingPractitionerId !== null && actingPractitionerId === visit.practitioner_id);
  const printState = data.prescription
    ? computeRxPrintState(actingPractitionerId, visit, data.prescription, data.items.length)
    : null;
  const print =
    data.prescription && printState?.isButtonShown
      ? { prescriptionId: data.prescription.id, label: printState.buttonLabel }
      : null;
  const minutes = sessionMinutes(visit, now);

  async function saveAndClose() {
    // A field whose save failed keeps the sheet open, its line under it and
    // what was typed still in it.
    const saved = await Promise.all(pendingSaves);
    if (saved.every(Boolean)) {
      onClose();
    }
  }

  // A field blurred by this very tap saves first: once the visit is
  // completed its form no longer autosaves (db/visitForm.ts).
  async function completeAfterSaves() {
    const saved = await Promise.all(pendingSaves);
    if (saved.every(Boolean)) {
      completion.onComplete(visit);
    }
  }

  const runRow = (
    <CardFooter
      count={
        minutes !== null && (
          <>
            {T.sessionLengthLabel} <b>{sessionLengthPhrase(minutes)}</b>
          </>
        )
      }
    >
      {visit.status === VisitStatus.InRoom && (
        <Button
          variant="primary"
          disabled={completion.isCoolingDown(visit.id)}
          onClick={() => void completeAfterSaves()}
        >
          {T.closeVisit}
        </Button>
      )}
      <Button variant="secondary" onClick={() => void saveAndClose()}>
        {T.saveAndContinueLater}
      </Button>
      {completion.error && (
        <p role="alert" className="basis-full text-[12.5px] font-semibold text-danger">
          {completion.error}
        </p>
      )}
    </CardFooter>
  );

  return (
    <>
      {/* `.pt-summary` */}
      <div className="flex flex-wrap items-center gap-3.5 border-b border-copper-line bg-[linear-gradient(135deg,color-mix(in_srgb,var(--color-copper)_10%,var(--color-card))_0%,var(--color-card)_100%)] px-5 py-4">
        <div
          aria-hidden="true"
          className="flex h-11 w-11 flex-none items-center justify-center rounded-card bg-[linear-gradient(135deg,var(--color-copper)_0%,var(--color-copper-2)_100%)] text-[17px] font-bold text-on-copper"
        >
          {summary.initial}
        </div>
        <div className="min-w-[180px] flex-1">
          <div className="text-base font-bold tracking-[-0.01em] text-text">
            {summary.name}
            {summary.age !== null && (
              <>
                {" · "}
                <Ltr>{summary.age}</Ltr> {T.ageUnit}
              </>
            )}
          </div>
          <PatientMeta summary={summary} />
        </div>
        {data.patient && (
          // `.quick` — `.qbtn` × 2.
          <div className="flex gap-1.5">
            <button type="button" data-support-nav onClick={() => setProfileTab("visits")} className={QUICK_BUTTON}>
              {patientProfileStrings.historyQuick}
            </button>
            <button type="button" data-support-nav onClick={() => setProfileTab("payments")} className={QUICK_BUTTON}>
              {patientProfileStrings.invoicesQuick}
            </button>
            <button type="button" data-support-nav onClick={() => setProfileTab("attachments")} className={QUICK_BUTTON}>
              {attachmentStrings.visitButton}
            </button>
          </div>
        )}
      </div>
      {/* `.clin`: allergies, conditions and medications, for whoever reads clinical text. */}
      {data.patient && canReadClinical && (
        <ClinicalStrip patientId={data.patient.id} canEdit={actingPractitionerId !== null && !isSupportMode()} />
      )}
      {data.patient && profileTab && (
        <PatientProfileSheet patientId={data.patient.id} initialTab={profileTab} onDismiss={() => setProfileTab(null)} />
      )}

      {/* `.visit-main`, and `.visit-aside` beside it when there is room (under it on a phone). */}
      <div className="@container">
      <div className="grid grid-cols-1 @[820px]:grid-cols-[minmax(0,1fr)_300px]">
      <div className="flex min-w-0 flex-col gap-3.5 p-5">
        <CarePlanEntry visit={visit} />

        {canReadClinical && !completed && <PrevisitSummaryCard visit={visit} onOpenAttachments={() => setProfileTab("attachments")} />}

        {history.length > 0 && (
          <section
            aria-label={visitHistoryHeading(history.length)}
            className="rounded-control border border-rule bg-field px-4 py-3"
          >
            <div className="mb-1.5 text-[10.5px] font-bold uppercase tracking-[0.05em] text-muted">
              {visitHistoryHeading(history.length)}
            </div>
            <ul>
              {history.map((row) => (
                <li
                  key={row.visitId}
                  className="border-b border-dashed border-hair py-[5px] text-[12.5px] text-text last:border-b-0"
                >
                  <span className="me-2 font-mono text-[11px] text-muted tabular-nums">
                    <Ltr>{row.date}</Ltr>
                  </span>
                  <span className="font-semibold text-text">{row.title}</span>
                  {row.drugs && (
                    <>
                      {" — "}
                      <Ltr>{row.drugs}</Ltr>
                    </>
                  )}
                  {row.vitals && <span className="block text-muted"><Ltr>{row.vitals}</Ltr></span>}
                </li>
              ))}
            </ul>
          </section>
        )}

        {(!completed || !canReadClinical) && (
          <VisitVitalsFields visitId={visit.id} stored={data.vitals}
            readOnly={visit.status !== VisitStatus.Arrived && visit.status !== VisitStatus.InRoom} pendingSaves={pendingSaves} />
        )}

        {!canReadClinical ? null : completed || !canWriteClinical ? (
          <CompletedVisitFields
            key={visit.id}
            visitId={visit.id}
            stored={data.values}
            asksPregnancy={asksPregnancy(data.patient, calendarDayInCairo(now))}
            vitals={data.vitals}
            showVitals={completed}
            revisionCount={data.revisionCount}
            canCorrect={canWriteClinical && canCorrectVisit(actingMembership, visit)}
            showsHistory={canReadClinical}
          />
        ) : (
          <VisitFields
            key={visit.id}
            visitId={visit.id}
            stored={data.values}
            asksPregnancy={asksPregnancy(data.patient, calendarDayInCairo(now))}
            pendingSaves={pendingSaves}
          />
        )}

        {canReadClinical && (
          <Suspense fallback={null}><VisitSpecialtyForm
            key={`specialty-${visit.id}`}
            visit={visit}
            canWrite={actingPractitionerId !== null && actingPractitionerId === visit.practitioner_id && !isSupportMode()}
            canCorrect={canWriteClinical && !isSupportMode() && canCorrectVisit(actingMembership, visit)}
            pendingSaves={pendingSaves}
          /></Suspense>
        )}

        {access.isShown && (
          <RxSection
            visitId={visit.id}
            patientId={data.patient?.id ?? null}
            practitionerId={actingPractitionerId}
            canSave={access.canEdit}
            items={data.items}
            canEdit={access.canEdit}
            readOnlyLine={access.readOnlyLine}
            print={print}
          />
        )}

        <FollowUpChips visit={visit} actingPractitionerId={actingPractitionerId} />
      </div>
      {canReadClinical && (
        <div className="px-5 pb-5 empty:hidden @[820px]:ps-0 @[820px]:pt-5">
          <Suspense fallback={null}><VisitReviewPanel
            visit={visit}
            practitionerMemberId={actingMembership && !isSupportMode() && actingPractitionerId !== null && actingPractitionerId === visit.practitioner_id
              ? actingMembership.id : null}
            readsClinical={canReadClinical && !isSupportMode()}
            visitOpen={OPEN_STATUSES.has(visit.status)}
            complaint={data.values.complaint ?? ""}
            diagnosis={data.values.diagnosis ?? ""}
            pendingSaves={pendingSaves}
          /></Suspense>
        </div>
      )}
      </div>
      </div>

      {layout === "sheet" ? <div className="sticky bottom-0 z-10">{runRow}</div> : runRow}
    </>
  );
}

/** A visit the doctor may still ask a review of (AI.md, "Flow" 1). */
const OPEN_STATUSES: ReadonlySet<string> = new Set([VisitStatus.Booked, VisitStatus.Confirmed, VisitStatus.Arrived, VisitStatus.InRoom]);

// `.pt-summary .qbtn` (its 8px radius on the control token).
const QUICK_BUTTON =
  "cursor-pointer appearance-none rounded-control border-[1.5px] border-rule bg-card px-2.5 py-[5px] font-[inherit] text-[11px] font-semibold text-muted transition-colors duration-150 hover:border-green-line hover:text-green focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green";

/** `.pt-summary .meta`: phone (mono, LTR) · visit count · last visit — each omitted without data. */
function PatientMeta({ summary }: { summary: ReturnType<typeof summarizePatient> }) {
  const parts = [
    summary.phone && (
      <span key="phone" className="font-mono text-muted">
        <Ltr>{summary.phone}</Ltr>
      </span>
    ),
    summary.visitCount && <span key="count">{summary.visitCount}</span>,
    summary.lastVisitRelative && (
      <span key="last">
        {T.lastVisitPrefix} {summary.lastVisitRelative}
      </span>
    ),
  ].filter(Boolean);
  if (parts.length === 0) {
    return null;
  }
  return (
    <div className="mt-px text-[11.5px] text-muted">
      {parts.flatMap((part, index) => (index === 0 ? [part] : [" · ", part]))}
    </div>
  );
}

// ── `.field` × 2 ──────────────────────────────────────────────────────────

interface VisitFieldsProps {
  visitId: string;
  /** The stored values, live. */
  stored: VisitFormFieldValues;
  /** "حمل" is asked: a patient recorded female, aged 12 to 55 or of unknown age (domain/clinicalProfile.ts). */
  asksPregnancy: boolean;
  /** Every save still in flight (attemptSave's result), so "حفظ ومتابعة لاحقًا" can wait for them. */
  pendingSaves: Set<Promise<boolean>>;
}

/**
 * The complaint, exam, investigations and diagnosis (`.field` +
 * `textarea.in`), autosaved on blur, no save button — the visit form's
 * behaviour, unchanged: a live update from the database (this form's own
 * committed save, another tab's write) never overwrites the field being
 * typed into. "حمل" is three chips, saved on the tap.
 */
function VisitFields({ visitId, stored, asksPregnancy, pendingSaves }: VisitFieldsProps) {
  const [values, setValues] = useState<VisitFormFieldValues>(stored);
  const [justSaved, setJustSaved] = useState<Record<VisitFormFieldKey, boolean>>(NO_FIELDS);
  // Which field is mid-edit, as a ref: the hydration effect below must read
  // it without itself re-running on every focus change (that would refetch a
  // value the field's own save had not committed yet, visibly reverting what
  // the doctor just typed for an instant).
  const [failed, setFailed] = useState<Record<VisitFormFieldKey, boolean>>(NO_FIELDS);
  const focusedFieldRef = useRef<VisitFormFieldKey | null>(null);
  const savedTimeouts = useRef<Partial<Record<VisitFormFieldKey, ReturnType<typeof setTimeout>>>>({});

  useEffect(() => {
    setValues((prev) => {
      const next = { ...prev };
      for (const key of VISIT_FORM_TEXT_KEYS) {
        if (focusedFieldRef.current !== key) {
          Object.assign(next, { [key]: stored[key] ?? "" });
        }
      }
      return next;
    });
  }, [stored]);

  useEffect(() => {
    const timeouts = savedTimeouts.current;
    return () => {
      for (const timeout of Object.values(timeouts)) {
        if (timeout) {
          clearTimeout(timeout);
        }
      }
    };
  }, []);

  function markJustSaved(field: VisitFormFieldKey) {
    setJustSaved((prev) => ({ ...prev, [field]: true }));
    const existingTimeout = savedTimeouts.current[field];
    if (existingTimeout) {
      clearTimeout(existingTimeout);
    }
    savedTimeouts.current[field] = setTimeout(() => {
      setJustSaved((prev) => ({ ...prev, [field]: false }));
    }, SAVED_INDICATOR_MS);
  }

  async function handleBlur(field: VisitFormFieldKey, chosen?: string) {
    focusedFieldRef.current = null;
    const value = chosen ?? values[field] ?? "";
    if (value === (stored[field] ?? "")) {
      return;
    }
    const save = attemptSave(() => saveVisitFormField(db, visitId, field, value));
    pendingSaves.add(save);
    const saved = await save;
    pendingSaves.delete(save);
    setFailed((prev) => ({ ...prev, [field]: !saved }));
    if (saved) {
      markJustSaved(field);
    }
  }

  if (isSupportMode()) return <>{FIELD_CONFIG.map((field) => <div key={field.key} className="flex flex-col gap-1"><p className="text-xs font-bold text-muted">{field.label}</p><p className="min-h-10 rounded-control border border-rule bg-field px-3 py-2 text-sm">{stored[field.key] ?? ""}</p></div>)}</>;

  const pregnancy = (
    <div key="pregnancy" className="flex flex-col gap-[5px]" data-support-write>
      <span className="text-[11px] font-bold tracking-[0.02em] text-muted">{T.pregnancyLabel}</span>
      <ToggleGroup
        variant="chip"
        label={T.pregnancyLabel}
        value={values.pregnancy ?? ""}
        onChange={(answer) => {
          setValues((prev) => ({ ...prev, pregnancy: answer }));
          void handleBlur("pregnancy", answer);
        }}
        options={PREGNANCY_OPTIONS}
      />
      {justSaved.pregnancy && <span className="text-[11.5px] text-muted">{dayScreenStrings.visitFormSavedIndicator}</span>}
      {failed.pregnancy && <span role="alert" className="text-[11.5px] text-danger">{saveFailedStrings.line}</span>}
    </div>
  );

  return (
    <>
      {FIELD_CONFIG.flatMap((field) => [
        ...(field.key === "diagnosis" && asksPregnancy ? [pregnancy] : []),
        <Field
          key={field.key}
          id={`visit-form-${field.key}`}
          label={field.label}
          hint={justSaved[field.key] ? dayScreenStrings.visitFormSavedIndicator : undefined}
          error={failed[field.key] ? saveFailedStrings.line : undefined}
        >
          <TextArea
            value={values[field.key] ?? ""}
            placeholder={field.placeholder}
            onChange={(event) => {
              focusedFieldRef.current = field.key;
              const value = event.target.value;
              setValues((prev) => ({ ...prev, [field.key]: value }));
            }}
            onFocus={() => {
              focusedFieldRef.current = field.key;
            }}
            onBlur={() => void handleBlur(field.key)}
          />
        </Field>,
      ])}
    </>
  );
}

// ── `.rx-section` ────────────────────────────────────────────────────────

interface RxSectionProps {
  visitId: string;
  /** The visit's patient: their recorded allergies stay in sight above the drug form. */
  patientId: string | null;
  /** The signed-in member's practitioner: their saved lists ("من المحفوظة"). */
  practitionerId: string | null;
  /** "احفظ دي": while the prescription can be edited (once printed, reprint is its only control). */
  canSave: boolean;
  items: PrescriptionItem[];
  canEdit: boolean;
  readOnlyLine: string | null;
  /** "اطبع الوصفة" / "اطبع تاني" and what it opens; null when there is nothing to print. */
  print: { prescriptionId: string; label: string } | null;
}

/** Which inline form is open: one at a time. */
type RxEditor = { kind: "add" } | { kind: "edit"; itemId: string } | null;

/**
 * `.rx-section`: `.rx-head` with the count, `.rx-list` of `.rx-item`s, and
 * `.rx-add`. Tapping an item opens it for editing in place; "＋ أضف دواء"
 * opens the same form empty. Read-only (no add, edit or remove) whenever
 * computeRxAccess says a write would be refused. With a drug to print, its
 * print button opens the printed prescription (screen 16) for anyone who
 * sees the section; who may issue the first print is that sheet's to say.
 */
function RxSection({ visitId, patientId, practitionerId, canSave, items, canEdit, readOnlyLine, print }: RxSectionProps) {
  const [editor, setEditor] = useState<RxEditor>(null);
  const [isPrintOpen, setIsPrintOpen] = useState(false);
  const [isTemplatesOpen, setIsTemplatesOpen] = useState(false);
  const [isSaveOpen, setIsSaveOpen] = useState(false);
  const [removeError, setRemoveError] = useState<string | null>(null);
  // What "كرّر آخر وصفة", "ضيفها" or "احفظ دي" just did, or why it did nothing.
  const [actionLine, setActionLine] = useState<{ text: string; failed: boolean } | null>(null);
  const openEditor = canEdit ? editor : null;
  // The day of the patient's last earlier prescription with a drug: "كرّر آخر وصفة · 24 / 8".
  const lastDay = useLiveQuery(async () => {
    const visit = await db.visits.get(visitId);
    if (!visit) {
      return null;
    }
    const candidates = (await db.prescriptions.where("patient_id").equals(visit.patient_id).toArray()).filter(
      (candidate) => candidate.visit_id !== visitId,
    );
    if (candidates.length === 0) {
      return null;
    }
    const [candidateItems, candidateVisits] = await Promise.all([
      db.prescription_items.where("prescription_id").anyOf(candidates.map((candidate) => candidate.id)).toArray(),
      db.visits.bulkGet(candidates.map((candidate) => candidate.visit_id)),
    ]);
    const last = pickLastPrescription(candidates, candidateVisits, candidateItems);
    return last ? (last.visitDate ?? clinicDay(new Date(last.prescription.created_at))) : null;
  }, [visitId]);

  async function repeatLast() {
    setActionLine(null);
    try {
      const result = await repeatLastPrescription(db, visitId);
      setActionLine({ text: addedLine(result.items.length, result.skipped), failed: false });
    } catch (error) {
      setActionLine({ text: rxErrorMessage(error).message, failed: true });
    }
  }

  async function remove(itemId: string) {
    setRemoveError(null);
    try {
      await removePrescriptionItem(db, itemId);
    } catch (error) {
      setRemoveError(rxErrorMessage(error).message);
    }
  }

  return (
    <section aria-label={T.rxHeading} className="mt-0.5 border-t border-dashed border-rule pt-4">
      <div className="mb-2.5 flex items-center gap-2">
        <span className="text-xs font-bold uppercase tracking-[0.05em] text-muted">{T.rxHeading}</span>
        {items.length > 0 && (
          <Badge appearance="soft" tone="copper" className="ms-auto">
            {countPhrase(items.length, RX_COUNT_FORMS)}
          </Badge>
        )}
      </div>

      {(canEdit || (canSave && items.length > 0)) && (
        // The design's `.chips` row above the drugs.
        <div className="mb-2.5 flex flex-wrap gap-1.5" data-support-write>
          {canEdit && lastDay && (
            <Button variant="secondary" size="sm" className="min-h-11" onClick={() => void repeatLast()}>
              {`${T.rxRepeatLast} · `}
              <SlashDate>{formatSlashDayMonth(lastDay)}</SlashDate>
            </Button>
          )}
          {canEdit && practitionerId !== null && (
            <Button variant="plain" size="sm" className="min-h-11" onClick={() => setIsTemplatesOpen(true)}>
              {T.rxFromSaved}
            </Button>
          )}
          {canSave && items.length > 0 && (
            <Button variant="plain" size="sm" className="min-h-11" aria-expanded={isSaveOpen} onClick={() => setIsSaveOpen((open) => !open)}>
              {T.rxSaveThis}
            </Button>
          )}
        </div>
      )}
      {canSave && isSaveOpen && (
        <SaveTemplateForm
          items={items}
          onDone={(line) => {
            setIsSaveOpen(false);
            setActionLine({ text: line, failed: false });
          }}
          onCancel={() => setIsSaveOpen(false)}
        />
      )}
      <p role="status" className="empty:hidden mb-2 text-[12.5px] font-semibold text-eligible">
        {actionLine && !actionLine.failed ? actionLine.text : null}
      </p>
      {actionLine?.failed && (
        <p role="alert" className="mb-2 text-[12.5px] text-danger">
          {actionLine.text}
        </p>
      )}

      {items.length > 0 && (
        <ul aria-label={T.rxHeading} className="flex flex-col gap-1.5">
          {items.map((item) =>
            openEditor?.kind === "edit" && openEditor.itemId === item.id ? (
              <li key={item.id}>
                <RxItemForm
                  initial={item}
                  confirmLabel={T.rxEditConfirm}
                  onSubmit={(fields) => updatePrescriptionItem(db, item.id, fields)}
                  onDone={() => setEditor(null)}
                />
              </li>
            ) : (
              <RxItemRow
                key={item.id}
                item={item}
                canEdit={canEdit}
                onEdit={() => setEditor({ kind: "edit", itemId: item.id })}
                onRemove={() => void remove(item.id)}
              />
            ),
          )}
        </ul>
      )}

      {canEdit && openEditor !== null && patientId !== null && (
        <div className="mt-2">
          <ClinicalStrip patientId={patientId} canEdit={false} placement="inline" />
        </div>
      )}
      {canEdit &&
        (openEditor?.kind === "add" ? (
          <div className="mt-2">
            <RxItemForm
              confirmLabel={T.rxAddConfirm}
              onSubmit={(fields) => addPrescriptionItem(db, visitId, fields)}
              onDone={() => setEditor(null)}
            />
          </div>
        ) : (
          <button
            type="button"
            onClick={() => setEditor({ kind: "add" })}
            className="mt-2 flex w-full cursor-pointer items-center justify-center gap-1.5 rounded-control border-[1.5px] border-dashed border-copper-line bg-transparent px-3 py-[9px] font-[inherit] text-xs font-semibold text-copper-ink hover:border-solid hover:bg-copper-wash focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-copper"
          >
            {T.rxAdd}
          </button>
        ))}

      {removeError && (
        <p role="alert" className="mt-2 text-[12.5px] text-danger">
          {removeError}
        </p>
      )}
      {readOnlyLine && <p className="mt-2 text-[11.5px] text-muted">{readOnlyLine}</p>}
      {print && (
        <div className="mt-2.5 flex justify-end">
          <Button variant="secondary" size="sm" onClick={() => setIsPrintOpen(true)}>
            {print.label}
          </Button>
        </div>
      )}
      {print && isPrintOpen && (
        <PrescriptionPrintSheet prescriptionId={print.prescriptionId} onDismiss={() => setIsPrintOpen(false)} />
      )}
      {isTemplatesOpen && practitionerId !== null && (
        <PrescriptionTemplatesSheet
          visitId={visitId}
          practitionerId={practitionerId}
          onDismiss={() => setIsTemplatesOpen(false)}
          onAdded={(line) => setActionLine({ text: line, failed: false })}
        />
      )}
    </section>
  );
}

/** "احفظ دي": names the prescription's current drugs as a saved list of the doctor's. */
function SaveTemplateForm({ items, onDone, onCancel }: { items: PrescriptionItem[]; onDone: (line: string) => void; onCancel: () => void }) {
  const [name, setName] = useState("");
  const [error, setError] = useState<string | null>(null);

  async function save(event: FormEvent) {
    event.preventDefault();
    setError(null);
    try {
      await saveTemplate(db, name, items.map((item) => itemValuesOf(item)));
      onDone(T.rxSaved);
    } catch (caught) {
      setError(rxErrorMessage(caught).message);
    }
  }

  return (
    <form data-support-write noValidate onSubmit={(event) => void save(event)} className="mb-2.5 flex flex-col gap-2 rounded-control border border-copper-line bg-card p-3">
      <Field label={T.rxSaveNameLabel} id="rx-save-template-name" error={error ?? undefined}>
        <TextInput value={name} placeholder={T.rxSaveNamePlaceholder} onChange={(event) => setName(event.target.value)} />
      </Field>
      <div className="flex gap-2">
        <Button type="submit" variant="primary" size="sm" className="min-h-11 flex-1">
          {T.rxSaveConfirm}
        </Button>
        <Button variant="secondary" size="sm" className="min-h-11" onClick={onCancel}>
          {T.rxCancel}
        </Button>
      </div>
    </form>
  );
}

function RxItemRow({
  item,
  canEdit,
  onEdit,
  onRemove,
}: {
  item: PrescriptionItem;
  canEdit: boolean;
  onEdit: () => void;
  onRemove: () => void;
}) {
  const line = rxDoseLine(item);
  const content = (
    <>
      <div className="text-[13px] font-bold text-text">
        <Ltr>{item.name}</Ltr>
      </div>
      <div className="mt-0.5 text-[11px] text-muted tabular-nums">
        <RxDoseText line={line} strongClassName="font-semibold text-text" />
        {line.note && <span className="text-muted"> · {line.note}</span>}
      </div>
    </>
  );
  return (
    // `.rx-item`: the grid's default stretch, so `.rm` "حذف" spans the item's height.
    <li className="grid grid-cols-[1fr_auto] gap-2.5 rounded-control border border-rule bg-field px-3 py-2.5">
      {canEdit ? (
        <button
          type="button"
          onClick={onEdit}
          className="min-w-0 cursor-pointer appearance-none bg-transparent p-0 text-start font-[inherit] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green"
        >
          {content}
        </button>
      ) : (
        <div className="min-w-0">{content}</div>
      )}
      {canEdit && (
        <button
          type="button"
          onClick={onRemove}
          className="cursor-pointer appearance-none rounded-control border border-danger-line bg-transparent px-2.5 py-1 font-[inherit] text-[11px] font-semibold text-danger focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-danger"
        >
          {T.rxRemove}
        </button>
      )}
    </li>
  );
}

interface RxItemFormProps {
  /** The item being edited; absent when adding. */
  initial?: PrescriptionItem;
  confirmLabel: string;
  onSubmit: (fields: PrescriptionItemFields) => Promise<unknown>;
  onDone: () => void;
}

type RxDraft = Record<"name" | "form" | "instructions" | "duration" | "note", string>;

/**
 * The inline add/edit form: name and instructions required, the rest
 * optional. The writer validates; its refusal shows under the field it is
 * about, or as one line under the form.
 */
function RxItemForm({ initial, confirmLabel, onSubmit, onDone }: RxItemFormProps) {
  const [draft, setDraft] = useState<RxDraft>({
    name: initial?.name ?? "",
    form: initial?.form ?? "",
    instructions: initial?.instructions ?? "",
    duration: initial?.duration ?? "",
    note: initial?.note ?? "",
  });
  const [error, setError] = useState<RxErrorMessage | null>(null);
  const [isSaving, setIsSaving] = useState(false);
  const idPrefix = `rx-${initial?.id ?? "new"}`;

  function set(field: keyof RxDraft, value: string) {
    setDraft((prev) => ({ ...prev, [field]: value }));
    if (error?.field === field) {
      setError(null);
    }
  }

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setIsSaving(true);
    try {
      await onSubmit(draft);
      onDone();
    } catch (caught) {
      setError(rxErrorMessage(caught));
    } finally {
      setIsSaving(false);
    }
  }

  const fieldError = (field: "name" | "instructions") => (error?.field === field ? error.message : undefined);

  return (
    <form
      data-support-write
      onSubmit={(event) => void handleSubmit(event)}
      className="flex flex-col gap-3 rounded-control border border-copper-line bg-card p-3"
      noValidate
    >
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <Field label={T.rxNameLabel} id={`${idPrefix}-name`} error={fieldError("name")}>
          <TextInput
            dir="ltr"
            value={draft.name}
            placeholder={T.rxNamePlaceholder}
            onChange={(event) => set("name", event.target.value)}
          />
        </Field>
        <Field label={T.rxFormLabel} id={`${idPrefix}-form`}>
          <TextInput value={draft.form} placeholder={T.rxFormPlaceholder} onChange={(event) => set("form", event.target.value)} />
        </Field>
      </div>
      <Field label={T.rxInstructionsLabel} id={`${idPrefix}-instructions`} error={fieldError("instructions")}>
        <TextInput
          value={draft.instructions}
          placeholder={T.rxInstructionsPlaceholder}
          onChange={(event) => set("instructions", event.target.value)}
        />
      </Field>
      {/* The design's duration chips: each fills the text below (and so its number of days). */}
      <ToggleGroup
        variant="chip"
        label={T.rxDurationChipsLabel}
        value={durationChipOf(draft.duration) ?? ""}
        onChange={(label) => set("duration", label)}
        options={DURATION_CHIPS.map((chip) => ({ value: chip.label, label: chip.label }))}
      />
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <Field label={T.rxDurationLabel} id={`${idPrefix}-duration`}>
          <TextInput
            value={draft.duration}
            placeholder={T.rxDurationPlaceholder}
            onChange={(event) => set("duration", event.target.value)}
          />
        </Field>
        <Field label={T.rxNoteLabel} id={`${idPrefix}-note`}>
          <TextInput value={draft.note} placeholder={T.rxNotePlaceholder} onChange={(event) => set("note", event.target.value)} />
        </Field>
      </div>
      {error && error.field === null && (
        <p role="alert" className="text-[12.5px] text-danger">
          {error.message}
        </p>
      )}
      <div className="flex gap-2">
        <Button type="submit" variant="primary" size="sm" className="flex-1" disabled={isSaving}>
          {confirmLabel}
        </Button>
        <Button variant="secondary" size="sm" onClick={onDone}>
          {T.rxCancel}
        </Button>
      </div>
    </form>
  );
}
import { useIdentityAccess } from "../../auth/permissions";
