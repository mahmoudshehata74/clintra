import identityStrings from "../auth/identityStrings";
import { PaymentMethod, type Payment, type SyncReview } from "../db/types";
import { isRefusedGroupReview, type RefusedGroupPayload } from "./syncGroups";
import { findMessageTemplate } from "../domain/messageTemplates";
import { formatPiastresForDisplay, type Piastres } from "../domain/money";
import { formatSlashDayMonth } from "../domain/slashDate";
import { clockTimeInCairo } from "../domain/time";
import { formatReceiptNumber } from "../screens/day/invoiceNumber";
import { dayScreenStrings } from "../screens/day/strings";
import { DISPLACED_BY_SERVER_REASON, SERVER_UNIQUE_CONFLICT_REASON, type DisplacedPayload } from "./pullCollisions";

/** The rejection reason of a visit whose slot another device booked first. */
export const SLOT_TAKEN_REASON = "conflict_slot_taken";

// Every syncable table (sync/syncableTables.ts — reviewSummary.test.ts holds
// each one to a label here), so no assistant ever reads a raw English table
// name. "device" is the one non-syncable entry: the sync engine's own
// device_series_conflict row (sync/engine.ts's recordDeviceSeries), never an
// op.
const ENTITY_LABELS: Record<string, string> = {
  attachments: "مرفق",
  care_plan_items: "جلسة في خطة رعاية",
  care_plans: "خطة رعاية",
  cash_close: "إقفال اليوم",
  day_state: "حالة اليوم",
  follow_ups: "متابعة",
  prescription_templates: "روشتة محفوظة",
  patient_clinical_profiles: "البيانات الطبية للمريض",
  invoice_items: "بند في فاتورة",
  invoices: "فاتورة",
  membership_locations: "فرع موظف",
  membership_practitioners: "طبيب تابع لموظف",
  memberships: "موظف",
  message_templates: "قالب رسالة",
  messages: "رسالة",
  patients: "مريض",
  payments: "دفعة",
  practitioner_locations: "فرع طبيب",
  practitioners: "بيانات طبيب",
  prescription_items: "دواء في وصفة",
  prescriptions: "وصفة",
  schedule_exceptions: "إجازة أو مواعيد استثنائية",
  schedules: "مواعيد العمل",
  service_price_overrides: "سعر خاص لخدمة",
  services: "خدمة",
  visit_form_data: "نموذج الزيارة",
  visit_form_revisions: "تعديل نموذج زيارة",
  visit_links: "لينك تأكيد",
  turn_settings: "إعدادات الدور",
  visits: "زيارة",
  device: "الجهاز",
};

