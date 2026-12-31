import { clinicMinutes, clockTimeOfClinicMinutes, sessionMinutes, type ClockTime } from "./time";

export interface SlotScheduleInput {
  start_time: ClockTime;
  end_time: ClockTime;
  slot_minutes: number | null;
}

/**
 * Every time from start_time to end_time stepping by stepMinutes. A time is
 * only included if it fully fits before end_time. Shared by generateSlotTimes
 * (steps by the schedule's own slot_minutes) and the overbook time picker
 * (steps by a fixed 15 minutes, independent of the schedule's slot length).
 */
export function generateTimeChoices(
  window: { start_time: ClockTime; end_time: ClockTime },
  stepMinutes: number,
): ClockTime[] {
  if (stepMinutes <= 0) {
    return [];
  }

  // Counted from the clinic day's start, so a session to 01:00 goes on past midnight.
  const span = sessionMinutes(window.start_time, window.end_time);
  if (span === null) {
    return [];
  }
  const times: ClockTime[] = [];

  for (let minutes = span.start; minutes + stepMinutes <= span.end; minutes += stepMinutes) {
    times.push(clockTimeOfClinicMinutes(minutes));
  }

  return times;
}

/**
 * Generates the slot start times for a slots-mode schedule, from start_time to
 * end_time stepping by slot_minutes. Slot length always comes from the
 * schedule, never a hardcoded value. A slot is only included if it fully fits
 * before end_time.
 */
export function generateSlotTimes(schedule: SlotScheduleInput): ClockTime[] {
  if (!schedule.slot_minutes || schedule.slot_minutes <= 0) {
    return [];
  }

  return generateTimeChoices(schedule, schedule.slot_minutes);
}

/**
 * A clock time some number of minutes after another — used to translate a
 * queue position into a slot time when switching a schedule from queue to
 * slots mode (see db/scheduleModeSwitch.ts). Not clamped to end_time: a
 * position past the schedule's normal capacity still gets a real, if
 * late, time rather than silently losing the visit.
 */
export function addMinutesToClockTime(time: ClockTime, minutes: number): ClockTime {
  // On the clock: 23:45 and 30 minutes is 00:15, on the same clinic day.
  return clockTimeOfClinicMinutes(clinicMinutes(time) + minutes);
}
