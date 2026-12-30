import { describe, expect, it } from "vitest";
import { sidebarStrings } from "../components/strings";
import { navItemsFor } from "./navigation";
import { Role } from "./role";

const DAY = { key: "day", label: sidebarStrings.navDay };
const DASHBOARD = { key: "dashboard", label: sidebarStrings.navDashboard };
const PATIENTS = { key: "patients", label: sidebarStrings.navPatients };
const FOLLOW_UPS = { key: "followups", label: sidebarStrings.navFollowUps };
const DOCTOR = { key: "doctor", label: sidebarStrings.navDoctor };
const VISIT = { key: "visit", label: sidebarStrings.navVisit };
const MESSAGES = { key: "messages", label: sidebarStrings.navMessages };
const AUDIT = { key: "audit", label: sidebarStrings.navAudit };
const REPORTS = { key: "reports", label: sidebarStrings.navReports };
const SETTINGS = { key: "settings", label: sidebarStrings.navSettings };

describe("navItemsFor", () => {
  it("keeps reports for a linked member when the doctor is inactive", () => {
    expect(navItemsFor(Role.Practitioner, true, { enforced: false }, false))
      .toEqual([DAY, PATIENTS, FOLLOW_UPS, MESSAGES, AUDIT, REPORTS]);
  });
  it("shows day, patients, follow-ups, messages, then the audit log to an assistant", () => {
    expect(navItemsFor(Role.Assistant, false)).toEqual([DAY, PATIENTS, FOLLOW_UPS, MESSAGES, AUDIT]);
  });

  it("shows day, patients, follow-ups, messages, then the audit log to a practitioner", () => {
    expect(navItemsFor(Role.Practitioner, false)).toEqual([DAY, PATIENTS, FOLLOW_UPS, MESSAGES, AUDIT]);
  });

  it("shows day, patients, follow-ups, messages, then the audit log to a manager", () => {
    expect(navItemsFor(Role.Manager, false)).toEqual([DAY, PATIENTS, FOLLOW_UPS, MESSAGES, AUDIT]);
  });

  it("shows day, patients, follow-ups, messages, the audit log, reports, then settings to an owner", () => {
    expect(navItemsFor(Role.Owner, false)).toEqual([DAY, PATIENTS, FOLLOW_UPS, MESSAGES, AUDIT, REPORTS, DASHBOARD, SETTINGS]);
  });

  it("adds the doctor's day, then the current visit, right after patients and follow-ups for any role tied to a practitioner, with messages after them, and reports after the audit log", () => {
    expect(navItemsFor(Role.Assistant, true)).toEqual([DAY, PATIENTS, FOLLOW_UPS, DOCTOR, VISIT, MESSAGES, AUDIT, REPORTS]);
    expect(navItemsFor(Role.Practitioner, true)).toEqual([DAY, PATIENTS, FOLLOW_UPS, DOCTOR, VISIT, MESSAGES, AUDIT, REPORTS]);
    expect(navItemsFor(Role.Manager, true)).toEqual([DAY, PATIENTS, FOLLOW_UPS, DOCTOR, VISIT, MESSAGES, AUDIT, REPORTS]);
    expect(navItemsFor(Role.Owner, true)).toEqual([DAY, PATIENTS, FOLLOW_UPS, DOCTOR, VISIT, MESSAGES, AUDIT, REPORTS, DASHBOARD, SETTINGS]);
  });
});
