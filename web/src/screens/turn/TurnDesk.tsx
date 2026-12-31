import { useState, type ReactNode } from "react";
import Ltr from "../../components/Ltr";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Card, { CardBody, CardFooter, CardHead } from "../../components/ui/Card";
import type { Visit } from "../../db/types";
import { twelveHourTime, type TemplateValues } from "../../domain/messageTemplates";
import { clockTimeInCairo } from "../../domain/time";
import { withDoctorPrefix } from "../day/doctorName";
import { turnStrings as T } from "./strings";
import type { LateRow, TurnDeskRow } from "./turnDeskModel";

export interface TurnDeskProps {
  practitionerName: string;
  delayMinutes: number;
  nearRows: readonly TurnDeskRow[];
  lateRows: readonly LateRow[];
  /** How many of the day's visits have not arrived: the late card's badge. */
  notArrivedCount: number;
  /** Queue mode moves a patient later through the existing reorder action; absent in slots mode or without the right. */
  onMoveLater?: (visit: Visit) => void;
  /** Opens the send sheet on the template, filled with the turn's values; absent without the right to message. */
  onSend?: (visit: Visit, templateKey: "turn_near" | "doctor_late", values: Partial<TemplateValues>) => void;
  /** "شوف اللي المريض بيشوفه". */
  onPreview: (visitId: string | null) => void;
  /** The late card's preview of the first row's message, as the send sheet would fill it. */
  latePreview: string | null;
}

/** "حوالي 7:20 م", "بين 7:05 و 7:25 م", or nothing. */
function aboutTime(from: string | null, to: string | null): string | null {
  if (from === null || to === null) return null;
  return from === to ? `${T.about} ${twelveHourTime(from)}` : `${T.between} ${twelveHourTime(from).slice(0, -2)} ${T.and} ${twelveHourTime(to)}`;
}

function Sent({ at }: { at: string }) {
  return (
    <span className="shrink-0 text-[11.5px] font-semibold text-muted tabular-nums">
      {T.sentAt} <Ltr>{clockTimeInCairo(at)}</Ltr>
    </span>
  );
}

function Row({ number, near, name, tags, why, action }: { number: number; near: boolean; name: string; tags: ReactNode; why: string; action: ReactNode }) {
  return (
    // Plain rows, not list items: the day's own list below holds each patient's row (and e2e/support.ts's rowFor).
    <div data-turn-row className="flex items-center gap-3 border-b border-hair px-[18px] py-3 last:border-b-0">
      <span
        className={`grid h-8 w-8 shrink-0 place-items-center rounded-full text-sm font-bold tabular-nums ${near ? "bg-copper-wash text-copper-ink" : "bg-field text-muted"}`}
      >
        {number}
      </span>
      <div className="min-w-0 flex-1">
        <div className="flex flex-wrap items-center gap-1.5 text-sm font-semibold text-text">
          {name}
          {tags}
        </div>
        <div className="text-[12px] text-muted tabular-nums">{why}</div>
      </div>
      <div className="shrink-0" data-support-write>{action}</div>
    </div>
  );
}

/**
 * Screen 34, above the day's list for the current doctor: "قرّب دورهم
 * ولسه ماوصلوش" (absent when nobody is), and, from a 15-minute delay, the
 * late doctor's card with everyone not arrived and their new time. One tap
 * opens the message ready; a row says when it was opened.
 */
export default function TurnDesk(props: TurnDeskProps) {
  const { nearRows, lateRows, onSend, onMoveLater, onPreview } = props;
  const [lateOpen, setLateOpen] = useState(true);
  if (nearRows.length === 0 && lateRows.length === 0) {
    return null;
  }

  return (
    <div className="mt-6 grid gap-4 min-[900px]:grid-cols-2">
      {nearRows.length > 0 && (
        <Card>
          <CardHead title={T.nearCardTitle} action={<Badge appearance="onDark">{nearRows.length}</Badge>} />
          <section aria-label={T.nearCardTitle}>
            {nearRows.map((row) => {
              const ahead = row.turn.state === "next" ? T.next : `${row.female ? T.aheadHer : T.aheadHim} ${row.turn.ahead}`;
              const time = aboutTime(row.from, row.to);
              return (
                <Row
                  key={row.visit.id}
                  number={row.turn.ahead}
                  near={row.turn.ahead <= 2}
                  name={row.name}
                  tags={
                    <>
                      {row.onWay && <Badge appearance="soft" tone="green">{T.onWay}</Badge>}
                      {!row.hasPhone && <Badge appearance="soft" tone="danger">{T.noPhone}</Badge>}
                    </>
                  }
                  why={time ? `${ahead} · ${time}` : ahead}
                  action={
                    row.sentAt ? (
                      <Sent at={row.sentAt} />
                    ) : row.hasPhone && onSend ? (
                      <Button
                        variant="secondary"
                        size="sm"
                        onClick={() => onSend(row.visit, "turn_near", { turn_ahead: row.turn.ahead, turn_time: row.from === row.to ? row.from : null })}
                      >
                        {T.sendWhatsApp}
                      </Button>
                    ) : !row.hasPhone && onMoveLater ? (
                      <Button variant="plain" size="sm" onClick={() => onMoveLater(row.visit)}>
                        {row.female ? T.moveLaterHer : T.moveLaterHim}
                      </Button>
                    ) : null
                  }
                />
              );
            })}
          </section>
          <CardFooter count={T.autoNote}>
            <Button variant="plain" size="sm" onClick={() => onPreview(nearRows[0]?.visit.id ?? null)}>
              {T.preview}
            </Button>
          </CardFooter>
        </Card>
      )}
      {lateRows.length > 0 && lateOpen && (
        <Card>
          <CardHead
            title={`${T.lateTitle} ${props.delayMinutes} ${T.minutes} ${T.lateAt} ${withDoctorPrefix(props.practitionerName)}`}
            action={<Badge appearance="onDark">{`${props.notArrivedCount} ${T.notArrivedYet}`}</Badge>}
          />
          {props.latePreview && (
            <CardBody>
              <p className="m-0 whitespace-pre-line rounded-card border border-rule bg-field p-3 text-[13px] leading-6 text-text">{props.latePreview}</p>
            </CardBody>
          )}
          <section aria-label={T.lateListLabel}>
            {lateRows.map((row) => {
              // The same time, or range, as the patient's page.
              const now = aboutTime(row.from, row.to);
              const why = now === null ? T.noTime : row.wasFrom ? `${T.was} ${twelveHourTime(row.wasFrom).slice(0, -2)}، ${T.became} ${now}` : now;
              return (
                <Row
                  key={row.visit.id}
                  number={row.turn.ahead}
                  near={false}
                  name={row.name}
                  tags={!row.hasPhone && <Badge appearance="soft" tone="danger">{T.noPhone}</Badge>}
                  why={why}
                  action={
                    row.sentAt ? (
                      <Sent at={row.sentAt} />
                    ) : row.hasPhone && onSend ? (
                      <Button
                        variant="secondary"
                        size="sm"
                        onClick={() => onSend(row.visit, "doctor_late", { delay: props.delayMinutes, turn_time: row.from === row.to ? row.from : null })}
                      >
                        {T.sendWhatsApp}
                      </Button>
                    ) : null
                  }
                />
              );
            })}
          </section>
          <CardFooter count={T.lateNote}>
            <Button variant="plain" size="sm" onClick={() => setLateOpen(false)}>
              {T.hide}
            </Button>
          </CardFooter>
        </Card>
      )}
    </div>
  );
}
