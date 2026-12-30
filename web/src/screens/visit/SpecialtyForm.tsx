import { useEffect, useRef, useState } from "react";
import Button from "../../components/ui/Button";
import Field, { TextArea, TextInput } from "../../components/ui/Field";
import SaveFailedLine from "../../components/ui/SaveFailedLine";
import ToggleChip from "../../components/ui/ToggleChip";
import { saveFailedStrings } from "../../components/strings";
import { EMPTY_CHART, type DentalChart as Chart } from "../../domain/dentalChart";
import { FieldType, FORM_LIMITS, validateFormData, type FormField, type FormSchemaV2 } from "../../domain/formSchema";
import DentalChart from "./DentalChart";
import { compareLine, fromLastVisit, numberIn, SIDE_LABELS, withUnit, type MeasureValue } from "./specialtyFormModel";
import { specialtyFormStrings as F } from "./strings";

/** One earlier answer of a field, from a completed visit before this one. */
export interface EarlierAnswer {
  day: string;
  value: unknown;
}

export interface SpecialtyFormProps {
  /** Ids of the form's controls start with it (one form per visit). */
  idPrefix: string;
  heading: string;
  schema: FormSchemaV2;
  /** The row's data as stored; {} with no row yet. */
  stored: Record<string, unknown>;
  /** Each field's earlier answers, oldest first: compare lines and the dental chart's start. */
  earlier: Readonly<Record<string, readonly EarlierAnswer[]>>;
  /** "جلسة" for a care plan's sessions, "زيارة" otherwise: what "في أول …" counts. */
  unitWord: string;
  /** The card head's badge ("جلسة 5 من 12"); the dental chart's start shows its own. */
  badge?: string | null;
  /** Saves one answer, resolving false when the save failed. Absent: read-only (preview, a completed visit). */
  onSave?: (key: string, value: unknown) => Promise<boolean>;
  /** Fields whose text has "ابعتها للمريض", and what it does with the text. */
  send?: { keys: ReadonlySet<string>; onSend: (text: string) => void };
  /** A typed value that does not fit is held back (false) until it is fixed or cleared (true). */
  onValidity?: (key: string, valid: boolean) => void;
}

/** A field's own validity, checked before a save: the definition's range, the type's shape. */
function fits(field: FormField, value: unknown): boolean {
  return validateFormData({ version: 2, fields: [field] }, { [field.key]: value }) === null;
}

/** Reads a typed number: Latin or Arabic-Indic digits, a comma or "٫" as the decimal point; null for empty, NaN for junk. */
function parseNumber(text: string): number | null {
  const latin = text
    .trim()
    .replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x0660))
    .replace(/[٫,]/g, ".")
    .replace(/^−/, "-");
  return latin === "" ? null : Number(latin);
}

const LABEL = "text-xs font-bold text-muted";
const MINI = "w-full rounded-control border-[1.5px] border-rule bg-card px-2.5 py-2 font-[inherit] text-[13px] font-semibold text-text";

/**
 * One renderer for any specialty form definition (docs/design-phase-2-4.md,
 * P6; screens 26 and 27): text and number fields save on blur, scale,
 * choice, yes/no and chips on the tap, measures as the whole list on a
 * row's blur, the dental chart on every change. A value that does not fit
 * the definition is refused with a line and never saved.
 */
export default function SpecialtyForm({ idPrefix, heading, schema, stored, earlier, unitWord, badge, onSave, send, onValidity }: SpecialtyFormProps) {
  const chartField = schema.fields.find((field) => field.type === FieldType.ToothChart);
  const chartStart = chartField ? (earlier[chartField.key] ?? []).at(-1) : undefined;
  const headBadge = badge ?? (chartStart ? fromLastVisit(chartStart.day) : null);

  return (
    <section aria-label={heading} className="rounded-card border border-rule bg-card">
      <div className="flex items-center gap-2 border-b border-hair px-4 py-3">
        <h3 className="flex-1 text-[15px] font-bold text-text">{heading}</h3>
        {headBadge && <span className="rounded-chip bg-copper-wash px-2 py-0.5 text-[11px] font-semibold text-copper-ink">{headBadge}</span>}
      </div>
      <div className="flex flex-col gap-4 p-4">
        {schema.fields.map((field) => (
          <FieldRow
            key={field.key}
            id={`${idPrefix}-${field.key}`}
            field={field}
            stored={stored[field.key] ?? null}
            earlier={earlier[field.key] ?? []}
            unitWord={unitWord}
            onSave={onSave ? (value) => onSave(field.key, value) : undefined}
            onSend={send?.keys.has(field.key) ? send.onSend : undefined}
            onValidity={onValidity ? (valid) => onValidity(field.key, valid) : undefined}
          />
        ))}
      </div>
    </section>
  );
}

