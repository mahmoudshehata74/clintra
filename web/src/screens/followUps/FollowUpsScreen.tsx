import { useState, type ReactNode } from "react";
import { useIdentityAccess } from "../../auth/permissions";
import Ltr from "../../components/Ltr";
import PageMain from "../../components/PageMain";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Card, { CardBody, CardHead } from "../../components/ui/Card";
import ToggleGroup from "../../components/ui/ToggleGroup";
import { db } from "../../db/database";
import { closeFollowUp } from "../../db/followUps";
import { FollowUpCloseReason, type Membership } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";
import { arabicCount } from "../../domain/arabicText";
import { daysAgoPhrase, dueDayPhrase, FOLLOW_UP_TEMPLATE_KEY } from "../../domain/followUps";
import { formatEgyptianPhoneForDisplay } from "../../domain/phone";
import { calendarDayInCairo, type ClinicDay } from "../../domain/time";
import DayTiles from "../day/DayTiles";
import { withDoctorPrefix } from "../day/doctorName";
import CarePlanBookingSheet from "../carePlan/CarePlanBookingSheet";
import CarePlanSheet from "../carePlan/CarePlanSheet";
import { formatRelativeVisitTime } from "../doctor/doctorDay";
import SendMessageSheet, { type SendMessageStart } from "../messages/SendMessageSheet";
import { formatMoneyAmount } from "../money";
import { canSeeReports } from "../reports/reportsModel";
import {
  buildFollowUpsModel,
  LAPSED_PAGE_SIZE,
  type FollowUpRow,
  type FollowUpsModel,
  type FollowUpsTab,
  type LapsedRow,
  type StalledRow,
} from "./followUpsModel";
import PatientBookingSheet from "./PatientBookingSheet";
import { followUpsStrings as T } from "./strings";

interface FollowUpsScreenProps {
  membership: Membership;
  /** The Cairo day, from the app's ticking day: the lists move at midnight when it changes. */
  today: ClinicDay;
  /** The tab it opens on (the morning summary opens "متأخرة" or "متوقفين عن الخطة"). */
  initialTab?: FollowUpsTab;
}

/** What a row's action opened: one sheet at a time. */
type OpenSheet =
  | { kind: "send"; visitId: string; start: SendMessageStart }
  | { kind: "book"; patientId: string; practitionerId: string; locationId: string; orgId: string; date: ClinicDay }
  | { kind: "plan"; planId: string }
  | { kind: "book_session"; row: StalledRow };

const TABS: readonly { tab: FollowUpsTab; label: string; empty: string }[] = [
  { tab: "overdue", label: T.tabOverdue, empty: T.emptyOverdue },
  { tab: "week", label: T.tabWeek, empty: T.emptyWeek },
  { tab: "stalled", label: T.tabStalled, empty: T.emptyStalled },
  { tab: "lapsed", label: T.tabLapsed, empty: T.emptyLapsed },
];

function patientsBadge(count: number): string {
  const { numeral, words } = arabicCount(count, { one: T.patientsOne, two: T.patientsTwo, few: T.patientsFew, many: T.patientsMany });
  return numeral === null ? words : `${numeral} ${words}`;
}

/**
 * The follow-ups page (screen 20, `.c-card` with `.pt-tabs` and `.fu-row`s;
 * docs/design-phase-2-4.md's P1), for every role: overdue follow-ups, those
 * due this week, stalled care plans and patients who lapsed, each with its
 * count. Rows send a reminder, book, or close the follow-up; a stalled
 * plan's row books its next session or opens the plan. Everything is read
 * from the device (screens/followUps/followUpsModel.ts) and works offline.
 */
