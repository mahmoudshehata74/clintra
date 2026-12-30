import { useLayoutEffect, useRef, type ReactNode } from "react";
import { isSupportMode } from "../auth/supportMode";
import { identityChipName } from "../auth/supportIdentity";
import { authStrings } from "../auth/authStrings";
import { clearActiveSession } from "../auth/session";
import { useActingStaffName } from "../auth/useActingMembership";
import { navItemsFor, type NavItem } from "../domain/navigation";
import { useIdentityAccess } from "../auth/permissions";
import type { Role } from "../domain/role";
import type { ClinicDay } from "../domain/time";
import SyncStatusChip from "../screens/day/SyncStatusChip";
import AppearanceToggle from "./AppearanceToggle";
import ScrollEdgeFade from "./ScrollEdgeFade";
import { useScrollEdges } from "./useScrollEdges";
import { formatAppBarDate } from "./appBarDate";
import Button from "./ui/Button";
import { appBarStrings, sidebarStrings } from "./strings";

interface AppShellProps {
  role: Role;
  /** The acting membership is tied to a practitioner, including for historical reports. */
  hasPractitioner: boolean;
  /** An inactive linked practitioner has no live doctor screens. */
  hasActivePractitioner?: boolean;
  activeItem: NavItem["key"];
  onSelect: (key: NavItem["key"]) => void;
  /** The current screen's own title — e.g. "يوم العيادة". */
  title: ReactNode;
  /** The day currently on screen — one source with the grid below it, since a dev-only affordance can pin it away from the real current day. */
  today: ClinicDay;
  /**
   * Overrides the app bar's "who" name (and its avatar initial), which is
   * otherwise the acting user's own name — the doctor's day shows the
   * practitioner whose day it is (reference screen 9's `.appbar .who`).
   */
  whoName?: string;
  supportAdminName?: string;
  children: ReactNode;
}

function SidebarIcon({ path }: { path: ReactNode }) {
  return (
    <svg
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.6}
      strokeLinecap="round"
      strokeLinejoin="round"
      className="h-5 w-5 shrink-0"
      aria-hidden="true"
    >
      {path}
    </svg>
  );
}

const ICON_PATHS: Record<NavItem["key"], ReactNode> = {
  dashboard: (
    <>
      <rect x="3" y="3" width="8" height="8" rx="1" />
      <rect x="13" y="3" width="8" height="8" rx="1" />
      <rect x="3" y="13" width="8" height="8" rx="1" />
      <rect x="13" y="13" width="8" height="8" rx="1" />
    </>
  ),
  day: (
    <>
      <rect x="3" y="4" width="18" height="17" rx="2" />
      <line x1="3" y1="9" x2="21" y2="9" />
      <line x1="7" y1="2" x2="7" y2="6" />
      <line x1="17" y1="2" x2="17" y2="6" />
    </>
  ),
  // A person: a head over shoulders.
  patients: (
    <>
      <circle cx="12" cy="8" r="4" />
      <path d="M5 21v-1a7 7 0 0 1 14 0v1" />
    </>
  ),
  // A calendar page with a return arrow: coming back on a date.
  followups: (
    <>
      <rect x="3" y="4" width="18" height="17" rx="2" />
      <line x1="3" y1="9" x2="21" y2="9" />
      <path d="M15 15h-6l2-2M9 15l2 2" />
    </>
  ),
  // A stethoscope: two ear tubes joining into one, ending in the chest piece.
  doctor: (
    <>
      <path d="M6 3v5a5 5 0 0 0 10 0V3" />
      <path d="M11 13v3a4 4 0 0 0 8 0v-2" />
      <circle cx="19" cy="12" r="2" />
    </>
  ),
  // A clipboard: the visit's own record, its clip on top and three lines.
  visit: (
    <>
      <rect x="5" y="4" width="14" height="17" rx="2" />
      <path d="M9 4V3h6v1" />
      <line x1="9" y1="10" x2="15" y2="10" />
      <line x1="9" y1="14" x2="15" y2="14" />
      <line x1="9" y1="18" x2="13" y2="18" />
    </>
  ),
  // A speech bubble with two lines of text: a message.
  messages: (
    <>
      <path d="M4 5h16a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H9l-4 3v-3H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1z" />
      <line x1="7" y1="9" x2="17" y2="9" />
      <line x1="7" y1="13" x2="14" y2="13" />
    </>
  ),
  // A timeline: three dots on a rail, each with its line of text.
  audit: (
    <>
      <line x1="6" y1="4" x2="6" y2="20" />
      <circle cx="6" cy="7" r="1.5" />
      <circle cx="6" cy="12" r="1.5" />
      <circle cx="6" cy="17" r="1.5" />
      <line x1="11" y1="7" x2="20" y2="7" />
      <line x1="11" y1="12" x2="18" y2="12" />
      <line x1="11" y1="17" x2="20" y2="17" />
    </>
  ),
  // A bar chart on its baseline: figures over a period.
  reports: (
    <>
      <line x1="4" y1="20" x2="20" y2="20" />
      <rect x="6" y="11" width="3" height="9" />
      <rect x="11" y="6" width="3" height="14" />
      <rect x="16" y="14" width="3" height="6" />
    </>
  ),
  settings: (
    <>
      <line x1="4" y1="6" x2="20" y2="6" />
      <circle cx="9" cy="6" r="2" />
      <line x1="4" y1="12" x2="20" y2="12" />
      <circle cx="15" cy="12" r="2" />
      <line x1="4" y1="18" x2="20" y2="18" />
      <circle cx="9" cy="18" r="2" />
    </>
  ),
};

