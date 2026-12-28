import { describe, expect, it } from "vitest";
import type { Proposal } from "../../domain/bookAllPlanner";
import { ScheduleMode } from "../../domain/scheduleMode";
import { bookButtonLabel, chosenProposals, proposalTag, proposalWhen } from "./bookAllModel";

function proposal(overrides: Partial<Proposal> = {}): Proposal {
  return {
    itemId: "item-4", sequence: 4, serviceId: "svc", day: "2026-12-29", time: "17:30", status: "free", requestedTime: null,
    reason: null, mode: ScheduleMode.Slots, ...overrides,
  };
}

const SLOTS = ["17:00", "17:30", "18:00"];

describe("book all rows", () => {
  it("read the day as the design does, with the time when it has one", () => {
    expect(proposalWhen(proposal())).toBe("التلات 29 / 12 · 17:30");
    expect(proposalWhen(proposal({ day: "2027-01-02", time: "09:00" }))).toBe("السبت 2 / 1 · 9:00");
    expect(proposalWhen(proposal({ time: null }))).toBe("التلات 29 / 12");
    expect(proposalWhen(proposal({ day: null, time: null }))).toBe("");
  });

  it("tag each row as the design does", () => {
    expect(proposalTag(proposal(), SLOTS, false)).toEqual({ tone: "ok", text: "فاضي" });
    expect(proposalTag(proposal({ time: null, mode: ScheduleMode.Queue }), [], false)).toEqual({ tone: "ok", text: "في الطابور" });
    expect(proposalTag(proposal({ status: "moved", time: "18:00", requestedTime: "17:30" }), SLOTS, false)).toEqual({
      tone: "warn", text: "17:30 محجوز، ده أقرب ميعاد",
    });
    expect(proposalTag(proposal({ status: "moved", time: "18:00", requestedTime: "17:45" }), SLOTS, false).text).toBe("17:45 برا المواعيد، ده أقرب ميعاد");
    expect(proposalTag(proposal({ status: "closed", time: null, reason: "إجازة للدكتور" }), [], false)).toEqual({ tone: "bad", text: "إجازة للدكتور" });
    expect(proposalTag(proposal({ status: "closed", time: null }), [], false).text).toBe("الدكتور مش شغال اليوم ده");
    expect(proposalTag(proposal({ status: "full", time: null }), [], false).text).toBe("اليوم مليان");
    expect(proposalTag(proposal({ status: "beyond", day: null, time: null }), [], false).text).toBe("مفيش يوم من الأيام دي في خلال 6 شهور");
    expect(proposalTag(proposal(), SLOTS, true)).toEqual({ tone: "bad", text: "مش هتتحجز" });
  });

  it("book only what can be booked and was not left out, and say how many", () => {
    const rows = [proposal(), proposal({ itemId: "item-5", status: "closed" }), proposal({ itemId: "item-6", status: "moved" }), proposal({ itemId: "item-7" })];
    expect(chosenProposals(rows, new Set(["item-7"])).map((row) => row.itemId)).toEqual(["item-4", "item-6"]);
    expect(bookButtonLabel(1)).toBe("احجز جلسة واحدة");
    expect(bookButtonLabel(2)).toBe("احجز جلستين");
    expect(bookButtonLabel(4)).toBe("احجز 4 جلسات");
    expect(bookButtonLabel(11)).toBe("احجز 11 جلسة");
  });
});
