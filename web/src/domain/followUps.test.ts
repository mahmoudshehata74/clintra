import { describe, expect, it } from "vitest";
import { FollowUpCloseReason, FollowUpStatus, type Visit } from "../db/types";
import {
  daysAgoPhrase,
  dueDayPhrase,
  FollowUpChoice,
  followUpChoiceOf,
  followUpProgress,
  followUpStands,
  isClinicDay,
  isInReminderWindow,
  isRemindedForDue,
  isValidFollowUpDate,
  lastFollowUpReminder,
  presetDueDate,
} from "./followUps";
import { cairoInstant } from "./time";
import { VisitSource } from "./visitSource";
import { VisitStatus } from "./visitStatus";

function visit(id: string, day: string, status: Visit["status"], overrides: Partial<Visit> = {}): Visit {
  return {
    id,
    org_id: "org-1",
    location_id: "location-1",
    practitioner_id: "doctor-1",
    patient_id: "patient-1",
    service_id: null,
    care_plan_item_id: null,
    visit_date: day,
    position: 1,
    scheduled_at: null,
    status,
    is_overbooked: false,
    source: VisitSource.Phone,
    arrived_at: null,
    started_at: null,
    ended_at: null,
    cancel_reason: null,
    rescheduled_from: null,
    created_by: "membership-1",
    created_at: "2026-12-01T08:00:00.000Z",
    note: null,
    rev: 1,
    ...overrides,
  };
}

describe("presetDueDate", () => {
  it.each([
    ["week", "2026-12-27", "2027-01-03"],
    ["two_weeks", "2026-12-27", "2027-01-10"],
    // A month is 30 days, whatever the month: across a short February and a leap day.
    ["month", "2027-01-31", "2027-03-02"],
    ["month", "2028-02-15", "2028-03-16"],
    ["week", "2026-02-25", "2026-03-04"],
  ] as const)("%s from %s is %s", (choice, visitDate, due) => {
    expect(presetDueDate(visitDate, choice)).toBe(due);
  });
});

describe("isValidFollowUpDate", () => {
  it("takes a real day after the visit, at most 730 days after it", () => {
    expect(isValidFollowUpDate("2026-12-27", "2026-12-28")).toBe(true);
    expect(isValidFollowUpDate("2026-12-27", "2026-12-27")).toBe(false);
    expect(isValidFollowUpDate("2026-12-27", "2026-12-26")).toBe(false);
    expect(isValidFollowUpDate("2026-12-27", "2028-12-26")).toBe(true);
    expect(isValidFollowUpDate("2026-12-27", "2028-12-27")).toBe(false);
    expect(isValidFollowUpDate("2026-12-27", "2027-02-29")).toBe(false);
    expect(isValidFollowUpDate("2026-12-27", "27/12/2027")).toBe(false);
  });

  it("knows real calendar days", () => {
    expect(isClinicDay("2028-02-29")).toBe(true);
    expect(isClinicDay("2027-02-29")).toBe(false);
    expect(isClinicDay("2027-13-01")).toBe(false);
    expect(isClinicDay("2027-1-01")).toBe(false);
  });
});

describe("followUpChoiceOf", () => {
  const open = (due: string) => ({ status: FollowUpStatus.Open, closed_reason: null, due_date: due });

  it("presses nothing without a row, the preset whose day matches, else the other-date chip", () => {
    expect(followUpChoiceOf(undefined, "2026-12-27")).toBeNull();
    expect(followUpChoiceOf(open("2027-01-03"), "2026-12-27")).toBe(FollowUpChoice.Week);
    expect(followUpChoiceOf(open("2027-01-10"), "2026-12-27")).toBe(FollowUpChoice.TwoWeeks);
    expect(followUpChoiceOf(open("2027-01-26"), "2026-12-27")).toBe(FollowUpChoice.Month);
    expect(followUpChoiceOf(open("2027-01-05"), "2026-12-27")).toBe(FollowUpChoice.Date);
  });

  it("presses من غير متابعة for one closed as not needed, and nothing for one the front desk closed", () => {
    expect(
      followUpChoiceOf({ status: FollowUpStatus.Closed, closed_reason: FollowUpCloseReason.NotNeeded, due_date: "2027-01-03" }, "2026-12-27"),
    ).toBe(FollowUpChoice.None);
    expect(
      followUpChoiceOf({ status: FollowUpStatus.Closed, closed_reason: FollowUpCloseReason.Refused, due_date: "2027-01-03" }, "2026-12-27"),
    ).toBeNull();
  });
});

