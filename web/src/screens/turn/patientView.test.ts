import { describe, expect, it } from "vitest";
import type { TurnResult } from "../../domain/turn";
import { patientView } from "./patientView";

const turn = (overrides: Partial<TurnResult>): TurnResult => ({
  state: "waiting", number: 7, ahead: 5, from: "2026-12-29T17:05:00Z", to: "2026-12-29T17:25:00Z", late_minutes: 0, starts_at: null, ...overrides,
});
const mine = { arrived: false, scheduledAt: null, onWay: false };

// The same words as the API's TurnPage (LiveTurnPageTest), drawn on the device.
describe("patientView", () => {
  it("waiting: the count, the range, the buttons", () => {
    expect(patientView(turn({}), mine, "عيادة")).toMatchObject({
      ahead: 5, dots: 5, eta: "دورك بين 7:05 و 7:25 م", line: "الأرقام تقريبية وبتتغيّر مع كل كشف.",
      buttons: [{ label: "أنا في الطريق", outline: false }, { label: "عايز أأجّل", outline: true }], fresh: "اتحدّثت دلوقتي",
    });
    expect(patientView(turn({ from: "2026-12-29T17:20:00Z", to: "2026-12-29T17:20:00Z", late_minutes: 40 }), { ...mine, onWay: true }, "عيادة"))
      .toMatchObject({ eta: "دورك حوالي 7:20 م", line: "الدكتور متأخر حوالي 40 دقيقة. متستعجلش.", buttons: [{ label: "عايز أأجّل", outline: true }] });
  });

  it("the other states", () => {
    expect(patientView(turn({ state: "not_started", starts_at: "2026-12-29T16:00:00Z" }), mine, "عيادة"))
      .toMatchObject({ ahead: 5, eta: "الدكتور بيبدأ حوالي 6:00 م", line: "نمرتك 7. متنزلش دلوقتي." });
    expect(patientView(turn({ state: "near", ahead: 2 }), mine, "عيادة")).toMatchObject({ aheadNear: true, line: "دورك قرّب، اتحرك دلوقتي." });
    expect(patientView(turn({ state: "next", ahead: 1 }), mine, "عيادة")).toMatchObject({ big: "إنت اللي بعده", phoneLine: "لو لسه ماوصلتش، كلّم العيادة: " });
    expect(patientView(turn({ state: "next", ahead: 1 }), { ...mine, arrived: true }, "عيادة")).toMatchObject({ line: "خليك جنب باب الكشف." });
    expect(patientView(turn({ state: "your_turn" }), mine, "عيادة")).toMatchObject({ big: "دورك دلوقتي", bigTone: "go", buttons: [] });
    expect(patientView(turn({ state: "passed" }), mine, "عيادة")).toMatchObject({ big: "دورك عدّى" });
    expect(patientView(turn({ state: "done" }), mine, "عيادة")).toMatchObject({ big: "زيارتك خلصت", fresh: "عيادة" });
  });
});
