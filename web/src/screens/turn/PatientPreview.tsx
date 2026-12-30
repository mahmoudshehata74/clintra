import { useState } from "react";
import Ltr from "../../components/Ltr";
import Button from "../../components/ui/Button";
import type { Visit, VisitResponseKind } from "../../db/types";
import { formatEgyptianPhoneForDisplay } from "../../domain/phone";
import { turnOfVisit, type TurnContext } from "../../domain/turnInput";
import { VisitStatus } from "../../domain/visitStatus";
import Card, { CardHead } from "../../components/ui/Card";
import { patientView } from "./patientView";
import { turnStrings as T } from "./strings";

export interface PatientPreviewProps {
  clinicName: string;
  branchName: string;
  branchPhone: string | null;
  dayVisits: readonly Visit[];
  context: TurnContext;
  names: ReadonlyMap<string, string>;
  responseByVisitId: ReadonlyMap<string, VisitResponseKind>;
  initialVisitId: string | null;
  onDismiss: () => void;
}

const STILL_TODAY = new Set<string>([VisitStatus.Booked, VisitStatus.Confirmed, VisitStatus.Arrived, VisitStatus.InRoom, VisitStatus.Completed]);

/**
 * "شوف اللي المريض بيشوفه": the patient's page for one of today's visits,
 * drawn on the device from the same rule (domain/turn.ts) inside a phone
 * frame. It sits in the page, not over it, so the queue below stays in reach:
 * a patient called in moves every number at once, also in the demo, which
 * has no server. Names appear only in the picker above the frame, never
 * inside it.
 */
export default function PatientPreview(props: PatientPreviewProps) {
  const choices = props.dayVisits.filter((visit) => STILL_TODAY.has(visit.status));
  const [chosen, setChosen] = useState(props.initialVisitId ?? choices[0]?.id ?? null);
  const visit = choices.find((entry) => entry.id === chosen) ?? choices[0];
  const turn = visit ? turnOfVisit(props.dayVisits, visit.id, props.context, new Date()) : null;
  const view = turn && visit
    ? patientView(turn, { arrived: visit.status === VisitStatus.Arrived, scheduledAt: visit.scheduled_at, onWay: props.responseByVisitId.get(visit.id) === "on_way" }, props.clinicName)
    : null;
  const phone = props.branchPhone ? formatEgyptianPhoneForDisplay(props.branchPhone) : null;

  return (
    <section aria-label={T.previewTitle} className="mt-6">
    <Card>
      <CardHead badge={T.previewTitle} title={props.branchName} subtitle={T.previewNote} />
      <div className="flex flex-col gap-4 px-[18px] py-4">
        <label className="flex flex-col gap-1.5 text-xs font-bold text-muted">
          {T.previewPatient}
          <select
            className="w-full rounded-control border-[1.5px] border-rule bg-field px-[13px] py-2.5 font-[inherit] text-[15px] font-semibold text-text focus:border-green focus:bg-card focus:outline-none"
            value={visit?.id ?? ""}
            onChange={(event) => setChosen(event.target.value)}
          >
            {choices.map((entry) => (
              <option key={entry.id} value={entry.id}>
                {props.names.get(entry.id) ?? ""}
              </option>
            ))}
          </select>
        </label>
        {view && (
          <div data-testid="patient-preview" className="mx-auto w-full max-w-[340px] overflow-hidden rounded-[26px] border border-rule bg-card shadow-lg">
            <div className="bg-[linear-gradient(135deg,var(--color-ink)_0%,var(--color-ink-2)_100%)] px-[22px] pb-[18px] pt-6 text-center text-on-dark">
              <div className="text-[17px] font-bold">{props.clinicName}</div>
              <div className="text-xs text-on-dark-dim">{props.branchName}</div>
            </div>
            <div className="px-[22px] pb-6 pt-5 text-center">
              {view.ahead !== null ? (
                <div className="flex flex-col items-center leading-[1.1]">
                  <span className="text-sm font-bold text-muted">قدامك</span>
                  <b className={`text-[76px] font-bold tracking-[-0.02em] tabular-nums ${view.aheadNear ? "text-copper-ink" : "text-green"}`}>{view.ahead}</b>
                </div>
              ) : (
                <div className={`mb-2.5 mt-3.5 text-[27px] font-bold ${view.bigTone === "near" ? "text-copper-ink" : view.bigTone === "go" ? "text-green" : "text-text"}`}>{view.big}</div>
              )}
              {(view.ahead !== null || view.big === "إنت اللي بعده" || view.big === "دورك دلوقتي") && (
                <div aria-hidden="true" className="mb-3.5 mt-3 flex items-end justify-center gap-[7px]">
                  {Array.from({ length: Math.min(view.dots, 8) }, (_, index) => (
                    <i key={index} className={`h-[13px] w-[13px] rounded-full ${index === 0 ? "bg-green" : "bg-rule"}`} />
                  ))}
                  <i className="h-[22px] w-[22px] rounded-full border-[5px] border-copper bg-card" />
                </div>
              )}
              {view.eta && <p className="m-0 text-base font-bold tabular-nums">{view.eta}</p>}
              {view.line && <p className="mb-0 mt-2 text-[13px] text-muted">{view.line}</p>}
              {view.phoneLine && phone && (
                <p className="mb-0 mt-2 text-[13px] text-muted">
                  {view.phoneLine}
                  <Ltr className="tabular-nums">{phone}</Ltr>
                </p>
              )}
              {view.buttons.map((button) => (
                <span
                  key={button.label}
                  className={`mt-2.5 block w-full rounded-xl border-[1.5px] border-green p-[13px] text-[15px] font-bold ${button.outline ? "bg-card text-green" : "bg-green text-on-fill"}`}
                >
                  {button.label}
                </span>
              ))}
              {view.fresh && (
                <p className="mb-0 mt-3.5 border-t border-dashed border-hair pt-2.5 text-[11.5px] text-muted">
                  {view.fresh}
                  {view.freshCall && phone && (
                    <>
                      {` ${view.freshCall}`}
                      <Ltr className="tabular-nums">{phone}</Ltr>
                    </>
                  )}
                </p>
              )}
            </div>
          </div>
        )}
        <Button variant="secondary" className="self-center" onClick={props.onDismiss}>
          {T.previewClose}
        </Button>
      </div>
    </Card>
    </section>
  );
}
