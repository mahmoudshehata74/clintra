import { latestResponses } from "../../domain/visitResponses";
import { useEffect, useState } from "react";
import { useIdentityAccess } from "../../auth/permissions";
import Button from "../../components/ui/Button";
import Card, { CardBody, CardFooter } from "../../components/ui/Card";
import { db } from "../../db/database";
import type { Membership } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";
import { findGeneralFormDefinition, readVisitFormValues } from "../../db/visitForm";
import { readsClinicalText } from "../../domain/clinicalAccess";
import { staffName } from "../../domain/staffName";
import { addDaysToClinicDay, type ClinicDay } from "../../domain/time";
import { VisitStatus } from "../../domain/visitStatus";
import DayTiles from "../day/DayTiles";
import { OPEN_SYNC_REVIEW_EVENT } from "../day/SyncStatusChip";
import { buildFollowUpsModel, type FollowUpsTab } from "../followUps/followUpsModel";
import { canSeeReports, fixedPractitionerId } from "../reports/reportsModel";
import { buildMorningSummary, MISSING_DIAGNOSIS_DAYS, morningClosedKey, type MorningLine, type MorningSummary as Summary } from "./morningSummaryModel";
import { morningStrings as M } from "./strings";

export interface MorningSummaryProps {
  membership: Membership;
  /** The doctor whose day it is; null for an owner with no practitioner (every doctor's rows). */
  practitionerId: string | null;
  /** The clinic day on screen (App.tsx's ticking day): the card comes back, and recounts, when it changes. */
  today: ClinicDay;
  /** Opens a visit's form; without it (the owner's dashboard) the missing-diagnosis line is left out. */
  onOpenVisitForm?: (visitId: string) => void;
  onOpenFollowUps: (tab: FollowUpsTab) => void;
  onOpenOwedInvoices: () => void;
  /** The branch whose appointments today count: the doctor's screen's; null (the owner's dashboard) for every branch. */
  locationId: string | null;
  /** Changes when the card should count again (the doctor's screen closes a visit form). */
  refreshKey?: unknown;
}

/**
 * "ملخص الصبح" (screen 22, docs/design-phase-2-4.md's P2): `.mor` with the
 * greeting, the day and the first appointment; `.tiles`; then one `.dec-row`
 * per "محتاج منك" line that has something, each opening its place; and
 * "اقفله لحد بكرة", which hides it for this member on this device until the
 * next day (a device preference, never synced). Money needs reports.view;
 * the missing-diagnosis line needs a clinical reader. Works offline.
 */
