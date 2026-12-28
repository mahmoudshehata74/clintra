import { useState } from "react";
import Ltr from "../../components/Ltr";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Field, { TextInput } from "../../components/ui/Field";
import { SheetPanelBody } from "../../components/ui/SheetPanel";
import { db } from "../../db/database";
import { addTemplateToVisit } from "../../db/prescriptions";
import { archiveTemplate, listOwnTemplates, updateTemplate } from "../../db/prescriptionTemplates";
import type { PrescriptionTemplate } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";
import Sheet from "../day/Sheet";
import SheetHeader from "../day/SheetHeader";
import { visitWorkspaceStrings as T } from "./strings";
import { addedLine, countPhrase, rxErrorMessage, RX_COUNT_FORMS } from "./workspace";

interface PrescriptionTemplatesSheetProps {
  visitId: string;
  /** The signed-in doctor's practitioner: their own lists only. */
  practitionerId: string;
  onDismiss: () => void;
  /** Said under the prescription once a list's drugs are added ("اتضاف دوائين"). */
  onAdded: (line: string) => void;
}

// `.fu-row`, as the design's saved lists lay out.
const ROW = "grid grid-cols-1 items-center gap-3 border-b border-hair py-3 last:border-b-0 min-[601px]:grid-cols-[1fr_auto]";

/**
 * "روشتات محفوظة" (screen 24's second card, docs/design-phase-2-4.md's P3):
 * the doctor's own saved lists, each added to the visit's prescription with
 * "ضيفها" (a drug already there by name is left out), or changed with
 * "عدّل": renamed, a drug taken out, or the list removed ("امسحها").
 */
export default function PrescriptionTemplatesSheet({ visitId, practitionerId, onDismiss, onAdded }: PrescriptionTemplatesSheetProps) {
  const templates = useLiveQuery(() => listOwnTemplates(db, practitionerId), [practitionerId]);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const editing = templates?.find((template) => template.id === editingId) ?? null;

  async function add(template: PrescriptionTemplate) {
    setError(null);
    try {
      const result = await addTemplateToVisit(db, visitId, template.id);
      onAdded(addedLine(result.items.length, result.skipped));
      onDismiss();
    } catch (caught) {
      setError(rxErrorMessage(caught).message);
    }
  }

  return (
    <Sheet onDismiss={onDismiss}>
      <SheetHeader title={T.rxTemplatesTitle} onDismiss={onDismiss} extra={<Badge appearance="soft" tone="copper">{T.rxTemplatesBadge}</Badge>} />
      <SheetPanelBody>
        {editing ? (
          <TemplateEditor key={editing.id} template={editing} onDone={() => setEditingId(null)} />
        ) : (
          <>
            {templates && templates.length === 0 && <p className="text-[12.5px] text-muted">{T.rxTemplatesEmpty}</p>}
            {templates && templates.length > 0 && (
              <ul aria-label={T.rxTemplatesTitle} data-support-write>
                {templates.map((template) => (
                  <li key={template.id} className={ROW}>
                    <div className="min-w-0">
                      <div className="text-sm font-semibold text-text">{template.name}</div>
                      <div className="mt-0.5 text-[11.5px] text-muted">
                        {template.items.length <= 2 ? (
                          <Ltr>{template.items.map((item) => item.name).join(" · ")}</Ltr>
                        ) : (
                          countPhrase(template.items.length, RX_COUNT_FORMS)
                        )}
                      </div>
                    </div>
                    <div className="flex flex-wrap gap-1.5 min-[601px]:justify-end">
                      <Button variant="secondary" size="sm" className="min-h-11" onClick={() => void add(template)}>
                        {T.rxTemplateAdd}
                      </Button>
                      <Button variant="plain" size="sm" className="min-h-11" onClick={() => setEditingId(template.id)}>
                        {T.rxTemplateEdit}
                      </Button>
                    </div>
                  </li>
                ))}
              </ul>
            )}
            {error && (
              <p role="alert" className="text-[12.5px] text-danger">
                {error}
              </p>
            )}
            <p className="text-[11.5px] text-muted">{T.rxTemplatesNote}</p>
          </>
        )}
      </SheetPanelBody>
    </Sheet>
  );
}

/** "عدّل": the list's name and its drugs, each with "شيل"; "احفظ", "امسحها" (archive) or "رجوع". */
function TemplateEditor({ template, onDone }: { template: PrescriptionTemplate; onDone: () => void }) {
  const [name, setName] = useState(template.name);
  const [items, setItems] = useState(template.items);
  const [error, setError] = useState<string | null>(null);

  async function run(write: () => Promise<unknown>) {
    setError(null);
    try {
      await write();
      onDone();
    } catch (caught) {
      setError(rxErrorMessage(caught).message);
    }
  }

  return (
    <form
      data-support-write
      noValidate
      className="flex flex-col gap-3"
      onSubmit={(event) => {
        event.preventDefault();
        void run(() => updateTemplate(db, template.id, { name, items }));
      }}
    >
      <Field label={T.rxSaveNameLabel} id={`rx-template-${template.id}-name`}>
        <TextInput value={name} onChange={(event) => setName(event.target.value)} />
      </Field>
      <ul aria-label={T.rxHeading} className="flex flex-col gap-1.5">
        {items.map((item, index) => (
          <li key={`${item.name}-${index}`} className="grid grid-cols-[1fr_auto] items-center gap-2.5 rounded-control border border-rule bg-field px-3 py-2">
            <div className="min-w-0">
              <div className="text-[13px] font-bold text-text">
                <Ltr>{item.name}</Ltr>
              </div>
              <div className="text-[11px] text-muted">{item.instructions}</div>
            </div>
            <Button
              variant="plain"
              size="sm"
              className="min-h-11"
              disabled={items.length === 1}
              onClick={() => setItems((current) => current.filter((_, at) => at !== index))}
            >
              {T.rxTemplateRemoveDrug}
            </Button>
          </li>
        ))}
      </ul>
      {error && (
        <p role="alert" className="text-[12.5px] text-danger">
          {error}
        </p>
      )}
      <div className="flex flex-wrap gap-2">
        <Button type="submit" variant="primary" size="sm" className="min-h-11">
          {T.rxTemplateSave}
        </Button>
        <Button variant="plain" size="sm" className="min-h-11" onClick={() => void run(() => archiveTemplate(db, template.id))}>
          {T.rxTemplateArchive}
        </Button>
        <Button variant="secondary" size="sm" className="min-h-11" onClick={onDone}>
          {T.rxTemplateBack}
        </Button>
      </div>
    </form>
  );
}