interface FieldRowProps {
  id: string;
  field: FormField;
  stored: unknown;
  earlier: readonly EarlierAnswer[];
  unitWord: string;
  onSave?: (value: unknown) => Promise<boolean>;
  onSend?: (text: string) => void;
  onValidity?: (valid: boolean) => void;
}

function FieldRow(props: FieldRowProps) {
  const { field } = props;
  switch (field.type) {
    case FieldType.Heading:
      return <h4 className="border-t border-dashed border-rule pt-3 text-[13px] font-bold text-text">{field.label}</h4>;
    case FieldType.Text:
    case FieldType.Textarea:
    case FieldType.Number:
      return <TypedField {...props} />;
    case FieldType.Scale:
      return <ScaleField {...props} />;
    case FieldType.Choice:
    case FieldType.Multi:
    case FieldType.YesNo:
      return <ChipsField {...props} />;
    case FieldType.Measures:
      return <MeasuresField {...props} />;
    case FieldType.ToothChart:
      return <ChartField {...props} />;
    default:
      return null;
  }
}

/** The save state every field shares: the failed line, and the save itself. */
function useSave(onSave: FieldRowProps["onSave"]) {
  const [failed, setFailed] = useState(false);
  async function save(value: unknown): Promise<boolean> {
    if (!onSave) {
      return false;
    }
    const saved = await onSave(value);
    setFailed(!saved);
    return saved;
  }
  return { failed, save };
}

/**
 * A tapped field's value as shown: what was tapped last, at once, so a
 * second quick tap builds on the first; the stored value replaces it only
 * while no save of this field is still on its way (a live update landing
 * between two taps would otherwise undo the second).
 */
function useTappedValue<T>(stored: T, onSave: FieldRowProps["onSave"]) {
  const { failed, save } = useSave(onSave);
  const [value, setValue] = useState<T>(stored);
  const [pending, setPending] = useState(0);
  const storedJson = JSON.stringify(stored);
  const [seenJson, setSeenJson] = useState(storedJson);
  if (seenJson !== storedJson) {
    setSeenJson(storedJson);
    if (pending === 0) {
      setValue(stored);
    }
  }
  async function commit(next: T): Promise<void> {
    setValue(next);
    setPending((count) => count + 1);
    try {
      await save(next);
    } finally {
      setPending((count) => count - 1);
    }
  }
  return { value, commit, failed };
}

function CompareLine({ earlier, current, field, unitWord, row }: { earlier: readonly EarlierAnswer[]; current: number | null; field: FormField; unitWord: string; row?: Pick<MeasureValue, "label" | "side"> }) {
  if (!field.compare) {
    return null;
  }
  const numbers = earlier.map((answer) => numberIn(answer.value, row)).filter((value): value is number => value !== null);
  const line = compareLine(numbers, current, field.lowerIsBetter ?? false, unitWord);
  if (!line) {
    return null;
  }
  return (
    <span className="text-[11.5px] text-muted">
      {line.text}
      {line.trend && (
        <>
          {" · "}
          <b className="text-eligible">{F[line.trend]}</b>
        </>
      )}
    </span>
  );
}

