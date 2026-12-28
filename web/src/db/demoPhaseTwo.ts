import { sha256Hex } from "../attachments/prepare";
import { demoPicture } from "../domain/pngImage";
import { GENERAL_SPECIALTY_TEMPLATE_ID } from "../domain/referenceData";
import { id } from "../domain/id";
import type { Piastres } from "../domain/money";
import { addDaysToClinicDay, cairoInstant, todayInCairo, type ClinicDay } from "../domain/time";
import { VisitSource } from "../domain/visitSource";
import { ScheduleMode } from "../domain/scheduleMode";
import { VisitStatus } from "../domain/visitStatus";
import type { ClintraDatabase } from "./database";
import { CONTRACT_FORM_DEFINITIONS, CONTRACT_SPECIALTY_TEMPLATES } from "./contractReferenceData";
import { buildDemoPrescriptions } from "./demoPrescriptions";
import { buildWeeklyHistory } from "./demoWeeklyHistory";
import { seededVisitsDate } from "./seed";
import { findGeneralFormDefinition } from "./visitForm";
import {
  CarePlanItemStatus,
  CarePlanStatus,
  FollowUpStatus,
  type CarePlan,
  type CarePlanItem,
  type FollowUp,
  type Patient,
  type Visit,
} from "./types";

/**
 * The demo clinic's rows for phases 2 and 4 (`?demo=1`,
 * docs/design-phase-2-4.md's "Demo data"): invented patients, visits and
 * follow-ups placed relative to the day the demo is opened, so every new
 * screen shows something believable that day. Every follow-up, plan and
 * lapsed visit is at least 35 days back or later than two days ahead, outside
 * "مقترح النهارده"'s follow-up window. The last two finished weeks hold both
 * doctors' visits, paid, for the weekly report and the morning summary
 * (db/demoWeeklyHistory.ts).
 * Written once, straight into the local store like the seed (db/seed.ts):
 * nothing here is pushed.
 */
