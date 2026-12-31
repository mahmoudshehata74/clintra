import { useEffect, useRef, useState, type FormEvent } from "react";
import { createPortal } from "react-dom";
import SlashDate from "../../components/SlashDate";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Field, { TextInput } from "../../components/ui/Field";
import { SheetPanelBody, SheetPanelFoot } from "../../components/ui/SheetPanel";
import ToggleGroup from "../../components/ui/ToggleGroup";
import { prepareAttachment, PrepareError, type PreparedFile } from "../../attachments/prepare";
import { isSupportMode } from "../../auth/supportMode";
import { useGuardedActingMembership } from "../../auth/useActingMembership";
import { addAttachment, AttachmentError, canChangeAttachment, removeAttachment } from "../../db/attachments";
import { db } from "../../db/database";
import { AttachmentKind, type Attachment, type AttachmentBlob } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";
import { calendarDayInCairo } from "../../domain/time";
import Sheet from "../day/Sheet";
import SheetHeader from "../day/SheetHeader";
import { useAttachmentFile } from "./attachmentFiles";
import { attachmentStrings as A } from "./strings";

const KIND_LABELS: Readonly<Record<AttachmentKind, string>> = {
  photo: A.kindPhoto,
  xray: A.kindXray,
  lab: A.kindLab,
  report: A.kindReport,
  other: A.kindOther,
};

interface PanelData {
  attachments: Attachment[];
  blobs: Map<string, AttachmentBlob>;
}

interface AttachmentsPanelProps {
  patientId: string;
  /** The patient's name, for the heading. */
  patientName: string;
  /** Where a new attachment is recorded: the visit's branch, or this device's. */
  locationId: string | null;
  /** The visit it is added from, if any. */
  visitId?: string | null;
  /** Reads clinical content (domain/clinicalAccess.ts): only then thumbnails show and a file opens. */
  readsContent: boolean;
}

/**
 * The patient's مرفقات (docs/design-phase-2-4.md, P7; screen 29): camera
 * and file inputs, then the grid, newest first — each card its thumbnail
 * (or "صورة" / "PDF"), its kind, "مستني النت" while it waits to upload, its
 * title and date. The front desk adds and sees title, kind and date, never
 * the content.
 */
export default function AttachmentsPanel({ patientId, patientName, locationId, visitId = null, readsContent }: AttachmentsPanelProps) {
  const [picked, setPicked] = useState<{ file: Blob; isPdf: boolean } | null>(null);
  const [viewing, setViewing] = useState<string | null>(null);
  const camera = useRef<HTMLInputElement>(null);
  const files = useRef<HTMLInputElement>(null);
  const data = useLiveQuery<PanelData>(async () => {
    const attachments = (await db.attachments.where("patient_id").equals(patientId).toArray())
      .filter((row) => !row.removed_at)
      .sort((a, b) => b.taken_on.localeCompare(a.taken_on) || b.created_at.localeCompare(a.created_at));
    const blobs = await db.attachment_blobs.where("attachment_id").anyOf(attachments.map((row) => row.id)).toArray();
    return { attachments, blobs: new Map(blobs.map((blob) => [blob.id, blob])) };
  }, [patientId]);
  const canAdd = locationId !== null && !isSupportMode();

  function onPick(event: { target: HTMLInputElement }) {
    const file = event.target.files?.[0];
    event.target.value = "";
    if (file) {
      setPicked({ file, isPdf: file.type === "application/pdf" });
    }
  }

  return (
    <section aria-label={`${A.headingPrefix} ${patientName}`} className="flex flex-col gap-3 px-[18px] py-4">
      {canAdd && (
        // `.drop`
        <div className="flex flex-wrap items-center gap-2 rounded-card border border-dashed border-rule bg-field px-3.5 py-3">
          <Button variant="primary" size="sm" className="min-h-11" onClick={() => camera.current?.click()}>
            {A.camera}
          </Button>
          <Button variant="plain" size="sm" className="min-h-11" onClick={() => files.current?.click()}>
            {A.pickFile}
          </Button>
          <span className="text-[12px] text-muted">{A.limits}</span>
          <input ref={camera} type="file" accept="image/*" capture="environment" className="hidden" aria-label={A.camera} onChange={onPick} />
          <input ref={files} type="file" accept="image/*,application/pdf" className="hidden" aria-label={A.pickFile} onChange={onPick} />
        </div>
      )}
      {data && data.attachments.length === 0 && <p className="py-6 text-center text-xs text-muted">{A.empty}</p>}
      {data && data.attachments.length > 0 && (
        // `.att-grid`
        <ul className="grid grid-cols-[repeat(auto-fill,minmax(140px,1fr))] gap-2.5">
          {data.attachments.map((row) => (
            <li key={row.id}>
              <AttachmentCard
                attachment={row}
                fileBlob={data.blobs.get(`${row.id}:file`)}
                readsContent={readsContent}
                onOpen={readsContent ? () => setViewing(row.id) : undefined}
              />
            </li>
          ))}
        </ul>
      )}
      {picked && locationId && (
        <NewAttachmentSheet
          picked={picked.file}
          patientId={patientId}
          visitId={visitId}
          locationId={locationId}
          onDone={() => setPicked(null)}
        />
      )}
      {viewing && data && (
        <AttachmentViewer
          attachments={data.attachments}
          startId={viewing}
          onDismiss={() => setViewing(null)}
        />
      )}
    </section>
  );
}

