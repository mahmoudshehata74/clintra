import { id } from "../domain/id";
import { parseRxDuration } from "../domain/rxDuration";
import { normaliseDrugName } from "../domain/rxRunOut";
import { cairoYear } from "../domain/time";
import { VisitStatus } from "../domain/visitStatus";
import { resolveActingMembership } from "./actingMembership";
import type { ClintraDatabase } from "./database";
import { getMintingSeries, numberMarkKey, reserveNextNumber } from "./deviceRegistration";
import { runAtomicMutations } from "./mutate";
import { AuditAction, type Membership, type Prescription, type PrescriptionItem, type Visit } from "./types";
import { findGeneralFormDefinition, findVisitFormData, readVisitFormValues } from "./visitForm";

/**
 * Every refusal the prescription writers below can throw, as the thrown
 * Error's message. Each one is raised before anything is written: the
 * checks run inside the write's own transaction, ahead of its first write,
 * so a refusal leaves no row, no audit_log row and no sync_ops row behind.
 * getMintingSeries' device_series_unknown (db/deviceRegistration.ts) is the
 * one refusal raised outside it, before the transaction even opens.
 */
export const PrescriptionError = {
  VisitNotFound: "visit_not_found",
  /** The visit is not in_room or completed, so it cannot get a new prescription. */
  VisitNotPrescribable: "visit_not_prescribable",
  /** The acting membership is not the visit's own practitioner. */
  NotPrescriber: "not_prescriber",
  /** The prescription has been printed: it and its items are locked. */
  Printed: "prescription_printed",
  /** A prescription with no items cannot be printed. */
  Empty: "prescription_empty",
  PrescriptionNotFound: "prescription_not_found",
  ItemNotFound: "prescription_item_not_found",
  NameRequired: "prescription_item_name_required",
  InstructionsRequired: "prescription_item_instructions_required",
  /** "كرّر آخر وصفة" with no earlier prescription of the patient that has a drug. */
  NoPreviousPrescription: "no_previous_prescription",
  /** "ضيفها" for a saved list that is gone or archived. */
  TemplateNotFound: "template_not_found",
} as const;

export type PrescriptionError = (typeof PrescriptionError)[keyof typeof PrescriptionError];

/** What the doctor types for one drug line. The optional fields read as null when left out or blank. */
export interface PrescriptionItemFields {
  name: string;
  form?: string | null;
  instructions: string;
  duration?: string | null;
  note?: string | null;
}

type ItemValues = Pick<PrescriptionItem, "name" | "form" | "instructions" | "duration" | "note"> & {
  duration_days: number | null;
  is_ongoing: boolean;
};

/**
 * The visit statuses a new prescription may be written for: during the
 * consultation (in_room) or after it (completed). Every other status —
 * not yet seen (booked, confirmed, arrived) or never seen (cancelled,
 * no_show, rescheduled) — refuses. An existing prescription keeps taking
 * items whatever its visit's status, until it is printed.
 */
const PRESCRIBABLE_STATUSES: ReadonlySet<VisitStatus> = new Set([VisitStatus.InRoom, VisitStatus.Completed]);

function optionalText(value: string | null | undefined): string | null {
  const trimmed = value?.trim() ?? "";
  return trimmed === "" ? null : trimmed;
}

/**
 * Trims every field; refuses an empty name or instructions, and stores any
 * other blank field as null. The duration's number of days and its
 * "مستمر" are read from its text (domain/rxDuration.ts): the text is what
 * prints, the number what the run-out check reads.
 */
function normaliseItemFields(fields: PrescriptionItemFields): ItemValues {
  const name = fields.name.trim();
  if (name === "") {
    throw new Error(PrescriptionError.NameRequired);
  }
  const instructions = fields.instructions.trim();
  if (instructions === "") {
    throw new Error(PrescriptionError.InstructionsRequired);
  }
  const duration = optionalText(fields.duration);
  const { days, ongoing } = parseRxDuration(duration);
  return {
    name,
    form: optionalText(fields.form),
    instructions,
    duration,
    duration_days: days,
    is_ongoing: ongoing,
    note: optionalText(fields.note),
  };
}

/**
 * Only the visit's own practitioner writes its prescription. Enforced here,
 * on the device, for every writer below; the server's RLS admits anyone in
 * scope of the visit, a known v1 gap (docs/schema.md's v17 additions).
 */