export default function MorningSummary({
  membership,
  practitionerId,
  today,
  onOpenVisitForm,
  onOpenFollowUps,
  onOpenOwedInvoices,
  locationId,
  refreshKey,
}: MorningSummaryProps) {
  const [closeFailed, setCloseFailed] = useState(false);
  const access = useIdentityAccess();
  const money = access.allows("reports.view", canSeeReports(membership));
  const clinical = onOpenVisitForm !== undefined && access.allows("clinical.view", readsClinicalText(membership));

  const closedOn = useLiveQuery(async () => (await db.preferences.get(morningClosedKey(membership.id)))?.value ?? "", [membership.id]);
  // Read once when the card shows, and again when the day, the branch or `refreshKey` changes —
  // not on every write: on the doctor's screen every arrival, call-in and payment is a write.
  const [summary, setSummary] = useState<Summary | undefined>(undefined);
  useEffect(() => {
    let current = true;
    void (async () => {
    const [patients, visits, invoices, invoiceItems, payments, practitioners, services, followUps, carePlans, carePlanItems, messages,
      reviews, locationLinks, practitionerLinks, user, definition, responses] = await Promise.all([
      db.patients.toArray(), db.visits.toArray(), db.invoices.toArray(), db.invoice_items.toArray(), db.payments.toArray(),
      db.practitioners.toArray(), db.services.toArray(), db.follow_ups.toArray(), db.care_plans.toArray(), db.care_plan_items.toArray(),
      db.messages.toArray(), db.sync_review.toArray(), db.membership_locations.toArray(), db.membership_practitioners.toArray(),
      db.users.get(membership.user_id), findGeneralFormDefinition(db), db.visit_responses.toArray(),
    ]);
    const since = addDaysToClinicDay(today, -(MISSING_DIAGNOSIS_DAYS - 1));
    const recentIds = visits
      .filter((visit) => visit.status === VisitStatus.Completed && visit.visit_date >= since)
      .map((visit) => visit.id);
    const forms = recentIds.length === 0 ? [] : await db.visit_form_data.where("visit_id").anyOf(recentIds).toArray();
    const diagnosisByVisitId = new Map(
      forms.filter((form) => form.form_definition_id === definition.id).map((form) => [form.visit_id, readVisitFormValues(form).diagnosis]),
    );
    const now = new Date();
    const followUpsModel = buildFollowUpsModel({
      followUps, visits, patients, carePlans, carePlanItems,
      practitionerNames: new Map(practitioners.map((practitioner) => [practitioner.id, practitioner.full_name])),
      serviceNames: new Map(services.map((service) => [service.id, service.name])),
      messages,
      access: {
        membership,
        listedLocationIds: new Set(locationLinks.filter((link) => link.membership_id === membership.id).map((link) => link.location_id)),
        listedPractitionerIds: new Set(practitionerLinks.filter((link) => link.membership_id === membership.id).map((link) => link.practitioner_id)),
      },
      now,
    });
    const doctor = practitionerId ? practitioners.find((practitioner) => practitioner.id === practitionerId) : undefined;
    const built = buildMorningSummary({
      orgId: membership.org_id,
      greetName: doctor?.full_name ?? staffName(membership, user) ?? "",
      isDoctor: doctor !== undefined,
      data: { patients, visits, invoices, invoiceItems, payments, practitioners, services },
      diagnosisByVisitId,
      followUps: followUpsModel,
      syncReviews: reviews.filter((review) => review.needs_review).length,
      responseByVisitId: latestResponses(responses, new Map(visits.map((visit) => [visit.id, visit.created_at]))),
      access: { practitionerId, reportPractitionerId: fixedPractitionerId(membership), locationId, money, clinical },
      now,
    });
    if (current) {
      setSummary(built);
    }
    })();
    return () => {
      current = false;
    };
    // The membership's scope fields are what followUpsModel.ts reads; refreshKey asks for a recount.
  }, [membership, practitionerId, money, clinical, today, locationId, refreshKey]);

  if (closedOn === undefined || closedOn === today || !summary) {
    return null;
  }

  function open(line: MorningLine) {
    switch (line.kind) {
      case "missing_diagnosis":
        if (line.visitId) onOpenVisitForm?.(line.visitId);
        return;
      case "overdue_follow_ups":
        onOpenFollowUps("overdue");
        return;
      case "stalled_plans":
        onOpenFollowUps("stalled");
        return;
      case "owed_invoices":
        onOpenOwedInvoices();
        return;
      case "sync_review":
        window.dispatchEvent(new Event(OPEN_SYNC_REVIEW_EVENT));
        return;
      case "postpone_requests": {
        // The row on the day under this card, when it is shown there; its "عايزين يأجّلوا" opens the move sheet.
        const row = line.visitId ? document.querySelector(`[data-visit-row-id="${line.visitId}"]`) : null;
        row?.scrollIntoView({ block: "center" });
        return;
      }
    }
  }

  return (
    <Card>
      <section aria-label={M.cardLabel}>
        {/* `.mor` */}
        <div className="bg-[linear-gradient(135deg,var(--color-ink)_0%,var(--color-ink-2)_100%)] px-5 py-[18px] text-on-dark">
          <h2 className="m-0 text-lg font-bold">{summary.greeting}</h2>
          <p className="mt-0.5 text-xs tabular-nums text-on-dark-dim">{summary.dateLine}</p>
        </div>
        <CardBody>
          <DayTiles tiles={summary.tiles.map((tile) => ({ label: tile.label, value: tile.value, unit: tile.unit, sub: tile.sub, tone: tile.tone }))} />
        </CardBody>
        {summary.lines.length > 0 && (
          <ul aria-label={M.tileNeeds}>
            {summary.lines.map((line) => (
              // `.dec-row`
              <li key={line.kind} className="grid grid-cols-[34px_1fr_auto] items-center gap-3 border-b border-hair px-[18px] py-[11px] text-[13.5px] font-semibold last:border-b-0">
                <span className="flex h-[30px] w-[30px] items-center justify-center rounded-control border border-copper-line bg-copper-wash text-[13px] font-bold tabular-nums text-copper-ink">
                  {line.count}
                </span>
                <div className="min-w-0 text-text">
                  {line.title}
                  {line.detail && <small className="block text-[11.5px] font-medium text-muted">{line.detail}</small>}
                </div>
                <Button variant="plain" size="sm" className="min-h-11" onClick={() => open(line)}>
                  {line.action}
                </Button>
              </li>
            ))}
          </ul>
        )}
        <CardFooter count={summary.lines.length > 0 ? M.emptyNote : M.nothingNeeded}>
          <Button
            variant="secondary"
            onClick={() => {
              setCloseFailed(false);
              db.preferences.put({ key: morningClosedKey(membership.id), value: today }).catch(() => setCloseFailed(true));
            }}
          >
            {M.closeForToday}
          </Button>
          {closeFailed && (
            <span role="alert" className="text-[12px] font-semibold text-danger">
              {M.closeFailed}
            </span>
          )}
        </CardFooter>
      </section>
    </Card>
  );
}