/** text, textarea, number: typed, saved on blur; a live update never overwrites the field being typed into. */
function TypedField({ id, field, stored, earlier, unitWord, onSave, onSend, onValidity }: FieldRowProps) {
  const shown = stored === null ? "" : String(stored);
  const [draft, setDraft] = useState(shown);
  const [invalid, setInvalid] = useState(false);
  const focused = useRef(false);
  const { failed, save } = useSave(onSave);

  useEffect(() => {
    if (!focused.current) {
      setDraft(shown);
    }
  }, [shown]);

  async function onBlur() {
    focused.current = false;
    const value = field.type === FieldType.Number ? parseNumber(draft) : draft.trim() === "" ? null : draft;
    if (value !== null && !fits(field, value)) {
      setInvalid(true);
      onValidity?.(false);
      return;
    }
    setInvalid(false);
    onValidity?.(true);
    if (value !== stored) {
      await save(value);
    }
  }

  const error = invalid ? F.invalidValue : failed ? saveFailedStrings.line : undefined;
  const common = {
    value: draft,
    readOnly: !onSave,
    onFocus: () => {
      focused.current = true;
    },
    onChange: (event: { target: { value: string } }) => {
      focused.current = true;
      setDraft(event.target.value);
    },
    onBlur: () => void onBlur(),
  };
  const label = field.unit && field.type === FieldType.Number ? `${field.label} (${field.unit})` : field.label;

  return (
    <div className="flex flex-col gap-1">
      <Field id={id} label={label} error={error}>
        {field.type === FieldType.Textarea ? (
          <TextArea {...common} maxLength={FORM_LIMITS.textarea} />
        ) : field.type === FieldType.Number ? (
          <TextInput {...common} inputMode="decimal" dir="ltr" className="text-end" />
        ) : (
          <TextInput {...common} maxLength={FORM_LIMITS.text} />
        )}
      </Field>
      {field.type === FieldType.Number && (
        <CompareLine earlier={earlier} current={typeof stored === "number" ? stored : null} field={field} unitWord={unitWord} />
      )}
      {onSend && draft.trim() !== "" && (
        // The text as it reads now, saved or still being typed.
        <Button variant="secondary" size="sm" className="min-h-11 self-start" onClick={() => onSend(draft)}>
          {F.sendExercises}
        </Button>
      )}
    </div>
  );
}

/** `.scale`: 0 to 10 as eleven buttons, saved on the tap; the pressed one again clears it. */
function ScaleField({ id, field, stored, earlier, unitWord, onSave }: FieldRowProps) {
  const { value, commit: save, failed } = useTappedValue<unknown>(stored, onSave);
  const current = typeof value === "number" ? value : null;
  return (
    <div className="flex flex-col gap-1">
      <span id={id} className={LABEL}>{field.label}</span>
      <div role="group" aria-labelledby={id} dir="ltr" className="grid grid-cols-11 gap-1">
        {Array.from({ length: 11 }, (_, value) => (
          <button
            key={value}
            type="button"
            aria-pressed={current === value}
            disabled={!onSave}
            onClick={() => void save(current === value ? null : value)}
            className={`min-h-11 cursor-pointer appearance-none rounded-control border-[1.5px] font-[inherit] text-[13px] font-bold tabular-nums focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green disabled:cursor-default ${
              current === value ? "border-green bg-green text-on-fill" : "border-rule bg-field text-muted"
            }`}
          >
            {value}
          </button>
        ))}
      </div>
      <CompareLine earlier={earlier} current={current} field={field} unitWord={unitWord} />
      {failed && <SaveFailedLine />}
    </div>
  );
}

/** choice (one), multi (any) and yes/no as chips, saved on the tap; the pressed choice again clears it. */
function ChipsField({ id, field, stored: storedValue, onSave }: FieldRowProps) {
  const { value: stored, commit, failed } = useTappedValue<unknown>(storedValue, onSave);
  const options: { value: unknown; label: string }[] =
    field.type === FieldType.YesNo
      ? [
          { value: true, label: F.yes },
          { value: false, label: F.no },
        ]
      : (field.options ?? []).map((option) => ({ value: option, label: option }));
  const picked = (value: unknown) => (field.type === FieldType.Multi ? Array.isArray(stored) && stored.includes(value) : stored === value);

  function next(value: unknown): unknown {
    if (field.type !== FieldType.Multi) {
      return stored === value ? null : value;
    }
    const list = Array.isArray(stored) ? (stored as unknown[]) : [];
    const updated = list.includes(value) ? list.filter((item) => item !== value) : [...list, value];
    // Kept in the definition's order, whatever order they were tapped in.
    const ordered = options.map((option) => option.value).filter((option) => updated.includes(option));
    return ordered.length > 0 ? ordered : null;
  }

  return (
    <div className="flex flex-col gap-1">
      <span id={id} className={LABEL}>{field.label}</span>
      <div role="group" aria-labelledby={id} className="flex flex-wrap gap-1.5">
        {options.map((option) => (
          <ToggleChip key={String(option.value)} variant="chip" pressed={picked(option.value)} disabled={!onSave} onClick={() => void commit(next(option.value))}>
            {option.label}
          </ToggleChip>
        ))}
      </div>
      {failed && <SaveFailedLine />}
    </div>
  );
}