function assertPrescriber(actor: Membership, visit: Visit): void {
  if (actor.practitioner_id === null || actor.practitioner_id !== visit.practitioner_id) {
    throw new Error(PrescriptionError.NotPrescriber);
  }
}

function assertNotPrinted(prescription: Prescription): void {
  if (prescription.printed_at !== null) {
    throw new Error(PrescriptionError.Printed);
  }
}

/** Reads a prescription and its visit for a write, refusing a missing one or a writer who is not its prescriber. */
async function loadForWrite(
  db: ClintraDatabase,
  prescriptionId: string,
  actor: Membership,
): Promise<{ prescription: Prescription; visit: Visit }> {
  const prescription = await db.prescriptions.get(prescriptionId);
  if (!prescription) {
    throw new Error(PrescriptionError.PrescriptionNotFound);
  }
  const visit = await db.visits.get(prescription.visit_id);
  if (!visit) {
    throw new Error(PrescriptionError.VisitNotFound);
  }
  assertPrescriber(actor, visit);
  return { prescription, visit };
}

export interface AddPrescriptionItemResult {
  prescription: Prescription;
  item: PrescriptionItem;
  /** The prescription's own create, when this call created it; null when it already existed. */
  prescriptionAuditLogId: string | null;
  itemAuditLogId: string;
}

/**
 * Adds one drug to a visit's prescription, creating the prescription itself
 * on the first one. Both writes share one transaction, so a prescription
 * never exists without the item it was created for.
 *
 * The prescription's number is minted exactly as an invoice's
 * (db/visitCompletion.ts): inside this device's own number series, as the
 * max number for (location_id, issued_year, series) + 1, read inside the
 * write's own transaction, together with the device's high-water mark
 * (reserveNextNumber), so a displaced prescription's number is never minted
 * again. The series is read before the transaction opens,
 * and only when the visit has no prescription yet — a device that does not
 * know its series (device_series_unknown) can still add to a prescription
 * that already exists, and refuses a new one with nothing written.
 *
 * The item goes after the last one: position is the highest position so far
 * + 1, so removing an item never renumbers the rest and a new item never
 * reuses a removed one's position.
 */
export async function addPrescriptionItem(
  db: ClintraDatabase,
  visitId: string,
  fields: PrescriptionItemFields,
): Promise<AddPrescriptionItemResult> {
  const values = normaliseItemFields(fields);
  const result = await addItemsToVisit(db, visitId, { kind: "lines", lines: [values] }, { skipNamesPresent: false });
  return {
    prescription: result.prescription!,
    item: result.items[0],
    prescriptionAuditLogId: result.prescriptionAuditLogId,
    itemAuditLogId: result.itemAuditLogIds[0],
  };
}

/** What addItemsToVisit copies: lines it is given, the patient's last earlier prescription, or a saved list. */
type LinesSource = { kind: "lines"; lines: ItemValues[] } | { kind: "last" } | { kind: "template"; templateId: string };

export interface AddItemsResult {
  /** The visit's prescription after the write; null only when nothing was added and it has none. */
  prescription: Prescription | null;
  items: PrescriptionItem[];
  prescriptionAuditLogId: string | null;
  itemAuditLogIds: string[];
  /** Lines left out because the prescription already names the drug (normalised name). */
  skipped: number;
}

/**
 * Adds drug lines to a visit's prescription in one transaction, creating
 * the prescription itself, numbered, with the first (addPrescriptionItem's
 * doc says how). `source` is read inside that transaction, so what is copied
 * and what is written are one consistent read: plain lines, the patient's
 * last earlier prescription ("كرّر آخر وصفة"), or a saved list of the
 * acting practitioner's ("ضيفها"). With `skipNamesPresent`, a
 * line whose drug the prescription already names (normaliseDrugName), or an
 * earlier line of the same call names, is left out; when nothing is left no
 * prescription is created and nothing is written.
 *
 * Every read is written inline in the transaction's callback: an async
 * helper's own promise is enough to lose Dexie's transaction zone.
 */