function AttachmentCard({ attachment, fileBlob, readsContent, onOpen }: { attachment: Attachment; fileBlob: AttachmentBlob | undefined; readsContent: boolean; onOpen?: () => void }) {
  const isPdf = attachment.mime === "application/pdf";
  const thumb = useAttachmentFile(attachment.id, "thumb", readsContent && attachment.has_thumb);
  const waiting = fileBlob?.state === "waiting";
  const refused = fileBlob?.state === "refused";
  const body = (
    <>
      {/* `.att .ph` */}
      <div className="relative flex aspect-[4/3] items-center justify-center overflow-hidden rounded-t-card bg-field text-xs font-semibold text-muted">
        {thumb.kind === "ready" ? <img src={thumb.url} alt="" className="size-full object-cover" /> : <span>{isPdf ? A.pdfPlaceholder : A.photoPlaceholder}</span>}
        <span className="absolute start-1.5 top-1.5 flex gap-1">
          <Badge appearance="soft" tone="copper">{KIND_LABELS[attachment.kind]}</Badge>
          {waiting && <Badge appearance="soft" tone="warning">{A.waiting}</Badge>}
          {refused && <Badge appearance="soft" tone="danger">{A.refused}</Badge>}
        </span>
      </div>
      <div className="px-2.5 py-2 text-start">
        <div className="truncate text-[13px] font-semibold text-text">{attachment.title ?? "—"}</div>
        <div className="text-[11.5px] text-muted tabular-nums">
          <SlashDate>{attachment.taken_on}</SlashDate>
        </div>
      </div>
    </>
  );
  const frame = "block w-full overflow-hidden rounded-card border border-rule bg-card";
  return onOpen ? (
    <button type="button" onClick={onOpen} aria-label={`${attachment.title ?? ""} · ${KIND_LABELS[attachment.kind]}`} className={`${frame} cursor-pointer appearance-none p-0 font-[inherit] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green`}>
      {body}
    </button>
  ) : (
    <div className={frame}>{body}</div>
  );
}

function errorLine(caught: unknown): string {
  switch (caught instanceof Error ? caught.message : "") {
    case AttachmentError.Title:
      return A.errorTitle;
    case AttachmentError.TakenOn:
      return A.errorTakenOn;
    case PrepareError.Unsupported:
      return A.errorUnsupported;
    case PrepareError.Heic:
      return A.errorHeic;
    case PrepareError.TooLarge:
      return A.errorTooLarge;
    default:
      return A.errorFailed;
  }
}