// An un-pressed item (`.tb-nav button`'s own look: transparent, on-dark-dim,
// hover lightens). The active look (lighter fill + a copper marker) is not
// in the prototype's own `.tb-nav` rule — it never draws a pressed state —
// so it's designed here: a copper edge on the side that reads as "forward"
// in each layout (the bottom edge of a bottom-bar pill, the leading edge of
// a rail row).
//
// Border/background/text colour live in ITEM_INACTIVE/ITEM_ACTIVE below, not
// here, so exactly one class of each ever applies — never both an inactive
// and an active colour utility on the same render. Tailwind's cascade is by
// generated-sheet order, not by position in the className string (see
// Button.tsx's BASE comment), so two classes setting the same property would
// leave the winner up to that order instead of to isActive.
const ITEM_BASE =
  "flex min-h-12 flex-1 flex-col items-center justify-center gap-0.5 rounded-chip border-b-2 px-2 py-1.5 text-center text-[11px] font-medium transition-colors duration-150 " +
  "hover:bg-glass/[0.10] hover:text-on-dark " +
  "focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green focus-visible:ring-offset-2 focus-visible:ring-offset-ink " +
  "sm:w-full sm:flex-none sm:flex-row sm:justify-start sm:gap-2 sm:border-b-0 sm:border-s-2 sm:px-3 sm:py-2 sm:text-sm";

// At rest: transparent border (reserved so taking the active state never
// shifts the row's size), no background fill, dim on-dark text.
const ITEM_INACTIVE = "border-transparent bg-transparent text-on-dark-dim";
const ITEM_ACTIVE = "border-copper bg-glass/[0.14] text-on-dark";

