import { useState } from "react";
import { createPortal } from "react-dom";
import { db } from "../../db/database";
import type { Patient, Practitioner, Schedule, ScheduleException, Service, Visit } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";
import { scheduleOnDate } from "../../domain/scheduleExceptions";
import { todayInCairo, type ClinicDay } from "../../domain/time";
import BookingSheet from "../day/BookingSheet";
import { resolveDayScheduleState } from "../day/scheduleState";

interface PatientBookingSheetProps {
  patientId: string;
  practitionerId: string;
  locationId: string;
  orgId: string;
  /** The day the sheet opens on; never before today. */
  initialDate: ClinicDay;
  onDismiss: () => void;
}

interface BookingData {
  patient: Patient;
  practitioner: Practitioner;
  schedules: Schedule[];
  services: Service[];
  exceptions: ScheduleException[];
}

/**
 * "احجز" on the follow-ups page (screen 20): the day screen's own
 * BookingSheet for the follow-up's practitioner at its branch, with the
 * patient already chosen and the service chosen as usual. The day moves a
 * day at a time from initialDate; each day's schedule, exceptions and visits
 * are read for it. Rendered into a body-level portal, like the care plan's
 * booking (screens/carePlan/CarePlanBookingSheet.tsx).
 */
export default function PatientBookingSheet({
  patientId,
  practitionerId,
  locationId,
  orgId,
  initialDate,
  onDismiss,
}: PatientBookingSheetProps) {
  const today = todayInCairo();
  const [visitDate, setVisitDate] = useState<ClinicDay>(initialDate < today ? today : initialDate);

  const data = useLiveQuery<BookingData | null>(async () => {
    const [patient, practitioner, schedules, services, exceptions] = await Promise.all([
      db.patients.get(patientId),
      db.practitioners.get(practitionerId),
      db.schedules.toArray(),
      db.services.toArray(),
      db.schedule_exceptions.toArray(),
    ]);
    return patient && practitioner ? { patient, practitioner, schedules, services, exceptions } : null;
  }, [patientId, practitionerId]);
  const visits =
    useLiveQuery<Visit[]>(
      () => db.visits.where("[practitioner_id+visit_date]").equals([practitionerId, visitDate]).toArray(),
      [practitionerId, visitDate],
    ) ?? null;

  if (!data || visits === null) {
    return null;
  }

  const practitionerSchedules = data.schedules.filter((schedule) => schedule.practitioner_id === practitionerId);
  const scheduleState = resolveDayScheduleState(
    scheduleOnDate(
      practitionerSchedules.filter((schedule) => schedule.location_id === locationId),
      data.exceptions,
      practitionerId,
      visitDate,
    ),
    practitionerSchedules.length > 0,
  );

  return createPortal(
    <div className="print:hidden">
      <BookingSheet
        // A new day starts the sheet over on that day's slots.
        key={visitDate}
        practitioner={data.practitioner}
        scheduleState={scheduleState}
        visitsForPractitioner={visits}
        locationId={locationId}
        orgId={orgId}
        services={data.services.filter((service) => service.is_active)}
        visitDate={visitDate}
        mode="booking"
        showPractitionerName={false}
        prefill={{ patient: data.patient, earliestDate: today, onVisitDateChange: setVisitDate }}
        onDismiss={onDismiss}
        // The follow-up leaves the list once booked; there is no day-screen toast to undo from.
        onBooked={() => {}}
        onCollision={() => {}}
      />
    </div>,
    document.body,
  );
}
