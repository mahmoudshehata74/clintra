import { useLayoutEffect, useState, type RefObject } from "react";

export interface ScrollEdges {
  /** More content past the inline-start edge (scrolled away from the start). */
  start: boolean;
  /** More content past the inline-end edge. */
  end: boolean;
}

const NO_EDGES: ScrollEdges = { start: false, end: false };

/**
 * Which inline edges of a horizontal scroller still hide content, kept
 * current on scroll and on a resize of the scroller or its children.
 * `contentKey` re-reads the edges when the children themselves change.
 * Direction-agnostic: in a right-to-left scroller scrollLeft runs from 0
 * down to negative values, so the distance from the start is its absolute
 * value either way.
 */
export function useScrollEdges(ref: RefObject<HTMLElement | null>, contentKey?: string): ScrollEdges {
  const [edges, setEdges] = useState<ScrollEdges>(NO_EDGES);
  useLayoutEffect(() => {
    const element = ref.current;
    if (!element) {
      return;
    }
    const update = () => {
      const hidden = element.scrollWidth - element.clientWidth;
      const fromStart = Math.abs(element.scrollLeft);
      const start = fromStart > 1;
      const end = hidden - fromStart > 1;
      setEdges((previous) => (previous.start === start && previous.end === end ? previous : { start, end }));
    };
    update();
    element.addEventListener("scroll", update, { passive: true });
    // jsdom (the unit tests) has no ResizeObserver; the scroll listener and
    // the first read above still run there.
    const observer = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(update);
    observer?.observe(element);
    for (const child of Array.from(element.children)) {
      observer?.observe(child);
    }
    return () => {
      element.removeEventListener("scroll", update);
      observer?.disconnect();
    };
  }, [ref, contentKey]);
  return edges;
}