describe("followUpProgress", () => {
  const followUp = { patient_id: "patient-1", practitioner_id: "doctor-1" };

  it("waits with no later visit", () => {
    expect(followUpProgress(followUp, "2026-12-01", [visit("origin", "2026-12-01", VisitStatus.Completed)]).kind).toBe("waiting");
  });

  it("is booked by a later visit with the same doctor that holds its slot, and done once one is completed", () => {
    const booked = visit("next", "2026-12-20", VisitStatus.Booked);
    expect(followUpProgress(followUp, "2026-12-01", [booked])).toEqual({ kind: "booked", visit: booked });
    const done = visit("came", "2026-12-15", VisitStatus.Completed);
    expect(followUpProgress(followUp, "2026-12-01", [booked, done])).toEqual({ kind: "done", visit: done });
  });

  it("is waiting again when the later visit is cancelled, missed or moved away", () => {
    for (const status of [VisitStatus.Cancelled, VisitStatus.NoShow, VisitStatus.Rescheduled]) {
      expect(followUpProgress(followUp, "2026-12-01", [visit("later", "2026-12-20", status)]).kind).toBe("waiting");
    }
  });

  it("does not count another doctor, another patient, or a visit on or before the asking visit's day", () => {
    expect(
      followUpProgress(followUp, "2026-12-01", [
        visit("other-doctor", "2026-12-20", VisitStatus.Booked, { practitioner_id: "doctor-2" }),
        visit("other-patient", "2026-12-20", VisitStatus.Booked, { patient_id: "patient-2" }),
        visit("same-day", "2026-12-01", VisitStatus.Booked),
        visit("before", "2026-11-20", VisitStatus.Completed),
      ]).kind,
    ).toBe("waiting");
  });
});

describe("followUpStands", () => {
  const followUp = { patient_id: "patient-1" };

  it("stands while its visit is still that patient's and holds its slot", () => {
    expect(followUpStands(followUp, visit("v", "2026-12-01", VisitStatus.Completed))).toBe(true);
    expect(followUpStands(followUp, visit("v", "2026-12-01", VisitStatus.InRoom))).toBe(true);
    for (const status of [VisitStatus.Cancelled, VisitStatus.NoShow, VisitStatus.Rescheduled]) {
      expect(followUpStands(followUp, visit("v", "2026-12-01", status))).toBe(false);
    }
    expect(followUpStands(followUp, visit("v", "2026-12-01", VisitStatus.Booked, { patient_id: "patient-2" }))).toBe(false);
  });
});

describe("reminders", () => {
  const message = (visitId: string, day: string, time = "10:00", templateKey = "followup_due") => ({
    visit_id: visitId,
    template_key: templateKey,
    attempted_at: cairoInstant(day, time),
  });

  it("finds the last follow-up reminder for the visit", () => {
    const messages = [
      message("v-1", "2026-12-10"),
      message("v-1", "2026-12-20"),
      message("v-1", "2026-12-25", "10:00", "custom"),
      message("v-2", "2026-12-26"),
    ];
    expect(lastFollowUpReminder(messages, "v-1")).toBe(cairoInstant("2026-12-20", "10:00"));
    expect(lastFollowUpReminder(messages, "v-3")).toBeNull();
  });

  it("counts a reminder for a due date from the Cairo day its window opens, two days before", () => {
    // 2026-12-18 00:10 in Cairo is still 2026-12-17 in UTC: the Cairo day decides.
    expect(isRemindedForDue([message("v-1", "2026-12-18", "00:10")], "v-1", "2026-12-20")).toBe(true);
    expect(isRemindedForDue([message("v-1", "2026-12-17", "23:50")], "v-1", "2026-12-20")).toBe(false);
    expect(isRemindedForDue([message("v-2", "2026-12-19")], "v-1", "2026-12-20")).toBe(false);
  });

  it("suggests from two days before the due date to fourteen after", () => {
    expect(isInReminderWindow("2026-12-30", "2026-12-27")).toBe(false);
    expect(isInReminderWindow("2026-12-29", "2026-12-27")).toBe(true);
    expect(isInReminderWindow("2026-12-13", "2026-12-27")).toBe(true);
    expect(isInReminderWindow("2026-12-12", "2026-12-27")).toBe(false);
  });
});

describe("phrases", () => {
  it.each([
    ["2026-12-27", "النهارده"],
    ["2026-12-28", "بكرة"],
    ["2026-12-29", "بعد يومين"],
    ["2027-01-02", "بعد 6 أيام"],
    ["2026-12-26", "امبارح"],
    ["2026-12-25", "من يومين"],
    ["2026-12-21", "من 6 أيام"],
    ["2026-12-15", "من 12 يوم"],
    // Across a month end and a year end.
    ["2026-11-30", "من 27 يوم"],
  ])("due %s reads %s on 2026-12-27", (due, phrase) => {
    expect(dueDayPhrase(due, "2026-12-27")).toBe(phrase);
  });

  it("says how long ago in days", () => {
    expect(daysAgoPhrase(1)).toBe("امبارح");
    expect(daysAgoPhrase(2)).toBe("من يومين");
    expect(daysAgoPhrase(10)).toBe("من 10 أيام");
    expect(daysAgoPhrase(21)).toBe("من 21 يوم");
  });
});
