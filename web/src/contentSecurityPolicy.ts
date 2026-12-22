/**
 * The app host's Content-Security-Policy. The app origin holds the device's
 * sign-in token and its non-extractable keys, so a script injected into it
 * would act as the device: the policy lets only the app's own files run.
 *
 * - script-src: the built bundles (same origin) and index.html's one inline
 *   pre-paint script, by hash. Nothing is evaluated from strings.
 * - style-src: the built stylesheet only. React sets `style` props through
 *   the CSSOM, and the prescription print header is a constructed
 *   stylesheet (PrescriptionPrintSheet), neither of which CSP governs.
 * - connect-src: this origin and the API origin the build talks to.
 *
 * deploy/nginx/app.conf.template sends exactly this policy with
 * `https://${API_HOST}` as the API origin (contentSecurityPolicy.test.ts
 * keeps the two equal), and `vite preview` sends it to the browser tests,
 * so every end-to-end spec runs under it (vite.config.ts).
 */

/** sha256 of index.html's inline script, as CSP writes it (contentSecurityPolicy.test.ts recomputes it). */
export const APPEARANCE_SCRIPT_HASH = "sha256-GGoWEUsZZ6h1cNufXSqEw46/7yaHLWePNG3FO7QeQ3s=";

export function contentSecurityPolicy(options: { apiOrigin: string | null; reportUri?: string }): string {
  const connect = ["'self'", ...(options.apiOrigin === null ? [] : [options.apiOrigin])];
  const directives = [
    "default-src 'self'",
    `script-src 'self' '${APPEARANCE_SCRIPT_HASH}'`,
    "style-src 'self'",
    "img-src 'self' data:",
    "font-src 'self'",
    `connect-src ${connect.join(" ")}`,
    "worker-src 'self'",
    "manifest-src 'self'",
    "object-src 'none'",
    "base-uri 'none'",
    "form-action 'self'",
    "frame-ancestors 'none'",
    ...(options.reportUri === undefined ? [] : [`report-uri ${options.reportUri}`]),
  ];
  return directives.join("; ");
}