/**
 * The app-wide navigation rail, in the prototype's own dark-chrome language:
 * the ink-gradient surface and copper accent edge `.topbar` uses, the brand
 * block `.appbar .brand`/`.brand .logo`/`.brand-t` draws, and each item
 * styled after `.tb-nav button` (adapted from that control's own horizontal
 * segmented layout to this rail's vertical one — the prototype never shows
 * a sidebar at all; "navigation is a role-dependent sidebar" is a settled
 * deviation from it, per docs/design-rule.md).
 *
 * Items come from navItemsFor(role, hasPractitioner) — today "day",
 * "patients", "messages" and "audit" (every role), "doctor" and "visit" (a
 * membership tied to a practitioner), "reports" (the owner and a membership
 * tied to a practitioner) and "settings" (owner only, the same gate the day
 * screen's own settings entry always used). When the items outgrow the bar
 * (a narrow phone) or the rail (a short window), it scrolls, so the last one
 * stays reachable; on the bottom bar the current item is scrolled into view
 * and a fade over an edge shows more items lie that way. Rendering is generic over whatever that returns, so a later
 * task that appends an item needs no change here, only an icon entry above.
 *
 * Below the `sm` breakpoint the rail becomes a fixed bottom bar instead of a
 * side rail. Both the rail/bottom-bar and the app bar below sit at z-40 —
 * above Sheet.tsx's own backdrop (z-30), which dims the whole viewport
 * (including this chrome) when a sheet is open but must never block a tap on
 * it: the sidebar stays usable while settings is open, and the lock action
 * stays reachable mid-booking, by real browser hit-testing rather than
 * pointer-events tricks, since this chrome is genuinely always interactive.
 * Both still sit below LockScreen's z-50, which must always win regardless
 * of width.
 */
// The brand tile shared by the rail (sm+) and the app bar's own mobile-only
// brand block (below `sm`, where the rail becomes a bottom bar with no room
// for it) — `.brand .logo` reproduced once rather than duplicated inline.
function BrandLogo() {
  return (
    <div className="flex h-8 w-8 flex-none items-center justify-center rounded-control bg-[linear-gradient(135deg,var(--color-green-2)_0%,var(--color-green)_100%)] text-sm font-bold text-on-ink shadow-logo">
      C
    </div>
  );
}

/**
 * The dark app bar above every screen (prototype's `.appbar`, `.brand`,
 * `.who`, `.date`, `.app-btn`). Owns its own chrome end to end — the acting
 * member's name/avatar, the lock action and the date are all resolved here,
 * independent of whatever screen is mounted; `title` is the one thing a
 * screen supplies (DayScreen.tsx's own subtitle, e.g. "يوم العيادة").
 *
 * Below `sm` (the bottom-bar breakpoint, where the rail carries no brand of
 * its own) the leading slot is the brand block; from `sm` up the rail already
 * shows the brand, so the bar's own leading slot is the title, rendered as a
 * real `<h1>` for accessibility either way — visually hidden on mobile
 * (sr-only) rather than removed, so exactly one page heading always exists.
 *
 * `today` is screen-supplied too, the same as `title` — this bar never calls
 * todayInCairo() itself, so its date block can never disagree with whatever
 * day the screen below it is actually showing (a dev-only affordance can pin
 * that away from the real current day).
 */
function AppBar({ title, today, whoName, supportAdminName }: { title: ReactNode; today: ClinicDay; whoName?: string; supportAdminName?: string }) {
  const actingName = useActingStaffName();
  const { dateLine, weekdayLine } = formatAppBarDate(today);
  const shownName = identityChipName(isSupportMode(), whoName, actingName, supportAdminName);

  return (
    <header className="sticky top-0 z-40 flex flex-wrap items-center gap-3.5 bg-[linear-gradient(135deg,var(--color-ink)_0%,var(--color-ink-2)_100%)] px-5 py-[11px] text-on-dark shadow-m print:hidden">
      <div className="me-auto flex items-center gap-2.5">
        <div className="flex items-center gap-2.5 sm:hidden">
          <BrandLogo />
          <div>
            <p className="text-base font-semibold leading-[1.15] tracking-[-0.01em] text-on-dark">
              {appBarStrings.brandName}
            </p>
            <p className="text-[10px] tracking-[0.06em] text-on-dark-dim">{title}</p>
          </div>
        </div>
        <h1 className="sr-only text-sm font-semibold tracking-[-0.005em] text-on-dark sm:not-sr-only">{title}</h1>
      </div>

      <SyncStatusChip />

      {shownName && (
        <div className="flex items-center gap-2 rounded-control border border-glass/[0.14] bg-glass/[0.06] px-3 py-[5px] text-xs text-on-dark">
          {!isSupportMode() && <span className="flex h-[22px] w-[22px] flex-none items-center justify-center rounded-full bg-[linear-gradient(135deg,var(--color-copper)_0%,var(--color-copper-2)_100%)] text-[11px] font-bold text-on-copper">
            {shownName.charAt(0)}
          </span>}
          <span>{shownName}</span>
        </div>
      )}

      <AppearanceToggle />

      {!isSupportMode() && <Button variant="onDark" size="sm" onClick={() => clearActiveSession()}>
        {authStrings.lockButtonLabel}
      </Button>}

      <div className="flex flex-col gap-px border-s border-glass/[0.13] ps-3 text-end">
        <span className="text-[12.5px] font-semibold tracking-[-0.01em] text-on-dark tabular-nums">{dateLine}</span>
        <span className="text-[10px] tracking-[0.04em] text-on-dark-dim">{weekdayLine}</span>
      </div>
    </header>
  );
}