export async function seedPhaseTwoDemo(db: ClintraDatabase, now: Date = new Date()): Promise<void> {
  const today = todayInCairo(now);
  // P7's demo files, hashed here: a digest awaited inside the transaction below would end it early.
  const demoFiles = await buildDemoAttachmentFiles();
  await db.transaction(
    "rw",
    [
      db.organizations, db.locations, db.practitioners, db.memberships, db.services, db.patients, db.visits, db.follow_ups,
      db.care_plans, db.care_plan_items, db.schedules, db.invoices, db.invoice_items, db.payments, db.visit_form_data,
      db.form_definitions, db.specialty_templates, db.prescription_templates, db.prescriptions, db.prescription_items,
      db.patient_clinical_profiles, db.attachments, db.attachment_blobs,
    ],
    async () => {
      if ((await db.follow_ups.count()) > 0) {
        return;
      }
      const [organization] = await db.organizations.toArray();
      const [location] = await db.locations.toArray();
      // The seed's owner is the slots doctor's login (db/seed.ts).
      const owner = (await db.memberships.toArray()).find((membership) => membership.practitioner_id != null);
      const services = await db.services.toArray();
      const practitioner = owner?.practitioner_id ? await db.practitioners.get(owner.practitioner_id) : undefined;
      if (!organization || !location || !owner || !practitioner || services.length < 2) {
        return;
      }
      const createdAt = now.toISOString();

      const patient = (fullName: string, gender: "male" | "female", phone: string | null, birthYear: number): Patient => ({
        id: id(),
        org_id: organization.id,
        full_name: fullName,
        phone,
        gender,
        birth_year: birthYear,
        note: null,
        created_at: createdAt,
        archived_at: null,
        rev: 1,
      });
      const visit = (patientId: string, day: ClinicDay, overrides: Partial<Visit> = {}): Visit => {
        const scheduledAt = cairoInstant(day, "10:00");
        return {
          id: id(),
          org_id: organization.id,
          location_id: location.id,
          practitioner_id: practitioner.id,
          patient_id: patientId,
          service_id: services[0].id,
          care_plan_item_id: null,
          visit_date: day,
          position: 1,
          scheduled_at: scheduledAt,
          unique_scheduled_at: scheduledAt,
          status: VisitStatus.Completed,
          is_overbooked: false,
          source: VisitSource.Phone,
          arrived_at: cairoInstant(day, "09:52"),
          started_at: cairoInstant(day, "10:04"),
          ended_at: cairoInstant(day, "10:16"),
          cancel_reason: null,
          rescheduled_from: null,
          created_by: owner.id,
          created_at: createdAt,
          note: null,
          rev: 1,
          ...overrides,
        };
      };
      const followUp = (origin: Visit, dueDate: ClinicDay): FollowUp => ({
        id: id(),
        org_id: organization.id,
        location_id: origin.location_id,
        patient_id: origin.patient_id,
        practitioner_id: origin.practitioner_id,
        visit_id: origin.id,
        due_date: dueDate,
        status: FollowUpStatus.Open,
        closed_reason: null,
        closed_by: null,
        closed_at: null,
        created_by: owner.id,
        created_at: origin.ended_at ?? createdAt,
        rev: 1,
      });
      const daysAgo = (days: number) => addDaysToClinicDay(today, -days);

      const huda = patient("سلوى إبراهيم", "female", "+201005550143", 1988);
      const mahmoud = patient("محمود سيد", "male", null, 1975);
      const mona = patient("رانيا سعيد", "female", "+201005550178", 1991);
      const yasser = patient("ياسر محمد", "male", "+201005550190", 1969);
      const adel = patient("عادل فؤاد", "male", "+201005550111", 1958);
      const nadia = patient("نادية سمير", "female", "+201005550122", 1983);
      await db.patients.bulkAdd([huda, mahmoud, mona, yasser, adel, nadia]);

      // Follow-ups: two overdue, one due later this week.
      const hudaVisit = visit(huda.id, daysAgo(40));
      const mahmoudVisit = visit(mahmoud.id, daysAgo(38), { scheduled_at: cairoInstant(daysAgo(38), "11:00"), unique_scheduled_at: cairoInstant(daysAgo(38), "11:00") });
      const monaVisit = visit(mona.id, daysAgo(36));
      // Lapsed: last seen more than 180 days ago, nothing since.
      const adelVisit = visit(adel.id, daysAgo(200));
      const nadiaVisit = visit(nadia.id, daysAgo(260));

      // A stalled care plan: three of six sessions done, the fourth long overdue.
      const plan: CarePlan = {
        id: id(),
        org_id: organization.id,
        location_id: location.id,
        template_id: GENERAL_SPECIALTY_TEMPLATE_ID,
        patient_id: yasser.id,
        practitioner_id: practitioner.id,
        goal: "علاج طبيعي للركبة",
        diagnosis: "خشونة الركبة اليمنى",
        planned_count: 6,
        total_price: (6 * services[1].default_price) as Piastres,
        paid: 0 as Piastres,
        status: CarePlanStatus.Active,
        started_at: cairoInstant(daysAgo(70), "10:00"),
        expected_end: cairoInstant(daysAgo(35), "00:00"),
        rev: 1,
      };
      const planVisits = [70, 63, 56].map((days) => visit(yasser.id, daysAgo(days), { service_id: services[1].id }));
      const items: CarePlanItem[] = [0, 1, 2, 3, 4, 5].map((index) => ({
        id: id(),
        care_plan_id: plan.id,
        service_id: services[1].id,
        sequence: index + 1,
        visit_id: planVisits[index]?.id ?? null,
        min_gap_days: index === 0 ? 0 : 7,
        depends_on_item_id: null,
        price: services[1].default_price,
        status: CarePlanItemStatus.Planned,
        rev: 1,
      }));

      await db.visits.bulkAdd([hudaVisit, mahmoudVisit, monaVisit, adelVisit, nadiaVisit, ...planVisits]);
      await db.follow_ups.bulkAdd([
        followUp(hudaVisit, daysAgo(20)),
        followUp(mahmoudVisit, daysAgo(16)),
        followUp(monaVisit, addDaysToClinicDay(today, 4)),
      ]);
      await db.care_plans.add(plan);
      await db.care_plan_items.bulkAdd(items);

      const queueDoctorId = (await db.schedules.toArray()).find((schedule) => schedule.mode === ScheduleMode.Queue)?.practitioner_id ?? null;
      const history = buildWeeklyHistory({
        orgId: organization.id,
        locationId: location.id,
        slotsDoctorId: practitioner.id,
        queueDoctorId: queueDoctorId === practitioner.id ? null : queueDoctorId,
        owner,
        services,
        formDefinitionId: (await findGeneralFormDefinition(db)).id,
        today,
        createdAt,
        busy: new Set((await db.visits.toArray()).map((visit) => `${visit.practitioner_id}|${visit.visit_date}`)),
      });
      await db.patients.bulkAdd(history.patients);
      await db.visits.bulkAdd(history.visits);
      await db.invoices.bulkAdd(history.invoices);
      await db.invoice_items.bulkAdd(history.invoiceItems);
      await db.payments.bulkAdd(history.payments);
      await db.visit_form_data.bulkAdd(history.forms);

      // P3: the doctor's saved lists, and سلوى's printed prescription from her visit (db/demoPrescriptions.ts).
      const prescribing = buildDemoPrescriptions({
        owner,
        practitionerId: practitioner.id,
        earlierVisit: hudaVisit,
        printedAt: hudaVisit.ended_at ?? createdAt,
        createdAt,
      });
      await db.prescription_templates.bulkAdd(prescribing.templates);
      await db.prescriptions.bulkAdd(prescribing.prescriptions);
      await db.prescription_items.bulkAdd(prescribing.items);

      // P5: كريم's clinical profile (the demo day's in-room patient), as screen 23 shows one; سلوى's too. P10: كريم agreed to
      // the visit review, so the demo's one review panel (its canned answer, "مثال جاهز") is on his visit.
      const karim = (await db.patients.toArray()).find((row) => row.full_name === "كريم فتحي");
      const profiles = [
        karim && { patient: karim.id, allergies: ["بنسلين"], conditions: ["ضغط"], medications: [{ name: "Amlodipine 5mg", dose: "قرص مرة يوميًا" }] },
        { patient: huda.id, allergies: [], conditions: ["سكر"], medications: [{ name: "Metformin 500mg", dose: null }] },
      ].filter((row) => row !== undefined);
      await db.patient_clinical_profiles.bulkAdd(
        profiles.map((row) => ({
          id: id(), org_id: organization.id, patient_id: row.patient, allergies: row.allergies, no_known_allergies: row.allergies.length === 0,
          chronic_conditions: row.conditions, current_medications: row.medications, updated_by: owner.id, updated_at: createdAt, rev: 1,
          ...(row.patient === karim?.id ? { review_consent: "yes" as const, review_consent_by: owner.id, review_consent_at: createdAt } : {}),
        })),
      );

      // P6: the queue doctor fills the physiotherapy form; ياسمين (her in-room patient on the seed's day) had two
      // sessions with her before it, so that visit's form shows how pain and movement went. And one form of the
      // clinic's own.
      const physio = CONTRACT_SPECIALTY_TEMPLATES.find((template) => template.key === "physiotherapy");
      const physioForm = physio && CONTRACT_FORM_DEFINITIONS.find((definition) => definition.template_id === physio.id && definition.is_current);
      const yasmin = (await db.patients.toArray()).find((row) => row.full_name === "ياسمين توفيق");
      if (physio && physioForm && yasmin && queueDoctorId && queueDoctorId !== practitioner.id) {
        await db.specialty_templates.put(physio);
        await db.form_definitions.put(physioForm);
        await db.practitioners.update(queueDoctorId, { specialty_id: physio.id });
        const sessions = [
          { days: 14, pain: 7, bend: 85, straighten: -15, power: 3 },
          { days: 7, pain: 5, bend: 95, straighten: -10, power: 3 },
        ];
        for (const session of sessions) {
          // A queue visit: no time slot, so no unique_scheduled_at; after that day's own queue (the seed's day can be
          // one of these), below the weekly history's positions.
          const day = addDaysToClinicDay(seededVisitsDate(today), -session.days);
          const taken = await db.visits.where("[practitioner_id+visit_date]").equals([queueDoctorId, day]).toArray();
          const position = taken.filter((row) => row.position < 100).reduce((last, row) => Math.max(last, row.position), 0) + 1;
          const { unique_scheduled_at: _slot, ...earlier } = visit(yasmin.id, day, {
            practitioner_id: queueDoctorId, scheduled_at: null, position, service_id: services[1].id,
          });
          void _slot;
          await db.visits.add(earlier);
          await db.visit_form_data.add({
            id: id(), visit_id: earlier.id, form_definition_id: physioForm.id, rev: 1,
            data: {
              pain: session.pain,
              range_of_motion: [
                { label: "ثني الركبة", side: "right", value: session.bend },
                { label: "فرد الركبة", side: "right", value: session.straighten },
              ],
              muscle_power: [{ label: "العضلة الرباعية", side: "right", value: session.power }],
              done: ["تمارين تقوية", "موجات فوق صوتية"],
              home_exercises: "رفع الساق مفرودة 3 × 10، مرتين في اليوم",
            },
          });
        }
      }
      const clinicFormId = id();
      await db.specialty_templates.add({
        id: clinicFormId, org_id: organization.id, key: `clinic_${clinicFormId.replace(/-/g, "")}`, name: "جلدية", generation: "none",
        default_count: null, gap_days: null, resource_type: null, pricing_mode: "per_item", stall_days: null, unit_label: "زيارة",
        provider_label: "دكتور", archived_at: null, rev: 1,
      });
      await db.form_definitions.add({
        id: id(), template_id: clinicFormId, version: 1, is_current: true, rev: 1,
        schema: {
          version: 2,
          fields: [
            { key: "f_site0001", label: "موضع الإصابة", type: "text" },
            { key: "f_skin0001", label: "نوع البشرة", type: "choice", options: ["دهنية", "جافة", "مختلطة", "حساسة"] },
            { key: "f_sevr0001", label: "شدة الحالة", type: "scale", compare: true, lowerIsBetter: true },
            { key: "f_done0001", label: "العلاج اللي اتعمل", type: "multi", options: ["ليزر", "تقشير", "حقن"] },
          ],
        },
      });

      // P7: سلوى's attachments (screen 29): a chest x-ray and a blood test from her visit, and a photo still waiting to upload.
      const attachmentRows = demoFiles.map((file) => ({
        id: id(), org_id: organization.id, location_id: location.id, patient_id: huda.id, visit_id: file.fromVisit ? hudaVisit.id : null,
        kind: file.kind, title: file.title, taken_on: file.fromVisit ? hudaVisit.visit_date : daysAgo(1), mime: file.mime, size_bytes: file.file.size,
        sha256: file.sha256, width: file.width, height: file.height, has_thumb: file.thumb !== null, created_by: owner.id,
        created_at: createdAt, removed_at: null, removed_by: null, rev: 1,
      }));
      await db.attachments.bulkAdd(attachmentRows);
      await db.attachment_blobs.bulkAdd(attachmentRows.flatMap((row, index) => {
        const file = demoFiles[index];
        const parts: ["file" | "thumb", Blob | null][] = [["file", file.file], ["thumb", file.thumb]];
        return parts.flatMap(([part, blob]) => (blob ? [{
          id: `${row.id}:${part}`, attachment_id: row.id, part, blob, size: blob.size, state: file.state, refusal: null, used_at: createdAt,
        }] : []));
      }));
    },
  );
}

