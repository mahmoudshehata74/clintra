import { useEffect, useState } from "react";
import { clinicDay, clinicDayEnd, type ClinicDay } from "../domain/time";

/**
 * The clinic day now (domain/time.ts clinicDay), and a render when it ends at
 * 06:00, not at midnight: an evening clinic's queue stays on screen past
 * 00:00. Also read again when the page comes back into view, since a
 * sleeping device fires its timers late.
 */
export function useClinicDay(): ClinicDay {
  const today = clinicDay();
  const [tick, setTick] = useState(0);

  useEffect(() => {
    const untilEnd = Date.parse(clinicDayEnd(today)) - Date.now();
    const timer = window.setTimeout(() => setTick((count) => count + 1), Math.max(1_000, untilEnd + 50));
    const onVisible = () => {
      if (document.visibilityState === "visible") {
        setTick((count) => count + 1);
      }
    };
    document.addEventListener("visibilitychange", onVisible);
    return () => {
      window.clearTimeout(timer);
      document.removeEventListener("visibilitychange", onVisible);
    };
    // tick: a timer that fired early (a clock moved) arms the next one.
  }, [today, tick]);

  return today;
}
