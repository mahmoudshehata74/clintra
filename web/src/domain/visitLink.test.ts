import { describe, expect, it } from "vitest";
import { CONFIRM_LINK_TOKEN, effectiveBody, MessageTemplateKey, renderTemplate, withLinkLines } from "./messageTemplates";
import { linkExpiry, linkTokenHash, linkUrl, makeLinkToken, publicLinkBase } from "./visitLink";
import { latestResponses } from "./visitResponses";

describe("the confirmation link", () => {
  it("is a 128-bit base64url token whose sha256 is stored as lower-case hex", async () => {
    const token = makeLinkToken();
    expect(token).toMatch(/^[A-Za-z0-9_-]{22}$/);
    expect(makeLinkToken()).not.toBe(token);
    expect(await linkTokenHash("abc")).toBe("ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad");
  });

  it("ends with its visit's day in Cairo", () => {
    // Evening clinics run late: 06:00 Cairo the next morning.
    expect(linkExpiry("2026-12-28")).toBe("2026-12-29T04:00:00.000Z");
    // Summer time (UTC+3) on both sides.
    expect(linkExpiry("2026-07-01")).toBe("2026-07-02T03:00:00.000Z");
  });

  it("is made under a configured https address only", () => {
    expect(publicLinkBase({ VITE_PUBLIC_LINK_BASE: "https://app.example.com/" })).toBe("https://app.example.com");
    expect(publicLinkBase({ VITE_PUBLIC_LINK_BASE: "" })).toBeNull();
    expect(publicLinkBase({ VITE_PUBLIC_LINK_BASE: "http://app.example.com" })).toBeNull();
    expect(publicLinkBase({})).toBeNull();
    expect(linkUrl("https://app.example.com", "tok")).toBe("https://app.example.com/r/tok");
  });
});

describe("the link line of a message", () => {
  const body = effectiveBody(MessageTemplateKey.BookingConfirmation, null);

  it("is in the confirmation and reminder defaults on a line of its own", () => {
    expect(body.split("\n").filter((line) => line.includes(CONFIRM_LINK_TOKEN))).toHaveLength(1);
    expect(effectiveBody(MessageTemplateKey.AppointmentReminder, null)).toContain(CONFIRM_LINK_TOKEN);
    expect(effectiveBody(MessageTemplateKey.PostVisitFollowup, null)).not.toContain(CONFIRM_LINK_TOKEN);
  });

  it("stays as written where links are available, and is dropped whole where they are not, never shown as missing", () => {
    const values = { patient_name: "كريم", clinic_name: "عيادة", date: "2026-12-28", time: "17:30", doctor_name: "د. أحمد", clinic_phone: "+201001234567" } as const;
    const withLinks = renderTemplate(body, values, { links: true });
    expect(withLinks.text).toContain(CONFIRM_LINK_TOKEN);
    expect(withLinks.missing).toEqual([]);
    const without = renderTemplate(body, values);
    expect(without.text).not.toContain("confirm_link");
    expect(without.text).not.toContain("لينك");
    expect(without.missing).toEqual([]);
    expect(withLinkLines("a\nلينك: {{confirm_link}}\nb", false)).toBe("a\nb");
    // A clinic's own body without the link is left alone.
    expect(withLinkLines("a\nb", false)).toBe("a\nb");
  });
});

describe("latestResponses", () => {
  it("keeps each visit's latest answer", () => {
    const map = latestResponses([
      { id: "1", visit_id: "v1", response: "coming", created_at: "2026-12-27T10:00:00Z" },
      { id: "2", visit_id: "v1", response: "postpone", created_at: "2026-12-27T11:00:00Z" },
      { id: "3", visit_id: "v2", response: "coming", created_at: "2026-12-27T09:00:00Z" },
    ]);
    expect([...map]).toEqual([["v1", "postpone"], ["v2", "coming"]]);
  });
});