// Every reason api/app/Support/Sync/SyncOpApplier.php's `rejected(...)`
// can actually produce, plus FakeTransport's own generic one — see
// api/docs/rls.md's "The sync push endpoint" — and the pull side's own
// displaced_by_server (sync/pullCollisions.ts). server_unique_conflict is
// labelled in describeSyncReview, since its label carries the reference code.
const REASON_LABELS: Record<string, string> = {
  [DISPLACED_BY_SERVER_REASON]: "النسخة دي اتشالت لأن جهاز تاني سبقها على السيرفر",
  [SLOT_TAKEN_REASON]: "الميعاد ده اتحجز من جهاز تاني",
  conflict_already_exists: "السجل ده موجود بالفعل على السيرفر",
  conflict_day_closed: "اليوم ده مقفول، مينفعش يتعدّل",
  conflict_stale_rev: "حد غيّر البيانات دي قبلك",
  doctor_taken: "الدكتور ده مربوط بحساب تاني بالفعل",
  last_owner: "لازم يفضل للعيادة صاحب واحد على الأقل شغّال",
  pin_change_not_allowed: "الرقم السري متغيّرش — لازم يتعمل من الجهاز الأساسي وانت متصل",
  series_mismatch: "الرقم ده مش من سلسلة أرقام الجهاز ده",
  number_immutable: "الرقم ده اتطبع، مينفعش يتغيّر",
  conflict_number_taken: "الرقم ده متسجّل قبل كده على السيرفر",
  conflict_visit_has_prescription: "الزيارة دي ليها وصفة بالفعل من جهاز تاني",
  prescription_printed: "الوصفة دي اتطبعت، مينفعش تتعدّل",
  practitioner_not_editable: "بيانات الطبيب دي مينفعش تتغيّر من الجهاز، غير الاسم واللقب ورقم النقابة",
  column_not_writable: "الجزء ده من البيانات مينفعش يتغيّر من الجهاز، فالتغيير ده مش هيوصل",
  payment_location_mismatch: "الدفعة دي لازم تتسجّل في نفس فرع الفاتورة",
  payment_amount_invalid: "مبلغ الدفعة لازم يكون أكبر من صفر",
  practitioner_profile_invalid: "بيانات الطبيب دي ناقصة أو غلط: الاسم مطلوب ورقم النقابة 50 حرف بالكتير",
  message_immutable: "الرسالة دي اتسجّلت ومينفعش تتغيّر أو تتمسح، غير علامة الإرسال",
  message_invalid: "الرسالة دي ناقصة أو غلط: لازم يكون ليها نص ورقم موبايل صحيح",
  template_invalid: "القالب ده مش صالح: لازم يكون ليه نص، 4000 حرف بالكتير",
  care_plan_immutable: "خطط الرعاية وجلساتها مينفعش تتمسح، والجلسة مينفعش تتنقل لخطة أو خدمة أو ترتيب تاني",
  care_plan_invalid: "بيانات خطة الرعاية دي مش صالحة: الحالة غلط أو الزيارة مش لنفس المريض والطبيب",
  follow_up_invalid: "المتابعة دي مش صالحة: التاريخ لازم يكون بعد يوم الزيارة، وتتحدّد والمريض في الكشف أو بعد ما يخلص",
  conflict_visit_has_follow_up: "الزيارة دي اتحدّدلها متابعة من جهاز تاني",
  follow_up_immutable: "المتابعة مينفعش تتمسح",
  attachment_immutable: "المرفق مينفعش يتمسح، بيتشال بس",
  visit_link_immutable: "لينك التأكيد مينفعش يتغيّر",
  visit_link_invalid: "لينك التأكيد ماتعملش: الزيارة عدّت أو اتلغت",
  patient_invalid: "النوع أو سنة الميلاد مش صح: النوع ذكر أو أنثى، والسنة من 1900 لحد السنة دي",
  schedule_invalid: "مواعيد العمل دي مش صالحة: آخرها 6 الصبح، والنهاية مينفعش تبقى هي البداية",
  schedule_overlap: "مواعيد العمل دي داخلة في مواعيد تانية لنفس الدكتور",
  turn_settings_invalid: "إعدادات الدور مش صح: التنبيه من 1 لحد 4، والفرع لازم يكون من فروع العيادة",
  turn_settings_immutable: "إعدادات الدور ماتتمسحش، تتقفل بس",
  attachment_invalid: "المرفق ده مش صالح: الاسم لحد 120 حرف، والنوع صورة أو PDF لحد 8 ميجا",
  // An attachment's bytes the server refused (sync/attachmentUploader.ts): the file stays on this device.
  quota_exceeded: "مساحة المرفقات بتاعة العيادة خلصت، والملف لسه على الجهاز ده",
  attachment_size: "حجم الملف مش زي ما اتسجّل، والملف لسه على الجهاز ده",
  attachment_hash: "الملف اتغيّر قبل ما يترفع، والملف لسه على الجهاز ده",
  attachment_type: "نوع الملف مش مسموح، والملف لسه على الجهاز ده",
  attachment_exists: "اترفع ملف تاني بنفس المرفق، والملف ده لسه على الجهاز ده",
  attachment_removed: "المرفق اتشال قبل ما الملف يترفع، والملف لسه على الجهاز ده",
  attachment_row_refused: "بيانات المرفق ماتقبلتش، والملف لسه على الجهاز ده",
  prescription_template_invalid: "الروشتة المحفوظة دي مش صالحة: لازم يكون ليها اسم، ومن دوا لـ20 دوا",
  prescription_template_immutable: "الروشتة المحفوظة مينفعش تتمسح، بتتشال بس",
  conflict_template_name_taken: "فيه روشتة محفوظة تانية بنفس الاسم",
  clinical_profile_invalid: "البيانات الطبية دي مش صالحة: الحساسية والأمراض 20 بالكتير، والأدوية 30",
  clinical_profile_immutable: "البيانات الطبية للمريض مينفعش تتمسح",
  conflict_patient_has_profile: "المريض ده اتسجّلت بياناته الطبية من جهاز تاني",
  invalid_form_value: "قيمة في نموذج الزيارة مش صالحة",
  prescription_item_invalid: "مدة الدوا دي مش صالحة: من يوم لـ730 يوم، أو مستمر من غير عدد أيام",
  actor_not_in_org: "الموظف المسجّل على التغيير ده مش من موظفين العيادة، فالتغيير ده مش هيوصل",
  conflict: "فيه تعارض في البيانات",
  unknown_entity: "السيرفر مبيستقبلش النوع ده من البيانات، فالتغيير ده مش هيوصل",
  invoice_has_payment: "الفاتورة دي اتدفع فيها، مينفعش تتعدّل",
  op_id_reused: "العملية دي اتبعتت قبل كده بمحتوى مختلف",
  // Clinical corrections (docs/design-clinical-corrections.md section 7).
  correction_required:
    "الزيارة دي اتقفلت قبل ما التعديل ده يوصل، والتعديل بعد القفل محتاج سبب. افتح الزيارة واعمل «تعديل»",
  correction_not_allowed: "تعديل الزيارة بعد ما تتقفل لطبيب الزيارة أو صاحب العيادة بس",
  correction_invalid: "التعديل ده مش مطابق لآخر نسخة من نموذج الزيارة، أو معاه تغييرات تانية، فماتحفظش",
  revision_immutable: "سجل التعديلات مينفعش يتغيّر أو يتمسح",
  // Per-person identity (docs/design-identity-permissions.md section 4):
  // what the server refuses once an organization's sign-in is enforced.
  proof_invalid: identityStrings.proof_invalid,
  proof_missing: identityStrings.proof_missing,
  actor_deactivated: identityStrings.actor_deactivated,
  actor_mismatch: identityStrings.actor_mismatch,
  permission_denied: identityStrings.permission_denied,
  invalid_vitals: "راجع أرقام العلامات الحيوية للزيارة",
  form_not_for_visit: "النموذج ده مش نموذج دكتور الزيارة، أو الزيارة ليها نموذج منه قبل كده",
  permission_escalation: identityStrings.permission_escalation,
  support_read_only: "جهاز الدعم للقراءة بس، مفيش تغيير بيتحفظ منه",
};