async function addItemsToVisit(
  db: ClintraDatabase,
  visitId: string,
  source: LinesSource,
  options: { skipNamesPresent: boolean },
): Promise<AddItemsResult> {
  const actor = await resolveActingMembership(db);
  const existing = await db.prescriptions.where("visit_id").equals(visitId).first();
  const series = existing ? null : await getMintingSeries(db);

  return runAtomicMutations(
    db,
    [db.visits, db.prescriptions, db.prescription_items, db.device, db.prescription_templates],
    async (write) => {
      const visit = await db.visits.get(visitId);
      if (!visit) {
        throw new Error(PrescriptionError.VisitNotFound);
      }
      assertPrescriber(actor, visit);

      let prescription = await db.prescriptions.where("visit_id").equals(visitId).first();
      if (prescription) {
        assertNotPrinted(prescription);
      } else if (!PRESCRIBABLE_STATUSES.has(visit.status)) {
        throw new Error(PrescriptionError.VisitNotPrescribable);
      }

      // Never `await` a plain value here: only Dexie's own promises keep the transaction's zone.
      const present: PrescriptionItem[] = [];
      if (prescription) {
        present.push(...(await db.prescription_items.where("prescription_id").equals(prescription.id).toArray()));
      }
      const names = new Set(present.map((item) => normaliseDrugName(item.name)));
      let wanted: ItemValues[];
      if (source.kind === "lines") {
        wanted = source.lines;
      } else if (source.kind === "last") {
        const candidates = (await db.prescriptions.where("patient_id").equals(visit.patient_id).toArray()).filter(
          (candidate) => candidate.visit_id !== visit.id,
        );
        const candidateIds = candidates.map((candidate) => candidate.id);
        const visitIds = candidates.map((candidate) => candidate.visit_id);
        const candidateItems = candidateIds.length === 0 ? [] : await db.prescription_items.where("prescription_id").anyOf(candidateIds).toArray();
        const candidateVisits = visitIds.length === 0 ? [] : await db.visits.bulkGet(visitIds);
        const last = pickLastPrescription(candidates, candidateVisits, candidateItems);
        if (!last) {
          throw new Error(PrescriptionError.NoPreviousPrescription);
        }
        wanted = last.items.map(itemValuesOf);
      } else {
        const template = await db.prescription_templates.get(source.templateId);
        if (!template || template.archived_at !== null) {
          throw new Error(PrescriptionError.TemplateNotFound);
        }
        if (template.practitioner_id !== actor.practitioner_id) {
          throw new Error(PrescriptionError.NotPrescriber);
        }
        wanted = template.items.map(itemValuesOf);
      }
      const adding: ItemValues[] = [];
      for (const values of wanted) {
        const name = normaliseDrugName(values.name);
        if (options.skipNamesPresent && names.has(name)) {
          continue;
        }
        names.add(name);
        adding.push(values);
      }
      const skipped = wanted.length - adding.length;
      if (adding.length === 0) {
        return { prescription: prescription ?? null, items: [], prescriptionAuditLogId: null, itemAuditLogIds: [], skipped };
      }

      let prescriptionAuditLogId: string | null = null;
      if (!prescription) {
        if (series === null) {
          // It existed when the series was skipped and is gone now (a pulled
          // delete landed in between): refuse rather than mint without a series.
          throw new Error(PrescriptionError.PrescriptionNotFound);
        }
        // Written inline, not through a helper: the transaction must stay in Dexie's own promises.
        const now = new Date().toISOString();
        const issuedYear = cairoYear(now);
        const atLocation = await db.prescriptions.where("location_id").equals(visit.location_id).toArray();
        const number = await reserveNextNumber(
          db,
          numberMarkKey("prescription", visit.location_id, series, issuedYear),
          atLocation
            .filter((candidate) => candidate.issued_year === issuedYear && candidate.series === series)
            .reduce((max, candidate) => Math.max(max, candidate.number), 0),
        );
        prescription = {
          id: id(),
          org_id: visit.org_id,
          location_id: visit.location_id,
          visit_id: visit.id,
          patient_id: visit.patient_id,
          practitioner_id: visit.practitioner_id,
          series,
          issued_year: issuedYear,
          number,
          diagnosis: null,
          printed_at: null,
          created_by: actor.id,
          created_at: now,
          rev: 1,
        };
        prescriptionAuditLogId = await write({
          table: db.prescriptions,
          entity: "prescriptions",
          entityId: prescription.id,
          action: AuditAction.Create,
          before: null,
          after: prescription,
          actorMembershipId: actor.id,
          orgId: visit.org_id,
        });
      }

      let position = present.reduce((max, candidate) => Math.max(max, candidate.position), 0);
      const items: PrescriptionItem[] = [];
      const itemAuditLogIds: string[] = [];
      for (const values of adding) {
        position += 1;
        const item: PrescriptionItem = { id: id(), prescription_id: prescription.id, ...values, position, rev: 1 };
        itemAuditLogIds.push(
          await write({
            table: db.prescription_items,
            entity: "prescription_items",
            entityId: item.id,
            action: AuditAction.Create,
            before: null,
            after: item,
            actorMembershipId: actor.id,
            orgId: visit.org_id,
          }),
        );
        items.push(item);
      }
      return { prescription, items, prescriptionAuditLogId, itemAuditLogIds, skipped };
    },
  );
}