/** The demo's invented files: pictures drawn in code (domain/pngImage.ts) and a one-page PDF. */
async function buildDemoAttachmentFiles() {
  const pdf = new Blob([[
    "%PDF-1.4",
    "1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj",
    "3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj",
    "trailer<</Root 1 0 R>>",
    "%%EOF",
    "",
  ].join("\n")], { type: "application/pdf" });
  const files = [
    { kind: "xray" as const, title: "أشعة صدر", fromVisit: true, state: "uploaded" as const, mime: "image/png" as const,
      file: new Blob([demoPicture(320, 240, [24, 28, 34])], { type: "image/png" }), thumb: new Blob([demoPicture(160, 120, [24, 28, 34])], { type: "image/png" }),
      width: 320, height: 240 },
    { kind: "lab" as const, title: "تحليل دم", fromVisit: true, state: "uploaded" as const, mime: "application/pdf" as const,
      file: pdf, thumb: null, width: null, height: null },
    { kind: "photo" as const, title: "الركبة قبل", fromVisit: false, state: "waiting" as const, mime: "image/png" as const,
      file: new Blob([demoPicture(320, 240, [92, 70, 58])], { type: "image/png" }), thumb: new Blob([demoPicture(160, 120, [92, 70, 58])], { type: "image/png" }),
      width: 320, height: 240 },
  ];
  return Promise.all(files.map(async (file) => ({ ...file, sha256: await sha256Hex(file.file) })));
}
