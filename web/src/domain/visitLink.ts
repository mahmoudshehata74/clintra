import { addDaysToClinicDay, cairoInstant, type ClinicDay } from "./time";

/**
 * A message's confirmation link (SPEC, P9 A): a 128-bit random token,
 * unpadded base64url (22 characters, the server's LinkPageController
 * pattern), its sha256 stored as lower-case hex, and the page address the
 * patient opens. The token itself is only ever in the text handed to
 * WhatsApp.
 */
export function makeLinkToken(): string {
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  return btoa(String.fromCharCode(...bytes)).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}

export async function linkTokenHash(token: string): Promise<string> {
  const digest = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(token));
  return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, "0")).join("");
}

/** 06:00 Cairo the morning after the visit's day (evening clinics run late): when its link stops answering. */
export function linkExpiry(day: ClinicDay): string {
  return new Date(Date.parse(cairoInstant(addDaysToClinicDay(day, 1), "06:00"))).toISOString();
}

/**
 * The public address links are made under (VITE_PUBLIC_LINK_BASE, e.g.
 * "https://app.example.com"), or null where links are not available — no
 * address configured, or the demo — and the message's link line is dropped.
 */
export function publicLinkBase(env: Record<string, unknown> = import.meta.env): string | null {
  const base = typeof env.VITE_PUBLIC_LINK_BASE === "string" ? env.VITE_PUBLIC_LINK_BASE.trim() : "";
  return /^https:\/\/[^\s/]+$/.test(base.replace(/\/+$/, "")) ? base.replace(/\/+$/, "") : null;
}

export function linkUrl(base: string, token: string): string {
  return `${base}/r/${token}`;
}