/** "مرفق جديد": the preview, kind, name and date, then "احفظ". The file is prepared once the kind is known (an x-ray keeps more detail). */
function NewAttachmentSheet({ picked, patientId, visitId, locationId, onDone }: { picked: Blob; patientId: string; visitId: string | null; locationId: string; onDone: () => void }) {
  const [kind, setKind] = useState<AttachmentKind>(AttachmentKind.Photo);
  const [title, setTitle] = useState("");
  const [takenOn, setTakenOn] = useState<string>(calendarDayInCairo());
  // The file as prepared, and for which size it was drawn: an x-ray's 2600 px or 2000 px for anything else.
  const [prepared, setPrepared] = useState<{ sizeClass: "xray" | "other"; file: PreparedFile } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [preview, setPreview] = useState<string | null>(null);

  // Prepared again when the kind changes between an x-ray and anything else (their sizes differ).
  const sizeClass = kind === AttachmentKind.Xray ? "xray" : "other";
  useEffect(() => {
    let cancelled = false;
    let url: string | null = null;
    prepareAttachment(picked, sizeClass)
      .then((file) => {
        if (cancelled) return;
        setPrepared({ sizeClass, file });
        if (file.mime !== "application/pdf") {
          url = URL.createObjectURL(file.file);
          setPreview(url);
        }
      })
      .catch((caught: unknown) => {
        if (!cancelled) setError(errorLine(caught));
      });
    return () => {
      cancelled = true;
      if (url) URL.revokeObjectURL(url);
    };
  }, [picked, sizeClass]);

  // "احفظ" waits for the file drawn for the kind now picked, never one drawn for the kind before.
  const ready = prepared !== null && prepared.sizeClass === sizeClass ? prepared : null;

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!ready) return;
    setSaving(true);
    setError(null);
    try {
      await addAttachment(db, { patientId, visitId, locationId, kind, title, takenOn }, ready.file);
      onDone();
    } catch (caught) {
      setError(errorLine(caught));
    } finally {
      setSaving(false);
    }
  }

  return createPortal(
    <Sheet onDismiss={onDone}>
      <SheetHeader title={A.newTitle} onDismiss={onDone} />
      <form onSubmit={(event) => void submit(event)} noValidate>
        <SheetPanelBody>
          <div className="flex flex-col gap-3">
            <div aria-label={A.previewLabel} className="flex aspect-[4/3] items-center justify-center overflow-hidden rounded-card border border-rule bg-field text-xs text-muted">
              {preview ? <img src={preview} alt={A.previewLabel} className="size-full object-contain" /> : prepared ? A.pdfPlaceholder : error ? "" : A.preparing}
            </div>
            <div className="flex flex-col gap-1">
              <span className="text-xs font-bold text-muted">{A.kindLabel}</span>
              <ToggleGroup
                variant="chip"
                label={A.kindLabel}
                value={kind}
                onChange={setKind}
                chipClassName="min-h-11"
                options={Object.values(AttachmentKind).map((value) => ({ value, label: KIND_LABELS[value] }))}
              />
            </div>
            <div className="grid gap-3 min-[601px]:grid-cols-2">
              <Field id="attachment-title" label={A.titleLabel}>
                <TextInput value={title} maxLength={120} onChange={(event) => setTitle(event.target.value)} />
              </Field>
              <Field id="attachment-taken-on" label={A.takenOnLabel}>
                <TextInput value={takenOn} dir="ltr" inputMode="numeric" variant="mono" onChange={(event) => setTakenOn(event.target.value)} />
              </Field>
            </div>
            {error && (
              <p role="alert" className="text-[12.5px] font-semibold text-danger">
                {error}
              </p>
            )}
            <p className="text-[12px] text-muted">{A.note}</p>
          </div>
        </SheetPanelBody>
        <SheetPanelFoot>
          <Button type="submit" variant="primary" className="min-h-11 flex-1" disabled={!ready || saving}>
            {A.save}
          </Button>
          <Button variant="secondary" className="min-h-11" onClick={onDone}>
            {A.cancel}
          </Button>
        </SheetPanelFoot>
      </form>
    </Sheet>,
    document.body,
  );
}