export default function FollowUpsScreen({ membership, today: currentDay, initialTab = "overdue" }: FollowUpsScreenProps) {
  const access = useIdentityAccess();
  const [tab, setTab] = useState<FollowUpsTab>(initialTab);
  const [lapsedPages, setLapsedPages] = useState(1);
  const [sheet, setSheet] = useState<OpenSheet | null>(null);
  const canSend = access.allows("messages.send", true);
  const canSeeValue = access.allows("reports.view", canSeeReports(membership));

  const model = useLiveQuery<FollowUpsModel>(async () => {
    const [followUps, visits, patients, carePlans, carePlanItems, practitioners, services, messages, locationLinks, practitionerLinks] =
      await Promise.all([
        db.follow_ups.toArray(),
        db.visits.toArray(),
        db.patients.toArray(),
        db.care_plans.toArray(),
        db.care_plan_items.toArray(),
        db.practitioners.toArray(),
        db.services.toArray(),
        db.messages.toArray(),
        db.membership_locations.toArray(),
        db.membership_practitioners.toArray(),
      ]);
    return buildFollowUpsModel({
      followUps,
      visits,
      patients,
      carePlans,
      carePlanItems,
      practitionerNames: new Map(practitioners.map((practitioner) => [practitioner.id, practitioner.full_name])),
      serviceNames: new Map(services.map((service) => [service.id, service.name])),
      messages,
      access: {
        membership,
        listedLocationIds: new Set(locationLinks.filter((link) => link.membership_id === membership.id).map((link) => link.location_id)),
        listedPractitionerIds: new Set(
          practitionerLinks.filter((link) => link.membership_id === membership.id).map((link) => link.practitioner_id),
        ),
      },
      now: new Date(),
    });
  }, [membership.id, membership.org_id, membership.location_scope, membership.practitioner_scope, membership.practitioner_id, currentDay]);

  const today = calendarDayInCairo();
  // No counters until the lists are read: a "0" while loading would be wrong.
  const counts: Record<FollowUpsTab, number | undefined> = model
    ? { overdue: model.overdue.length, week: model.week.length, stalled: model.stalled.length, lapsed: model.lapsed.length }
    : { overdue: undefined, week: undefined, stalled: undefined, lapsed: undefined };
  const shown = TABS.find((option) => option.tab === tab)!;

  return (
    <PageMain className="flex flex-col gap-3.5 pt-6 pb-16 print:hidden">
      <Card>
        <CardHead
          title={T.cardTitle}
          action={model ? <Badge appearance="onDark">{patientsBadge(model.patientCount)}</Badge> : null}
        />
        {/* `.pt-tabs` */}
        <div className="border-b border-rule bg-field px-[18px] py-2">
          <ToggleGroup
            variant="patientTab"
            chipClassName="min-h-11"
            label={T.tabsLabel}
            value={tab}
            onChange={setTab}
            options={TABS.map((option) => ({ value: option.tab, label: option.label, counter: counts[option.tab] }))}
          />
        </div>
        {!model ? (
          <p className="px-[18px] py-4 text-muted">{T.loadingLabel}</p>
        ) : (
          <>
            {tab === "stalled" && model.stalled.length > 0 && (
              <CardBody>
                <DayTiles
                  tiles={[
                    { label: T.tileStalledPatients, value: model.stalledTiles.patients, tone: "warn" },
                    { label: T.tileSessionsLeft, value: model.stalledTiles.sessionsLeft },
                    ...(canSeeValue
                      ? [{ label: T.tileValueLeft, value: formatMoneyAmount(model.stalledTiles.valueLeft), unit: T.currency, tone: "copper" as const }]
                      : []),
                  ]}
                />
              </CardBody>
            )}
            <RowList
              rows={
                tab === "overdue"
                  ? model.overdue.map((row) => (
                      <FollowUpRowView key={row.followUp.id} row={row} today={today} canSend={canSend} isItsDoctor={row.followUp.practitioner_id === membership.practitioner_id} onOpen={setSheet} />
                    ))
                  : tab === "week"
                    ? model.week.map((row) => (
                        <FollowUpRowView key={row.followUp.id} row={row} today={today} canSend={canSend} isItsDoctor={row.followUp.practitioner_id === membership.practitioner_id} onOpen={setSheet} />
                      ))
                    : tab === "stalled"
                      ? model.stalled.map((row) => (
                          <StalledRowView key={row.plan.id} row={row} canSend={canSend} onOpen={setSheet} />
                        ))
                      : model.lapsed
                          .slice(0, lapsedPages * LAPSED_PAGE_SIZE)
                          .map((row) => <LapsedRowView key={row.patientId} row={row} today={today} canSend={canSend} onOpen={setSheet} />)
              }
              label={shown.label}
              empty={shown.empty}
            />
            {tab === "lapsed" && model.lapsed.length > lapsedPages * LAPSED_PAGE_SIZE && (
              <div className="flex justify-center border-t border-hair px-[18px] py-3">
                <Button variant="plain" size="sm" className="min-h-11" onClick={() => setLapsedPages((pages) => pages + 1)}>
                  {T.showMore}
                </Button>
              </div>
            )}
          </>
        )}
      </Card>
      {sheet?.kind === "send" && <SendMessageSheet visitId={sheet.visitId} start={sheet.start} onDismiss={() => setSheet(null)} />}
      {sheet?.kind === "book" && (
        <PatientBookingSheet
          patientId={sheet.patientId}
          practitionerId={sheet.practitionerId}
          locationId={sheet.locationId}
          orgId={sheet.orgId}
          initialDate={sheet.date}
          onDismiss={() => setSheet(null)}
        />
      )}
      {sheet?.kind === "plan" && <CarePlanSheet visitId={null} planId={sheet.planId} onDismiss={() => setSheet(null)} />}
      {sheet?.kind === "book_session" && (
        <CarePlanBookingSheet
          plan={sheet.row.plan}
          book={{
            itemId: sheet.row.next.item.id,
            serviceId: sheet.row.next.item.service_id,
            date: sheet.row.next.date !== null && sheet.row.next.date > today ? sheet.row.next.date : today,
            disabledReason: null,
          }}
          onDismiss={() => setSheet(null)}
        />
      )}
    </PageMain>
  );
}