export default function AppShell({
  role,
  hasPractitioner,
  hasActivePractitioner,
  activeItem,
  onSelect,
  title,
  today,
  whoName,
  supportAdminName,
  children,
}: AppShellProps) {
  const items = navItemsFor(role, hasPractitioner, useIdentityAccess(), hasActivePractitioner)
    .filter((item) => !isSupportMode() || item.key !== "dashboard");
  const activeNavItem = useRef<HTMLButtonElement>(null);
  const nav = useRef<HTMLElement>(null);
  const navEdges = useScrollEdges(nav, items.map((item) => item.key).join());
  useLayoutEffect(() => {
    if (window.matchMedia("(max-width: 639px)").matches) {
      // Centred, so the current item never sits under an edge's fade.
      activeNavItem.current?.scrollIntoView({ block: "nearest", inline: "center" });
    }
  }, [activeItem]);

  return (
    <div className="flex min-h-screen flex-col-reverse sm:flex-row">
      {/* Below `sm` this box is the fixed bottom bar, holding the scrolling
          nav and the fades that show more items past an edge; from `sm` up
          it steps aside (display: contents) and the nav is the side rail.
          The nav and the fades each hide in print themselves. The fade
          colours follow the nav's 135deg gradient in this right-to-left
          layout: ink-2 at the start (right), ink at the end (left). */}
      <div className="fixed inset-x-0 bottom-0 z-40 sm:contents">
        <nav
          ref={nav}
          aria-label={sidebarStrings.navAriaLabel}
          data-scroll-x
          className="flex items-stretch gap-1 overflow-x-auto border-t-2 border-copper bg-[linear-gradient(135deg,var(--color-ink)_0%,var(--color-ink-2)_100%)] px-2 py-1.5 shadow-m print:hidden sm:sticky sm:top-0 sm:z-40 sm:h-screen sm:w-56 sm:flex-col sm:overflow-y-auto sm:items-stretch sm:gap-1 sm:border-e-2 sm:border-t-0 sm:p-3"
        >
          <div className="hidden items-center gap-[10px] px-1 pb-4 sm:flex">
            <BrandLogo />
            <p className="text-base font-semibold leading-[1.15] tracking-[-0.01em] text-on-dark">
              {appBarStrings.brandName}
            </p>
          </div>

          {items.map((item) => {
            const isActive = item.key === activeItem;
            return (
              <button
                key={item.key}
                ref={isActive ? activeNavItem : undefined}
                data-support-nav
                type="button"
                onClick={() => onSelect(item.key)}
                aria-current={isActive ? "page" : undefined}
                className={`${ITEM_BASE} ${isActive ? ITEM_ACTIVE : ITEM_INACTIVE}`}
              >
                <SidebarIcon path={ICON_PATHS[item.key]} />
                <span>{item.label}</span>
              </button>
            );
          })}
        </nav>
        <ScrollEdgeFade edges={navEdges} startColor="to-ink-2" endColor="to-ink" className="top-0.5 bottom-0 sm:hidden" />
      </div>
      <div className="min-w-0 flex-1 pb-16 sm:pb-0">
        <AppBar title={title} today={today} whoName={whoName} supportAdminName={supportAdminName} />
        {children}
      </div>
    </div>
  );
}
