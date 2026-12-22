import { useLayoutEffect } from "react";

/**
 * Applies `css` to the document while mounted, as a constructed stylesheet
 * (document.adoptedStyleSheets) rather than a <style> element: the app's
 * Content-Security-Policy allows no inline styles (contentSecurityPolicy.ts),
 * and CSP does not govern the CSSOM. A layout effect, so the sheet is in
 * place before any parent's effect runs (window.print, for the prescription).
 */
export default function AdoptedStyleSheet({ css }: { css: string }) {
  useLayoutEffect(() => {
    const sheet = new CSSStyleSheet();
    sheet.replaceSync(css);
    document.adoptedStyleSheets = [...document.adoptedStyleSheets, sheet];
    return () => {
      document.adoptedStyleSheets = document.adoptedStyleSheets.filter((adopted) => adopted !== sheet);
    };
  }, [css]);
  return null;
}