interface MeasureDraft {
  key: number;
  label: string;
  side: "left" | "right" | null;
  value: string;
}

/** The rows a measures field starts with: its stored rows, or the definition's (a sided row once per side). */
function measureDrafts(field: FormField, stored: unknown): MeasureDraft[] {
  const rows: MeasureValue[] = Array.isArray(stored)
    ? (stored as MeasureValue[]).map((row) => ({ label: row.label, side: row.side ?? null, value: row.value ?? null }))
    : (field.rows ?? []).flatMap((row): MeasureValue[] =>
        row.side
          ? [
              { label: row.label, side: "right", value: null },
              { label: row.label, side: "left", value: null },
            ]
          : [{ label: row.label, side: null, value: null }],
      );
  return rows.map((row, index) => ({ key: index, label: row.label, side: row.side, value: row.value === null ? "" : String(row.value) }));
}

/**
 * `.meas` rows: what is measured, which side, the value, and "كان …" from the
 * patient's earlier answers for the same row. The whole list saves on a
 * row's blur; a row with no label is not kept.
 */
function MeasuresField({ id, field, stored, earlier, unitWord, onSave, onValidity }: FieldRowProps) {
  const [drafts, setDrafts] = useState(() => measureDrafts(field, stored));
  const [invalid, setInvalid] = useState(false);
  const nextKey = useRef(drafts.length);
  const focused = useRef(false);
  const { failed, save } = useSave(onSave);
  const storedJson = JSON.stringify(stored);

  // Keyed on the definition's content, not its object: a live update of any other field hands this one a new
  // but equal definition, which must not drop a row added here and not saved yet.
  const fieldJson = JSON.stringify(field);
  useEffect(() => {
    if (!focused.current) {
      setDrafts(measureDrafts(JSON.parse(fieldJson) as FormField, JSON.parse(storedJson)));
    }
  }, [fieldJson, storedJson]);

  function valueOf(rows: MeasureDraft[]): MeasureValue[] | null {
    const kept = rows
      .filter((row) => row.label.trim() !== "")
      .map((row) => ({ label: row.label.trim(), side: row.side, value: parseNumber(row.value) }));
    return kept.length > 0 ? kept : null;
  }

  async function commit(rows: MeasureDraft[]) {
    focused.current = false;
    const value = valueOf(rows);
    if (value !== null && !fits(field, value)) {
      setInvalid(true);
      onValidity?.(false);
      return;
    }
    setInvalid(false);
    onValidity?.(true);
    const before = Array.isArray(stored) ? stored : null;
    // The definition's starting rows with nothing measured are not an answer yet.
    const untouched = before === null && (value ?? []).every((row) => row.value === null) && rows.length === measureDrafts(field, null).length;
    if (!untouched && JSON.stringify(value) !== JSON.stringify(before)) {
      await save(value);
    }
  }

  function update(key: number, change: Partial<MeasureDraft>) {
    focused.current = true;
    setDrafts((rows) => rows.map((row) => (row.key === key ? { ...row, ...change } : row)));
  }

  function add(label: string) {
    const rows = [...drafts, { key: nextKey.current++, label, side: null, value: "" }];
    setDrafts(rows);
  }

  const offered = (field.suggestions ?? []).filter((suggestion) => !drafts.some((row) => row.label.trim() === suggestion));
  const readOnly = !onSave;

  return (
    <div className="flex flex-col gap-1.5">
      <span id={id} className={LABEL}>{field.label}</span>
      <ul aria-labelledby={id} className="flex flex-col gap-2">
        {drafts.map((row, index) => {
          const parsed = parseNumber(row.value);
          return (
            <li key={row.key} className="flex flex-col gap-1">
              <div className="grid grid-cols-[1.6fr_0.9fr_0.8fr_auto] items-center gap-2 max-[600px]:grid-cols-[1fr_1fr]">
                <input
                  aria-label={`${F.measureLabel} ${index + 1}`}
                  value={row.label}
                  readOnly={readOnly}
                  maxLength={FORM_LIMITS.label}
                  onFocus={() => (focused.current = true)}
                  onChange={(event) => update(row.key, { label: event.target.value })}
                  onBlur={() => void commit(drafts)}
                  className={`${MINI} min-h-11`}
                />
                <select
                  aria-label={`${F.measureSide} ${row.label || index + 1}`}
                  value={row.side ?? ""}
                  disabled={readOnly}
                  onChange={(event) => {
                    const side = event.target.value === "" ? null : (event.target.value as "left" | "right");
                    const rows = drafts.map((item) => (item.key === row.key ? { ...item, side } : item));
                    setDrafts(rows);
                    void commit(rows);
                  }}
                  className={`${MINI} min-h-11`}
                >
                  <option value="">{F.sideNone}</option>
                  <option value="right">{SIDE_LABELS.right}</option>
                  <option value="left">{SIDE_LABELS.left}</option>
                </select>
                <input
                  aria-label={`${F.measureValue} ${[row.label, row.side ? SIDE_LABELS[row.side] : null].filter(Boolean).join(" ") || index + 1}`}
                  value={row.value}
                  readOnly={readOnly}
                  inputMode="decimal"
                  dir="ltr"
                  onFocus={() => (focused.current = true)}
                  onChange={(event) => update(row.key, { value: event.target.value })}
                  onBlur={() => void commit(drafts)}
                  className={`${MINI} min-h-11 text-end tabular-nums`}
                />
                {!readOnly && (
                  <Button
                    variant="plain"
                    size="sm"
                    className="min-h-11"
                    aria-label={`${F.removeMeasure} ${row.label || index + 1}`}
                    onClick={() => {
                      const rows = drafts.filter((item) => item.key !== row.key);
                      setDrafts(rows);
                      void commit(rows);
                    }}
                  >
                    {F.removeMeasure}
                  </Button>
                )}
              </div>
              <CompareLine
                earlier={earlier}
                current={parsed !== null && Number.isFinite(parsed) ? parsed : null}
                field={field}
                unitWord={unitWord}
                row={{ label: row.label.trim(), side: row.side }}
              />
            </li>
          );
        })}
      </ul>
      {!readOnly && (
        <div className="flex flex-wrap gap-1.5">
          <Button variant="dashed" className="min-h-11" onClick={() => add("")}>
            {F.addMeasure}
          </Button>
          {offered.map((suggestion) => (
            <Button key={suggestion} variant="plain" size="sm" className="min-h-11" onClick={() => add(suggestion)}>
              ＋ {suggestion}
            </Button>
          ))}
        </div>
      )}
      {field.unit && field.max !== undefined && field.min !== undefined && (
        <span className="text-[11.5px] text-muted">
          <bdi dir="ltr">{withUnit(field, field.min)} … {withUnit(field, field.max)}</bdi>
        </span>
      )}
      {invalid && <p role="alert" className="text-[12.5px] text-danger">{F.invalidValue}</p>}
      {failed && <SaveFailedLine />}
    </div>
  );
}

/**
 * The tooth chart: a visit with no chart yet shows the patient's latest one
 * (the card says from which day) and stores the whole chart on its first
 * change; teeth that differ from where the visit started are marked.
 */
function ChartField({ id, stored, earlier, onSave }: FieldRowProps) {
  // The field's value is the teeth themselves ({"36": [...]}, docs/schema.md's v35 additions). A chart cleared of
  // every finding is {} — which the server stores and hands back as [] — and stays cleared, unlike no answer
  // (null), which shows the patient's latest chart.
  const asChart = (teeth: unknown): Chart => (teeth !== null && typeof teeth === "object" && !Array.isArray(teeth) ? { teeth: teeth as Chart["teeth"] } : EMPTY_CHART);
  const latest = earlier.at(-1)?.value;
  const start = latest === undefined ? EMPTY_CHART : asChart(latest);
  const { value, commit, failed } = useTappedValue<unknown>(stored, onSave);
  const chart = value === null ? start : asChart(value);

  return (
    <div className="flex flex-col gap-1">
      <DentalChart
        id={id}
        chart={chart}
        base={start}
        onChange={onSave ? (next) => void commit(next.teeth) : undefined}
      />
      {failed && <SaveFailedLine />}
    </div>
  );
}