function RowList({ label, rows, empty }: { label: string; rows: ReactNode[]; empty: string }) {
  if (rows.length === 0) {
    return <p className="px-[18px] py-4 text-[12.5px] text-muted">{empty}</p>;
  }
  return <ul aria-label={label}>{rows}</ul>;
}

// `.fu-row`: name and `.why` beside `.acts`; one column up to 600px (the design's max-width:600px).
const ROW = "grid grid-cols-1 items-center gap-3 border-b border-hair px-3.5 py-3 last:border-b-0 min-[601px]:grid-cols-[1fr_auto] min-[601px]:px-[18px]";
const ACTS = "flex flex-wrap gap-1.5 min-[601px]:justify-end";
// Buttons in a row are 44px touch targets (docs/design-phase-2-4.md's shared rules).
const ACT = "min-h-11";

/** `.why`'s parts joined by " · ", each a plain inline run (one line of meta text, layout-guard's rule); null parts are left out. */
function Why({ parts }: { parts: ReactNode[] }) {
  return (
    <div className="mt-0.5 text-[11.5px] text-muted [&_b]:font-bold [&_b]:text-warning">
      {parts.filter((part) => part !== null).flatMap((part, index) => (index === 0 ? [part] : [" · ", part]))}
    </div>
  );
}

function PhonePart({ phone }: { phone: string | null }) {
  return phone === null ? (
    <span>{T.noPhone}</span>
  ) : (
    <Ltr className="tabular-nums">{formatEgyptianPhoneForDisplay(phone)}</Ltr>
  );
}

function FollowUpRowView({
  row,
  today,
  canSend,
  isItsDoctor,
  onOpen,
}: {
  row: FollowUpRow;
  today: ClinicDay;
  canSend: boolean;
  /** "مش محتاجة متابعة" is a clinical call: offered only to the follow-up's own doctor (db/followUps.ts). */
  isItsDoctor: boolean;
  onOpen: (sheet: OpenSheet) => void;
}) {
  const [closing, setClosing] = useState(false);
  const [failed, setFailed] = useState(false);
  const overdue = row.dueDate < today;
  const parts: ReactNode[] = [
    <span key="due">
      {overdue ? T.dueWas : T.dueIs} <b>{dueDayPhrase(row.dueDate, today)}</b>
    </span>,
  ];
  if (row.doctorName) {
    parts.push(<span key="doctor">{withDoctorPrefix(row.doctorName)}</span>);
  }
  if (row.lastReminderAt !== null) {
    parts.push(
      <span key="reminded">
        {`${row.female ? T.remindedHer : T.remindedHim} ${dueDayPhrase(calendarDayInCairo(row.lastReminderAt), today)}`}
      </span>,
    );
  }
  parts.push(<PhonePart key="phone" phone={row.phone} />);

  async function close(reason: FollowUpCloseReason) {
    setFailed(false);
    try {
      await closeFollowUp(db, row.followUp.id, reason);
    } catch {
      setFailed(true);
    }
  }

  return (
    <li className={ROW}>
      <div className="min-w-0">
        <div className="text-sm font-semibold text-text">{row.name}</div>
        <Why parts={parts} />
        {failed && (
          <p role="alert" className="mt-1 text-[12px] font-semibold text-danger">
            {T.closeFailed}
          </p>
        )}
      </div>
      {closing ? (
        <div role="group" aria-label={T.closeQuestion} className={ACTS} data-support-write>
          <span className="basis-full text-[11.5px] font-semibold text-muted min-[601px]:text-end">{T.closeQuestion}</span>
          {isItsDoctor && (
            <Button variant="plain" size="sm" className={ACT} onClick={() => void close(FollowUpCloseReason.NotNeeded)}>
              {T.closeNotNeeded}
            </Button>
          )}
          <Button variant="plain" size="sm" className={ACT} onClick={() => void close(FollowUpCloseReason.Refused)}>
            {T.closeRefused}
          </Button>
          <Button variant="plain" size="sm" className={ACT} onClick={() => void close(FollowUpCloseReason.Unreachable)}>
            {T.closeUnreachable}
          </Button>
          <Button variant="secondary" size="sm" className={ACT} onClick={() => setClosing(false)}>
            {T.closeBack}
          </Button>
        </div>
      ) : (
        <div className={ACTS} data-support-write>
          {canSend && row.hasPhone && (
            <Button
              variant="secondary"
              size="sm"
              className={ACT}
              onClick={() =>
                onOpen({
                  kind: "send",
                  visitId: row.followUp.visit_id,
                  start: { templateKey: FOLLOW_UP_TEMPLATE_KEY, values: { date: row.dueDate } },
                })
              }
            >
              {T.sendReminder}
            </Button>
          )}
          <Button
            variant="plain"
            size="sm"
            className={ACT}
            onClick={() =>
              onOpen({
                kind: "book",
                patientId: row.patientId,
                practitionerId: row.followUp.practitioner_id,
                locationId: row.followUp.location_id,
                orgId: row.followUp.org_id,
                date: row.dueDate,
              })
            }
          >
            {T.book}
          </Button>
          <Button variant="plain" size="sm" className={ACT} onClick={() => setClosing(true)}>
            {T.close}
          </Button>
        </div>
      )}
    </li>
  );
}