/**
 * A drug line as it is copied ("كرّر آخر وصفة", a saved list): what the
 * doctor typed, as stored, with its days read again from its text — as
 * every save reads them — so a line written before the number existed
 * still carries one.
 */
export function itemValuesOf(item: Pick<PrescriptionItem, "name" | "form" | "instructions" | "duration" | "note">): ItemValues {
  const { days, ongoing } = parseRxDuration(item.duration);
  return {
    name: item.name,
    form: item.form,
    instructions: item.instructions,
    duration: item.duration,
    duration_days: days,
    is_ongoing: ongoing,
    note: item.note,
  };
}

/**
 * The patient's most recent prescription with a drug, of any practitioner
 * of the clinic, other than the asking visit's (the caller leaves it out) —
 * what "كرّر آخر وصفة" copies. Most recent by its visit's day, then by when
 * it was written. Pure, so the visit sheet's button and the writer read the
 * same one.
 */
export function pickLastPrescription(
  prescriptions: readonly Prescription[],
  visits: readonly (Pick<Visit, "id" | "visit_date"> | undefined)[],
  items: readonly PrescriptionItem[],
): { prescription: Prescription; items: PrescriptionItem[]; visitDate: string | null } | null {
  const dayOf = new Map(visits.filter((visit) => visit !== undefined).map((visit) => [visit.id, visit.visit_date]));
  const ordered = prescriptions
    .map((prescription) => ({
      prescription,
      visitDate: dayOf.get(prescription.visit_id) ?? null,
      items: items.filter((item) => item.prescription_id === prescription.id).sort((a, b) => a.position - b.position),
    }))
    .filter((candidate) => candidate.items.length > 0)
    .sort(
      (a, b) =>
        (b.visitDate ?? "").localeCompare(a.visitDate ?? "") || b.prescription.created_at.localeCompare(a.prescription.created_at),
    );
  return ordered[0] ?? null;
}

/**
 * "كرّر آخر وصفة" (docs/design-phase-2-4.md, P3): copies the drug lines of
 * the patient's most recent earlier prescription (pickLastPrescription) into
 * this visit's, in one transaction, leaving out a drug the prescription
 * already names. Nothing is printed or locked. Returns how many were added
 * and how many left out; refuses with no_previous_prescription when there is
 * nothing to copy.
 */
export async function repeatLastPrescription(db: ClintraDatabase, visitId: string): Promise<AddItemsResult> {
  return addItemsToVisit(db, visitId, { kind: "last" }, { skipNamesPresent: true });
}

/**
 * "ضيفها": adds a saved list of the acting practitioner's to the visit's
 * prescription, in one transaction, leaving out a drug the prescription
 * already names (the design's "دوا موجود بنفس الاسم مابيتكررش"). The lines
 * can then be edited before printing.
 */
export async function addTemplateToVisit(db: ClintraDatabase, visitId: string, templateId: string): Promise<AddItemsResult> {
  return addItemsToVisit(db, visitId, { kind: "template", templateId }, { skipNamesPresent: true });
}

/**
 * Replaces one drug line's fields (position and prescription stay). Returns
 * the audit_log id of the write, or null when the normalised fields equal
 * the stored ones — then nothing is written at all.
 */