/** The viewer: the image with zoom, the previous and next attachment; a PDF opens by downloading it. */
function AttachmentViewer({ attachments, startId, onDismiss }: { attachments: Attachment[]; startId: string; onDismiss: () => void }) {
  const [index, setIndex] = useState(() => Math.max(0, attachments.findIndex((row) => row.id === startId)));
  const [zoom, setZoom] = useState(1);
  const [confirming, setConfirming] = useState(false);
  const [removeFailed, setRemoveFailed] = useState(false);
  const actor = useGuardedActingMembership();
  const current = attachments[Math.min(index, attachments.length - 1)];
  const file = useAttachmentFile(current?.id ?? null, "file", current !== undefined);
  if (!current) {
    return null;
  }
  const isPdf = current.mime === "application/pdf";
  const go = (delta: number) => {
    setIndex((value) => (value + delta + attachments.length) % attachments.length);
    setZoom(1);
    setConfirming(false);
  };

  return createPortal(
    <Sheet onDismiss={onDismiss} size="lg">
      <SheetHeader title={current.title ?? A.viewerTitle} onDismiss={onDismiss} />
      <SheetPanelBody>
        <div className="flex flex-col gap-3">
          <p className="text-[12px] text-muted">
            {KIND_LABELS[current.kind]} · <SlashDate>{current.taken_on}</SlashDate>
          </p>
          <div data-scroll-x className="flex min-h-[240px] items-center justify-center overflow-auto rounded-card border border-rule bg-field">
            {file.kind === "loading" && <span className="text-xs text-muted">{A.loadingFile}</span>}
            {file.kind === "unavailable" && <span className="px-4 text-center text-xs text-muted">{A.unavailable}</span>}
            {file.kind === "denied" && <span className="text-xs text-danger">{A.denied}</span>}
            {file.kind === "ready" && !isPdf && (
              <img src={file.url} alt={current.title ?? ""} style={{ width: `${zoom * 100}%` }} className="max-w-none" />
            )}
            {file.kind === "ready" && isPdf && (
              <div className="flex flex-col items-center gap-2 p-4">
                <span className="text-xs text-muted">{A.openPdf}</span>
                <a href={file.url} download={`${current.title ?? "attachment"}.pdf`} className="inline-flex min-h-11 items-center rounded-control bg-green px-4 text-[13px] font-semibold text-on-fill">
                  {A.download}
                </a>
              </div>
            )}
          </div>
        </div>
      </SheetPanelBody>
      <SheetPanelFoot>
        {attachments.length > 1 && (
          <>
            <Button variant="secondary" size="sm" className="min-h-11" onClick={() => go(-1)}>{A.previous}</Button>
            <Button variant="secondary" size="sm" className="min-h-11" onClick={() => go(1)}>{A.next}</Button>
          </>
        )}
        {!isPdf && (
          <>
            <Button variant="plain" size="sm" className="min-h-11" disabled={zoom >= 4} onClick={() => setZoom((value) => Math.min(4, value * 1.5))}>{A.zoomIn}</Button>
            <Button variant="plain" size="sm" className="min-h-11" disabled={zoom <= 1} onClick={() => setZoom((value) => Math.max(1, value / 1.5))}>{A.zoomOut}</Button>
          </>
        )}
        {actor && canChangeAttachment(actor, current) && !isSupportMode() && (
          confirming ? (
            <Button
              variant="danger"
              size="sm"
              className="ms-auto min-h-11"
              onClick={() =>
                void removeAttachment(db, current.id).then(
                  // The removed one leaves the list, so the same place now shows the next.
                  () => (attachments.length > 1 ? setConfirming(false) : onDismiss()),
                  () => setRemoveFailed(true),
                )
              }
            >
              {A.removeYes}
            </Button>
          ) : (
            <Button variant="plain" size="sm" className="ms-auto min-h-11" onClick={() => setConfirming(true)}>{A.remove}</Button>
          )
        )}
      </SheetPanelFoot>
      {confirming && <p role="status" className="px-5 pb-3 text-[12.5px] text-text">{A.removeConfirm}</p>}
      {removeFailed && <p role="alert" className="px-5 pb-3 text-[12.5px] text-danger">{A.errorFailed}</p>}
    </Sheet>,
    document.body,
  );
}