/** A correction group another device's correction of the same form beat to the server (conflict_stale_rev). */
export const CORRECTION_STALE_LABEL =
  "حد عدّل نموذج الزيارة ده قبلك من جهاز تاني، فتعديلك ماتحفظش. افتح الزيارة وشوف آخر نسخة، ولو لسه محتاج تعدّل اعمل «تعديل» تاني";

// An unknown_entity row names a table the server does not sync (a users op
// queued before staff were added on the server, say), which has no label of
// its own; it reads as plain "بيانات", never the raw table name.
const UNKNOWN_ENTITY_LABEL = "بيانات";

/**
 * A short, stable, quotable reference the assistant can read out over the
 * phone to support — derived from the review row's own id, never stored
 * separately, so there is nothing extra to keep in sync. Deliberately not
 * the raw `reason` string: docs/sync-plan.md's Q11 already established
 * this same principle for a `failed` op's escalation
 * (sync/engine.ts's describeFailedOpEscalation), and this closes the
 * matching gap for a `rejected` one — no assistant ever sees a SQLSTATE,
 * an English error string, or any other raw machine code, recognised or
 * not.
 */
function referenceCodeFor(review: SyncReview): string {
  return review.id.slice(0, 8).toUpperCase();
}

const PAYMENT_METHOD_LABELS: Record<PaymentMethod, string> = {
  [PaymentMethod.Cash]: dayScreenStrings.paymentMethodCash,
  [PaymentMethod.Card]: dayScreenStrings.paymentMethodCard,
  [PaymentMethod.Wallet]: dayScreenStrings.paymentMethodWallet,
  [PaymentMethod.Transfer]: dayScreenStrings.paymentMethodTransfer,
};

/**
 * Every payment a displaced_by_server row removed — the displaced row itself
 * when it is a payment, and every payment among its descendants (a displaced
 * visit's invoice's, a displaced invoice's) — in the order they were
 * recorded. Empty for any other review.
 */
export function displacedPayments(review: SyncReview): Payment[] {
  if (review.reason !== DISPLACED_BY_SERVER_REASON) {
    return [];
  }
  const { row, children } = review.payload as DisplacedPayload;
  const rows = [
    ...(review.entity === "payments" ? [row] : []),
    ...children.filter((child) => child.entity === "payments").map((child) => child.row),
  ] as unknown as Payment[];
  return rows.sort((a, b) => a.created_at.localeCompare(b.created_at));
}