function StalledRowView({ row, canSend, onOpen }: { row: StalledRow; canSend: boolean; onOpen: (sheet: OpenSheet) => void }) {
  const lastVisitId = row.lastVisitId;
  const nextDate = row.next.date;
  return (
    <li className={ROW}>
      <div className="min-w-0">
        <div className="text-sm font-semibold text-text">{row.name}</div>
        <Why
          parts={[
            // A support device reads the goal redacted to null.
            row.plan.goal ? <span key="goal">{row.plan.goal}</span> : null,
            <span key="done">{`${row.female ? T.stalledDoneHer : T.stalledDoneHim} ${row.done} ${T.stalledOf} ${row.total}`}</span>,
            <span key="stalled">
              {row.female ? T.stalledHer : T.stalledHim} <b>{daysAgoPhrase(row.stalledDays)}</b>
            </span>,
          ]}
        />
      </div>
      <div className={ACTS} data-support-write>
        {/* Only with a next session's day: the reminder's body names it. */}
        {canSend && row.hasPhone && lastVisitId !== null && nextDate !== null && (
          <Button
            variant="secondary"
            size="sm"
            className={ACT}
            onClick={() =>
              onOpen({
                kind: "send",
                visitId: lastVisitId,
                start: { templateKey: FOLLOW_UP_TEMPLATE_KEY, values: { date: nextDate } },
              })
            }
          >
            {T.sendReminder}
          </Button>
        )}
        <Button variant="plain" size="sm" className={ACT} onClick={() => onOpen({ kind: "book_session", row })}>
          {T.bookSession}
        </Button>
        <Button variant="plain" size="sm" className={ACT} onClick={() => onOpen({ kind: "plan", planId: row.plan.id })}>
          {T.openPlan}
        </Button>
      </div>
    </li>
  );
}

function LapsedRowView({
  row,
  today,
  canSend,
  onOpen,
}: {
  row: LapsedRow;
  today: ClinicDay;
  canSend: boolean;
  onOpen: (sheet: OpenSheet) => void;
}) {
  const parts: ReactNode[] = [<span key="last">{`${T.lastVisit} ${formatRelativeVisitTime(row.lastVisit.visit_date, today)}`}</span>];
  if (row.doctorName) {
    parts.push(<span key="doctor">{withDoctorPrefix(row.doctorName)}</span>);
  }
  parts.push(<PhonePart key="phone" phone={row.phone} />);
  return (
    <li className={ROW}>
      <div className="min-w-0">
        <div className="text-sm font-semibold text-text">{row.name}</div>
        <Why parts={parts} />
      </div>
      <div className={ACTS} data-support-write>
        {canSend && row.hasPhone && (
          <Button
            variant="secondary"
            size="sm"
            className={ACT}
            onClick={() => onOpen({ kind: "send", visitId: row.lastVisit.id, start: { templateKey: "custom" } })}
          >
            {T.sendMessage}
          </Button>
        )}
        <Button
          variant="plain"
          size="sm"
          className={ACT}
          onClick={() =>
            onOpen({
              kind: "book",
              patientId: row.patientId,
              practitionerId: row.lastVisit.practitioner_id,
              locationId: row.lastVisit.location_id,
              orgId: row.lastVisit.org_id,
              date: today,
            })
          }
        >
          {T.book}
        </Button>
      </div>
    </li>
  );
}
