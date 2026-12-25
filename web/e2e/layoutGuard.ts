import type { Locator } from "@playwright/test";

// The layout guard's measurements (layout-guard.spec.ts), taken on whatever
// is on screen: every visible text run and control inside the scope is
// measured, and four things fail it —
//   - a text cut with an ellipsis down to less than MIN_TRUNCATED_PX wide;
//   - two text or control boxes of the same layer that intersect while
//     neither holds the other;
//   - a text or control box that escapes its row or card (or the viewport);
//   - any sideways scroll: of the page, or of an element that is not one of
//     the intentional scrollers, which carry data-scroll-x.

/** The attribute that marks an intentional horizontal scroller. */
export const SCROLL_X_ATTRIBUTE = "data-scroll-x";

/** A truncated text narrower than this reads as a stub, not a name. */
const MIN_TRUNCATED_PX = 48;

/** Below this overlap (px, on both axes) two boxes only touch. */
const OVERLAP_TOLERANCE_PX = 1;

/** Measures the scope and returns every finding as a readable line. */
export async function layoutFindings(scope: Locator): Promise<string[]> {
  return scope.evaluate(
    (root, { scrollX, minTruncated, tolerance }) => {
      type Box = { left: number; top: number; right: number; bottom: number };
      const findings: string[] = [];
      const viewportWidth = document.documentElement.clientWidth;

      const describe = (element: Element) => {
        const text = (element.getAttribute("aria-label") || element.textContent || "").trim().replace(/\s+/g, " ").slice(0, 40);
        return `<${element.tagName.toLowerCase()}> "${text}"`;
      };
      const round = (box: Box) => `[${Math.round(box.left)},${Math.round(box.top)} ${Math.round(box.right - box.left)}×${Math.round(box.bottom - box.top)}]`;
      const intersect = (a: Box, b: Box): Box | null => {
        const box = { left: Math.max(a.left, b.left), top: Math.max(a.top, b.top), right: Math.min(a.right, b.right), bottom: Math.min(a.bottom, b.bottom) };
        return box.right - box.left > tolerance && box.bottom - box.top > tolerance ? box : null;
      };
      const clips = (style: CSSStyleDeclaration) => style.overflowX !== "visible" || style.overflowY !== "visible";
      const scrolls = (value: string) => value === "auto" || value === "scroll";

      const isShown = (element: HTMLElement) => {
        if (!element.checkVisibility({ opacityProperty: true, visibilityProperty: true })) {
          return false;
        }
        const rect = element.getBoundingClientRect();
        // A visually hidden element (sr-only) is a 1px clipped box.
        return rect.width > 1 && rect.height > 1;
      };

      // The boxes the user sees for an element's own text: one per line of
      // its direct text runs (a wrapped inline run's bounding box would
      // cover its neighbours on those lines), each cut to the em box (line
      // boxes with tight leading overlap by a pixel or two by design), and
      // clipped to the element when the element clips (an ellipsis).
      const textLines = (element: HTMLElement): Box[] => {
        const style = getComputedStyle(element);
        const fontSize = parseFloat(style.fontSize);
        const own = element.getBoundingClientRect();
        const lines: Box[] = [];
        for (const node of Array.from(element.childNodes)) {
          if (node.nodeType !== Node.TEXT_NODE || !node.textContent?.trim()) {
            continue;
          }
          const range = document.createRange();
          range.selectNodeContents(node);
          for (const rect of Array.from(range.getClientRects())) {
            if (rect.width < 1) {
              continue;
            }
            const middle = rect.top + rect.height / 2;
            const line = { left: rect.left, right: rect.right, top: middle - fontSize / 2, bottom: middle + fontSize / 2 };
            lines.push(clips(style) ? { ...line, left: Math.max(line.left, own.left), right: Math.min(line.right, own.right) } : line);
          }
        }
        return lines;
      };

      // The layer an element paints in: its nearest positioned-out-of-flow
      // ancestor (a sheet, a popover, a sticky head), or the page.
      const layerOf = (element: Element): Element => {
        for (let node: Element | null = element; node; node = node.parentElement) {
          const position = getComputedStyle(node).position;
          if (position === "fixed" || position === "absolute" || position === "sticky") {
            return node;
          }
        }
        return document.documentElement;
      };

      // The row or card an element must stay inside: the nearest list row,
      // table row, dialog, menu, or clipping box above it. Along an axis a
      // box between them scrolls, the element may run past (that is what
      // scrolling is for), and so may it past a text cut with an ellipsis
      // (what the ellipsis is for); with none, the viewport's width is the
      // limit.
      const containerOf = (element: Element) => {
        let freeX = false;
        let freeY = false;
        for (let node = element.parentElement; node && node !== document.body; node = node.parentElement) {
          const style = getComputedStyle(node);
          if (style.textOverflow === "ellipsis") {
            freeX = true;
            continue;
          }
          const isRow = node.matches('li, tr, [role="dialog"], [role="menu"]');
          if (isRow || clips(style)) {
            if (scrolls(style.overflowX)) {
              freeX = true;
            }
            if (scrolls(style.overflowY)) {
              freeY = true;
            }
            if (!scrolls(style.overflowX) && !scrolls(style.overflowY)) {
              return { container: node as HTMLElement, freeX, freeY };
            }
          }
        }
        return { container: null, freeX, freeY };
      };

      // The part of a box left visible by the clipping boxes above it.
      const visiblePart = (element: Element, box: Box): Box | null => {
        let visible: Box | null = box;
        for (let node = element.parentElement; node && visible; node = node.parentElement) {
          if (clips(getComputedStyle(node))) {
            const rect = node.getBoundingClientRect();
            const cut: Box = { left: Math.max(visible.left, rect.left), top: Math.max(visible.top, rect.top), right: Math.min(visible.right, rect.right), bottom: Math.min(visible.bottom, rect.bottom) };
            visible = cut.right > cut.left && cut.bottom > cut.top ? cut : null;
          }
        }
        return visible;
      };

      const scopeRoot = root as HTMLElement;
      const all = [scopeRoot, ...Array.from(scopeRoot.querySelectorAll<HTMLElement>("*"))];
      const controls = all.filter((element) => element.matches('button, a[href], [role="button"], input:not([type="hidden"]), select, textarea') && isShown(element));
      const texts: { element: HTMLElement; box: Box }[] = [];
      for (const element of all) {
        if (element.matches("script, style, svg, svg *") || !isShown(element)) {
          continue;
        }
        for (const box of textLines(element)) {
          texts.push({ element, box });
        }
      }

      // 1. Truncated text too narrow to read, down to none at all: an
      //    ellipsis box squeezed to zero width still counts.
      for (const element of all) {
        const style = getComputedStyle(element);
        if (
          style.textOverflow === "ellipsis" &&
          element.textContent?.trim() &&
          element.checkVisibility({ opacityProperty: true, visibilityProperty: true }) &&
          element.scrollWidth > element.clientWidth + 1 &&
          element.clientWidth < minTruncated
        ) {
          findings.push(`truncated to ${element.clientWidth}px: ${describe(element)}`);
        }
      }

      // An element's content box (its border box less border and padding).
      const contentEdges = (element: HTMLElement): Box => {
        const rect = element.getBoundingClientRect();
        const style = getComputedStyle(element);
        return {
          left: rect.left + parseFloat(style.borderLeftWidth) + parseFloat(style.paddingLeft),
          right: rect.right - parseFloat(style.borderRightWidth) - parseFloat(style.paddingRight),
          top: rect.top + parseFloat(style.borderTopWidth) + parseFloat(style.paddingTop),
          bottom: rect.bottom - parseFloat(style.borderBottomWidth) - parseFloat(style.paddingBottom),
        };
      };

      // 1b. An atomic box with text (an inline-block) that crosses the end
      //     of a line cut with an ellipsis: Chrome hides it whole behind
      //     the "…", so its text vanishes instead of truncating.
      for (const line of all) {
        if (getComputedStyle(line).textOverflow !== "ellipsis" || line.scrollWidth <= line.clientWidth + 1) {
          continue;
        }
        const end = contentEdges(line);
        for (const part of Array.from(line.querySelectorAll<HTMLElement>("*"))) {
          const display = getComputedStyle(part).display;
          if (!part.textContent?.trim() || (display !== "inline-block" && display !== "inline-flex" && display !== "inline-grid")) {
            continue;
          }
          const rect = part.getBoundingClientRect();
          if (rect.left < end.left - tolerance || rect.right > end.right + tolerance) {
            findings.push(`hidden whole behind an ellipsis: ${describe(part)} in ${describe(line)}`);
          }
        }
      }

      // 2. Visible parts of boxes of the same layer that intersect, neither
      //    holding the other.
      const boxes = [
        ...texts.map(({ element, box }) => ({ element, box, layer: layerOf(element) })),
        ...controls.map((element) => ({ element, box: element.getBoundingClientRect() as Box, layer: layerOf(element) })),
      ].map((entry) => ({ ...entry, visible: visiblePart(entry.element, entry.box) }));
      for (let i = 0; i < boxes.length; i++) {
        for (let j = i + 1; j < boxes.length; j++) {
          const a = boxes[i];
          const b = boxes[j];
          if (!a.visible || !b.visible || a.layer !== b.layer || a.element.contains(b.element) || b.element.contains(a.element)) {
            continue;
          }
          const overlap = intersect(a.visible, b.visible);
          if (overlap) {
            findings.push(`overlap ${round(overlap)}: ${describe(a.element)} and ${describe(b.element)}`);
          }
        }
      }

      // 3. Boxes that escape their row or card, or the viewport. In-flow
      //    content must stay inside the content box (running into a row's
      //    padding is escaping it too); a box positioned out of flow below
      //    the container is placed against its padding box by design, so it
      //    must stay inside the border box.
      for (const { element, box } of boxes) {
        const { container, freeX, freeY } = containerOf(element);
        let positioned = false;
        for (let node: HTMLElement | null = element; container && node && node !== container; node = node.parentElement) {
          const position = getComputedStyle(node).position;
          positioned ||= position === "absolute" || position === "fixed";
        }
        const limit: Box = !container
          ? { left: 0, right: viewportWidth, top: -Infinity, bottom: Infinity }
          : positioned
            ? container.getBoundingClientRect()
            : contentEdges(container);
        const outX = !freeX && (box.left < limit.left - tolerance || box.right > limit.right + tolerance);
        const outY = !freeY && container !== null && (box.top < limit.top - tolerance || box.bottom > limit.bottom + tolerance);
        if (outX || outY) {
          findings.push(`escapes ${container ? describe(container) : "the viewport"} ${round(limit)}: ${describe(element)} ${round(box)}`);
        }
      }

      // 4. Sideways scroll: the page, or an element not marked as a scroller.
      const pageOverflow = document.documentElement.scrollWidth - viewportWidth;
      // The outermost boxes inside `within` that run past its inline edges.
      const culprits = (within: Element, left: number, right: number) => {
        const outside = (element: Element) => {
          const rect = element.getBoundingClientRect();
          return rect.width > 0 && (rect.left < left - tolerance || rect.right > right + tolerance);
        };
        return Array.from(within.querySelectorAll("*"))
          .filter((element) => !element.parentElement?.closest(`[${scrollX}]`))
          .filter((element) => outside(element) && !(element.parentElement && element.parentElement !== within && outside(element.parentElement)))
          .map((element) => `${describe(element)} ${round(element.getBoundingClientRect())}`)
          .join(", ");
      };
      if (pageOverflow > 0) {
        findings.push(`page scrolls sideways by ${pageOverflow}px: ${culprits(document.body, 0, viewportWidth)}`);
      }
      for (const element of all) {
        if (element.scrollWidth > element.clientWidth + 1 && scrolls(getComputedStyle(element).overflowX) && !element.hasAttribute(scrollX) && isShown(element)) {
          const rect = element.getBoundingClientRect();
          findings.push(`unmarked sideways scroller (${element.scrollWidth - element.clientWidth}px): ${describe(element)}: ${culprits(element, rect.left, rect.right)}`);
        }
      }

      return [...new Set(findings)];
    },
    { scrollX: SCROLL_X_ATTRIBUTE, minTruncated: MIN_TRUNCATED_PX, tolerance: OVERLAP_TOLERANCE_PX },
  );
}