/** One displaced payment, as the assistant re-enters it: "200.00 ج.م كاش (RCP-B-12)". */
function describePayment(payment: Payment): string {
  const method = PAYMENT_METHOD_LABELS[payment.method] ?? payment.method;
  return `${formatPiastresForDisplay(payment.amount)} ${method} (${formatReceiptNumber(payment)})`;
}

/** A queue reorder another device's reorder beat to the server (sync/syncGroups.ts): put back, the other order kept. */
export const QUEUE_REORDER_REFUSED_LABEL = "ترتيب الدور — اتغيّر من جهاز تاني قبل ما ترتيبك يوصل، فرجع زي ما اتعمل هناك";

/** A switch between slots and queue (db/scheduleModeSwitch.ts) another device's change beat to the server: put back whole. */
export const MODE_SWITCH_REFUSED_LABEL = "نظام الحجز (مواعيد أو دور) — اتغيّر من جهاز تاني قبل ما تغييرك يوصل، فرجع زي ما اتعمل هناك";

/** A care plan session booked from "احجز كل الجلسات" that another device's booking beat to its slot (db/bookAllSessions.ts). */
export const SESSION_BOOKING_REFUSED_LABEL = "جلسة من خطة رعاية — الميعاد اتحجز من جهاز تاني قبل ما الحجز يوصل، فالجلسة رجعت مقترحة: احجزها تاني من الخطة";

/**
 * A refused group that booked one care plan session (db/bookAllSessions.ts):
 * its visit and the session's link, or null for any other review.
 */
export function refusedSessionBooking(review: SyncReview): { visit: Record<string, unknown>; sequence: number | null } | null {
  if (!isRefusedGroupReview(review)) {
    return null;
  }
  const group = (review.payload as RefusedGroupPayload).group;
  const visitOp = group.find((op) => op.entity === "visits");
  const linkOp = group.find(
    (op) => op.entity === "care_plan_items" && (op.payload as Record<string, unknown> | null)?.visit_id === visitOp?.entity_id,
  );
  if (!visitOp || !linkOp || visitOp.payload === null) {
    return null;
  }
  const sequence = (linkOp.payload as Record<string, unknown>).sequence;
  return { visit: visitOp.payload as Record<string, unknown>, sequence: typeof sequence === "number" ? sequence : null };
}

/**
 * A short human-readable summary of one sync_review row, for the
 * needs-review list. Money is never displaced silently: a displaced row that
 * took payments with it names each one (amount, method, receipt number) and
 * says how to put them back, since none of them will reach the server.
 */
export function describeSyncReview(review: SyncReview): string {
  // A refused group (sync/syncGroups.ts): one line for the whole change —
  // a mode switch when it changed a schedule row, else a queue move.
  if (isRefusedGroupReview(review)) {
    const group = (review.payload as RefusedGroupPayload).group;
    if (refusedSessionBooking(review)) {
      return review.reason === SLOT_TAKEN_REASON
        ? SESSION_BOOKING_REFUSED_LABEL
        : `${ENTITY_LABELS.care_plan_items} — ${REASON_LABELS[review.reason] ?? `فيه مشكلة تقنية — كود المرجع: ${referenceCodeFor(review)}`}`;
    }
    if (group.some((op) => op.entity === "visit_form_revisions")) {
      const line =
        review.reason === "conflict_stale_rev"
          ? CORRECTION_STALE_LABEL
          : (REASON_LABELS[review.reason] ?? `فيه مشكلة تقنية — كود المرجع: ${referenceCodeFor(review)}`);
      return `${ENTITY_LABELS.visit_form_revisions} — ${line}`;
    }
    return group.some((op) => op.entity === "schedules") ? MODE_SWITCH_REFUSED_LABEL : QUEUE_REORDER_REFUSED_LABEL;
  }
  const entityLabel =
    ENTITY_LABELS[review.entity] ?? (review.reason === "unknown_entity" ? UNKNOWN_ENTITY_LABEL : review.entity);
  const payments = displacedPayments(review);
  if (payments.length > 0) {
    return (
      `${entityLabel} — ${REASON_LABELS[DISPLACED_BY_SERVER_REASON]}. ` +
      `فيه دفعات اتحصّلت عليها ومش هتوصل للسيرفر: ${payments.map(describePayment).join("، ")}. ` +
      "احجز للمريض من جديد وسجّل الدفعة تاني، واكتب رقم الإيصال القديم في ملاحظة الدفعة."
    );
  }
  const reasonLabel =
    review.reason === SERVER_UNIQUE_CONFLICT_REASON
      ? `تعارض محتاج مراجعة من الدعم — كود المرجع: ${referenceCodeFor(review)}`
      : (REASON_LABELS[review.reason] ?? `فيه مشكلة تقنية — كود المرجع: ${referenceCodeFor(review)}`);
  return `${entityLabel} — ${reasonLabel}`;
}

