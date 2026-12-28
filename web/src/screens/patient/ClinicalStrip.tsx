import { useState } from "react";
import Ltr from "../../components/Ltr";
import Button from "../../components/ui/Button";
import { db } from "../../db/database";
import { useLiveQuery } from "../../db/useLiveQuery";
import { clinicalStrip } from "../../domain/clinicalProfile";
import { isSupportMode } from "../../auth/supportMode";
import ClinicalProfileSheet from "./ClinicalProfileSheet";
import { clinicalProfileStrings as C } from "./strings";

interface ClinicalStripProps {
  patientId: string;
  /** A practitioner may change the profile ("عدّل"); everyone who reads clinical text sees it. */
  canEdit: boolean;
  /** Where it sits: under the patient's header (the design's `.clin` band), or inside a card (above the drug form). */
  placement?: "band" | "inline";
}

/**
 * Screen 23's `.clin`: the patient's allergies, chronic conditions and
 * current medications in one line, red when an allergy is recorded.
 * "مش متسجّل حساسية" when none was ever recorded is not "مفيش حساسية
 * معروفة". Shown only to whoever reads clinical text (the caller decides);
 * "عدّل" opens the editor for a practitioner.
 */
export default function ClinicalStrip({ patientId, canEdit, placement = "band" }: ClinicalStripProps) {
  const [isEditing, setIsEditing] = useState(false);
  // Wrapped, so "still loading" (undefined) is never read as "no profile" (null): an editor opened in that
  // instant would save empty lists over the stored ones.
  const loaded = useLiveQuery(
    async () => ({ profile: (await db.patient_clinical_profiles.where("patient_id").equals(patientId).first()) ?? null }),
    [patientId],
  );
  if (loaded === undefined || isSupportMode()) {
    // Loading; or a support session, which never receives profiles, so cannot say none was recorded.
    return null;
  }
  const profile = loaded.profile;
  const strip = clinicalStrip(profile ?? undefined);
  const alert = strip.state === "allergies";
  const shape =
    placement === "band"
      ? "border-b border-rule px-5 py-2.5"
      : "rounded-[10px] border px-3 py-2";
  const tone = alert ? "border-danger-line bg-danger-wash" : placement === "band" ? "bg-card" : "border-rule bg-card";

  return (
    <>
      <section aria-label={C.stripLabel} className={`flex flex-wrap items-center gap-2 text-[12.5px] ${shape} ${tone}`}>
        <span className="text-[11px] font-bold text-muted">{C.allergies}</span>
        {strip.state === "allergies" ? (
          <b className="font-bold text-danger">{strip.allergies.join("، ")}</b>
        ) : (
          <span className={strip.state === "none_known" ? "text-text" : "text-muted"}>
            {strip.state === "none_known" ? C.noneKnown : C.unrecorded}
          </span>
        )}
        {strip.conditions.length > 0 && (
          <>
            <span className="ms-3.5 text-[11px] font-bold text-muted">{C.conditions}</span>
            <span className="text-text">{strip.conditions.join("، ")}</span>
          </>
        )}
        {strip.medications.length > 0 && (
          <>
            <span className="ms-3.5 text-[11px] font-bold text-muted">{C.medications}</span>
            <Ltr className="text-text">
              {strip.medications.map((medication) => (medication.dose ? `${medication.name} (${medication.dose})` : medication.name)).join(" · ")}
            </Ltr>
          </>
        )}
        {canEdit && (
          <Button variant="plain" size="sm" className="ms-auto min-h-11" data-support-write onClick={() => setIsEditing(true)}>
            {C.edit}
          </Button>
        )}
      </section>
      {isEditing && <ClinicalProfileSheet patientId={patientId} profile={profile ?? undefined} onDismiss={() => setIsEditing(false)} />}
    </>
  );
}
