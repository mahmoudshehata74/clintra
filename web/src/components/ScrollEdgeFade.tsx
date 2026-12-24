import type { ScrollEdges } from "./useScrollEdges";

interface ScrollEdgeFadeProps {
  edges: ScrollEdges;
  /** The gradient's solid end, the scroller's own background at that edge: a complete `to-*` class. */
  startColor: string;
  endColor: string;
  /** Placement shared by both fades (the parent is their positioned box), e.g. "inset-y-0". */
  className?: string;
}

/**
 * A soft fade over each edge of a horizontal scroller that still hides
 * content, so a row cut by the screen edge reads as "more this way". The
 * fades sit over the scroller (its positioned parent holds them), never take
 * a tap, and are hidden from assistive technology and print.
 */
export default function ScrollEdgeFade({ edges, startColor, endColor, className = "inset-y-0" }: ScrollEdgeFadeProps) {
  const shared = `pointer-events-none absolute w-8 from-transparent print:hidden ${className}`;
  return (
    <>
      {edges.start && (
        <span aria-hidden="true" data-scroll-fade="start" className={`${shared} start-0 ltr:bg-linear-to-l rtl:bg-linear-to-r ${startColor}`} />
      )}
      {edges.end && (
        <span aria-hidden="true" data-scroll-fade="end" className={`${shared} end-0 ltr:bg-linear-to-r rtl:bg-linear-to-l ${endColor}`} />
      )}
    </>
  );
}