/**
 * The reviews a displacement closed for the same rows (DisplacedPayload's
 * `superseded`, e.g. the create's own rejection), as one line — so what the
 * assistant was asked before is not lost when only "تمام" is left. Null when
 * it closed none, and for any other review.
 */
export function describeSupersededReviews(review: SyncReview): string | null {
  if (review.reason !== DISPLACED_BY_SERVER_REASON) {
    return null;
  }
  const superseded = (review.payload as DisplacedPayload).superseded ?? [];
  if (superseded.length === 0) {
    return null;
  }
  const labels = [...new Set(superseded.map((entry) => REASON_LABELS[entry.reason] ?? REASON_LABELS.conflict))];
  return `كانت مستنية مراجعة قبل كده: ${labels.join("، ")}`;
}

/**
 * What a displaced_by_server row held, in a line the assistant can act on
 * (re-enter it, or tell the patient): a prescription's drug names, a
 * template's name, a visit's patient and time, a day's delay or a cash
 * close's total. Null for any other review, and for an entity with nothing
 * more to say than its label (a visit's form). `patientNames` maps patient
 * id to name, for a displaced visit.
 */
export function describeDisplacedContent(review: SyncReview, patientNames: ReadonlyMap<string, string>): string | null {
  if (review.reason !== DISPLACED_BY_SERVER_REASON) {
    return null;
  }
  const { row, children } = review.payload as DisplacedPayload;

  switch (review.entity) {
    case "prescriptions": {
      const drugs = children
        .filter((child) => child.entity === "prescription_items")
        .map((child) => child.row as { name: string; position: number })
        .sort((a, b) => a.position - b.position)
        .map((item) => item.name);
      return drugs.length > 0 ? `الأدوية: ${drugs.join("، ")}` : "وصفة من غير أدوية";
    }
    case "message_templates": {
      const key = row.key as string;
      return `القالب: ${findMessageTemplate(key)?.name ?? key}`;
    }
    case "visits":
      return describeVisitLine(row, patientNames);
    case "day_state":
      return `تأخير ${row.delay_minutes as number} دقيقة`;
    case "patient_clinical_profiles": {
      // What this device had and the server's row replaced, so the doctor can enter it again.
      const list = (value: unknown) => (Array.isArray(value) ? value : []);
      const medications = list(row.current_medications).map((medication) => (medication as { name: string }).name);
      const parts = [
        list(row.allergies).length > 0 ? `حساسية: ${list(row.allergies).join("، ")}` : null,
        list(row.chronic_conditions).length > 0 ? `أمراض مزمنة: ${list(row.chronic_conditions).join("، ")}` : null,
        medications.length > 0 ? `أدوية حالية: ${medications.join("، ")}` : null,
      ].filter((part) => part !== null);
      return parts.length > 0 ? parts.join(" · ") : "من غير بيانات";
    }
    case "attachments":
      return typeof row.title === "string" ? `المرفق: ${row.title}` : null;
    case "cash_close":
      return `المحصّل ${formatPiastresForDisplay(row.total_collected as Piastres)}`;
    default:
      return null;
  }
}

function stringifyFieldValue(value: unknown): string {
  if (value === null || value === undefined) {
    return "—";
  }
  if (typeof value === "object") {
    return JSON.stringify(value);
  }
  return String(value);
}

export interface ReviewFieldDiff {
  field: string;
  mine: string;
  server: string;
}

/**
 * Every field that differs between two versions of the same row, for the
 * review sheet's side-by-side comparison (docs/sync-plan.md's Q6: "the
 * assistant must see what she is choosing between before choosing").
 * Generic across entity types (visits, patients, day_state, ...) rather
 * than a per-entity layout — docs/reference/clintra-screens.html has no
 * screen for this flow at all (checked: no "مراجعة تعارض" design exists;
 * "screen 17" is the staff/permissions settings table, unrelated). A
 * field present on only one side is shown against "—", not hidden.
 */