export async function updatePrescriptionItem(
  db: ClintraDatabase,
  itemId: string,
  fields: PrescriptionItemFields,
): Promise<string | null> {
  const values = normaliseItemFields(fields);
  const actor = await resolveActingMembership(db);

  return runAtomicMutations(db, [db.visits, db.prescriptions, db.prescription_items], async (write) => {
    const before = await db.prescription_items.get(itemId);
    if (!before) {
      throw new Error(PrescriptionError.ItemNotFound);
    }
    const { prescription, visit } = await loadForWrite(db, before.prescription_id, actor);
    assertNotPrinted(prescription);

    const after: PrescriptionItem = { ...before, ...values };
    if ((Object.keys(values) as (keyof ItemValues)[]).every((field) => before[field] === after[field])) {
      return null;
    }

    return write({
      table: db.prescription_items,
      entity: "prescription_items",
      entityId: itemId,
      action: AuditAction.Update,
      before,
      after,
      actorMembershipId: actor.id,
      orgId: visit.org_id,
    });
  });
}

/**
 * Removes one drug line — a real delete, queued for sync as one. The other
 * items keep their positions. Removing the last item leaves the numbered
 * prescription in place (its number stays used); it just cannot be printed
 * while it is empty.
 */
export async function removePrescriptionItem(db: ClintraDatabase, itemId: string): Promise<string> {
  const actor = await resolveActingMembership(db);

  return runAtomicMutations(db, [db.visits, db.prescriptions, db.prescription_items], async (write) => {
    const before = await db.prescription_items.get(itemId);
    if (!before) {
      throw new Error(PrescriptionError.ItemNotFound);
    }
    const { prescription, visit } = await loadForWrite(db, before.prescription_id, actor);
    assertNotPrinted(prescription);

    return write({
      table: db.prescription_items,
      entity: "prescription_items",
      entityId: itemId,
      action: AuditAction.Delete,
      before,
      after: null,
      actorMembershipId: actor.id,
      orgId: visit.org_id,
    });
  });
}

export interface MarkPrescriptionPrintedResult {
  prescription: Prescription;
  /** The print's audit_log id on the first print; null on every later one, which writes nothing. */
  auditLogId: string | null;
}

export interface MarkPrescriptionPrintedOptions {
  /**
   * The print sheet's "اطبع التشخيص" (default on). Off, the first print
   * snapshots no diagnosis, so paper — this print and every reprint —
   * carries none. The snapshot is what was printed, so the choice needs no
   * column of its own. Ignored by every later print.
   */
  printDiagnosis?: boolean;
}

/**
 * Records a print. The first one sets printed_at and snapshots the visit's
 * diagnosis, as the general visit form holds it right now
 * (readVisitFormValues; a blank diagnosis, or one the print left off, is
 * stored as null), into the
 * prescription — from then on the prescription and its items are locked
 * (prescription_printed), here and on the server. Every later print changes
 * nothing: no write, no audit_log row, no sync op; it returns the
 * prescription as it was printed. An empty prescription cannot be printed
 * (prescription_empty).
 */
export async function markPrescriptionPrinted(
  db: ClintraDatabase,
  prescriptionId: string,
  options: MarkPrescriptionPrintedOptions = {},
): Promise<MarkPrescriptionPrintedResult> {
  const actor = await resolveActingMembership(db);

  return runAtomicMutations(
    db,
    [db.visits, db.prescriptions, db.prescription_items, db.specialty_templates, db.form_definitions, db.visit_form_data],
    async (write) => {
      const { prescription, visit } = await loadForWrite(db, prescriptionId, actor);
      if (prescription.printed_at !== null) {
        return { prescription, auditLogId: null };
      }

      if ((await db.prescription_items.where("prescription_id").equals(prescriptionId).count()) === 0) {
        throw new Error(PrescriptionError.Empty);
      }

      const formDefinition = await findGeneralFormDefinition(db);
      const { diagnosis } = readVisitFormValues(await findVisitFormData(db, visit.id, formDefinition.id));
      const after: Prescription = {
        ...prescription,
        printed_at: new Date().toISOString(),
        diagnosis: options.printDiagnosis === false ? null : optionalText(diagnosis),
      };

      const auditLogId = await write({
        table: db.prescriptions,
        entity: "prescriptions",
        entityId: prescriptionId,
        action: AuditAction.Update,
        before: prescription,
        after,
        actorMembershipId: actor.id,
        orgId: visit.org_id,
      });
      return { prescription: after, auditLogId };
    },
  );
}