export function describeReviewFieldDiffs(mine: unknown, server: unknown): ReviewFieldDiff[] {
  const mineObj = (mine ?? {}) as Record<string, unknown>;
  const serverObj = (server ?? {}) as Record<string, unknown>;
  const fields = Array.from(new Set([...Object.keys(mineObj), ...Object.keys(serverObj)])).sort();

  const diffs: ReviewFieldDiff[] = [];
  for (const field of fields) {
    const mineValue = stringifyFieldValue(mineObj[field]);
    const serverValue = stringifyFieldValue(serverObj[field]);
    if (mineValue !== serverValue) {
      diffs.push({ field, mine: mineValue, server: serverValue });
    }
  }
  return diffs;
}

/** A visit as one line: "{patient} — الساعة {h:mm}", or "{patient} — دور {n}" for a queue visit. */
function describeVisitLine(row: Record<string, unknown>, patientNames: ReadonlyMap<string, string>): string {
  const patient = patientNames.get(row.patient_id as string) ?? "مريض";
  const scheduledAt = row.scheduled_at as string | null;
  return scheduledAt ? `${patient} — الساعة ${clockTimeInCairo(scheduledAt)}` : `${patient} — دور ${row.position as number}`;
}

/**
 * The booking a slot conflict is about (conflict_slot_taken: this device's
 * visit, refused because another device took the slot first), in the same
 * line a displaced visit shows — so the review says which booking before
 * the assistant keeps or removes it. Null for any other review.
 */
export function describeLostBooking(review: SyncReview, patientNames: ReadonlyMap<string, string>): string | null {
  // A session of "احجز كل الجلسات": its visit is inside the group, and the line names the session too.
  const session = refusedSessionBooking(review);
  if (session) {
    const day = session.visit.visit_date as string;
    const line = `${describeVisitLine(session.visit, patientNames)} · ${formatSlashDayMonth(day)}`;
    return session.sequence === null ? line : `${line} · جلسة ${session.sequence}`;
  }
  if (review.reason !== SLOT_TAKEN_REASON || review.entity !== "visits" || review.payload === null) {
    return null;
  }
  return describeVisitLine(review.payload as Record<string, unknown>, patientNames);
}

/** What a refused correction, or a refused late write of a completed visit's form, was about. */
export interface LostCorrection {
  visitId: string;
  /** The text this device had and the server did not take. */
  complaint: string;
  diagnosis: string;
  /** Screen 23's fields (v34), present only when the lost text held them. */
  exam?: string;
  investigations?: string;
  /** The correction's reason; null for a late autosave, which had none. */
  reason: string | null;
}

function formText(data: unknown): Pick<LostCorrection, "complaint" | "diagnosis" | "exam" | "investigations"> {
  const record = (data ?? {}) as Record<string, unknown>;
  const text = (value: unknown) => (typeof value === "string" ? value : "");
  const exam = text(record.exam);
  const investigations = text(record.investigations);
  return {
    complaint: text(record.complaint),
    diagnosis: text(record.diagnosis),
    ...(exam ? { exam } : {}),
    ...(investigations ? { investigations } : {}),
  };
}

/**
 * A correction review's visit and lost text: a refused correction group (its
 * revision's corrected text and reason) or a refused late autosave of a
 * completed visit's form (correction_required, the row's latest local text).
 * Null for any other review. The review sheet shows the text only to whoever
 * reads clinical text (domain/clinicalAccess.ts), with "افتح الزيارة".
 */
export function lostCorrectionOf(review: SyncReview): LostCorrection | null {
  if (isRefusedGroupReview(review)) {
    const revision = (review.payload as RefusedGroupPayload).group.find((op) => op.entity === "visit_form_revisions");
    if (!revision) {
      return null;
    }
    const row = (revision.payload ?? {}) as { visit_id?: unknown; new_data?: unknown; reason?: unknown };
    if (typeof row.visit_id !== "string") {
      return null;
    }
    return { visitId: row.visit_id, ...formText(row.new_data), reason: typeof row.reason === "string" ? row.reason : null };
  }
  if (review.entity === "visit_form_data" && review.reason === "correction_required") {
    const row = (review.payload ?? {}) as { visit_id?: unknown; data?: unknown };
    if (typeof row.visit_id !== "string") {
      return null;
    }
    return { visitId: row.visit_id, ...formText(row.data), reason: null };
  }
  return null;
}
