import { ensureContractReferenceData } from "./db/contractReferenceData";
import { useCallback, useEffect, useState, useSyncExternalStore, lazy, Suspense } from "react";
import LockScreen from "./auth/LockScreen";
import InitialOwnerPin from "./auth/InitialOwnerPin";
import { OwnerSetup, OwnerSetupElsewhere } from "./auth/OwnerSetup";
import OrganizationSuspensionNotice from "./components/OrganizationSuspensionNotice";
import CodeNoticeBanner from "./components/CodeNoticeBanner";
import SupportSessionBanner from "./components/SupportSessionBanner";
import { setCodeNoticeDevice } from "./sync/codeNotices";
import { supportDeviceText } from "./sync/supportSessions";
import { EnforcedMemberNotice, RolloutWarning } from "./auth/EnforcementNotice";
import { exchangeSupportCode, resumeSupportAccess, wipeSupportAccess } from "./auth/supportAccess";
import { watchSupportExpiry } from "./auth/supportExpiry";
import { isSupportMode, observeSupport401, supportEntryCode } from "./auth/supportMode";
import { hasPermission, IdentityAccessContext } from "./auth/permissions";
import RegistrationScreen from "./auth/RegistrationScreen";
import {
  clearActiveSession,
  getActiveMembershipId,
  getLastActiveMembershipId,
  setActiveMembershipId,
  subscribeSession,
} from "./auth/session";
import { useActingMembership, useGuardedActingMembership } from "./auth/useActingMembership";
import { useIdleLock } from "./auth/useIdleLock";
import AppShell from "./components/AppShell";
import { restoreAppearance } from "./components/appearance";
import InstallBanner from "./components/InstallBanner";
import { db } from "./db/database";
import { useLiveQuery } from "./db/useLiveQuery";
import { deviceReadiness, ensureDeviceRegistration } from "./db/deviceRegistration";
import { isDeviceRegistered } from "./db/registration";
import { isDemoModeRequested } from "./domain/appMode";
import { Role } from "./domain/role";
import { type ClinicDay } from "./domain/time";
import { useClinicDay } from "./components/useClinicDay";
import DayScreen from "./screens/day/DayScreen";
import DoctorDayScreen from "./screens/doctor/DoctorDayScreen";
import { doctorDayStrings } from "./screens/doctor/strings";
import { dayScreenStrings } from "./screens/day/strings";
import MessagesScreen from "./screens/messages/MessagesScreen";
import { messagesStrings } from "./screens/messages/strings";
import PatientsScreen from "./screens/patient/PatientsScreen";
// Phases 2 and 4's pages load as chunks of their own (precached like every script, so offline as before).
const FollowUpsScreen = lazy(() => import("./screens/followUps/FollowUpsScreen"));
import type { FollowUpsTab } from "./screens/followUps/followUpsModel";
import MorningSummary from "./screens/doctor/MorningSummary";
import { owedReportRange } from "./screens/doctor/morningSummaryModel";
import { followUpsStrings } from "./screens/followUps/strings";
import ReportsScreen, { type ReportsStart } from "./screens/reports/ReportsScreen";
import DashboardScreen from "./screens/reports/DashboardScreen";
import { canSeeReports } from "./screens/reports/reportsModel";
import { reportsStrings } from "./screens/reports/strings";
import { patientProfileStrings } from "./screens/patient/strings";
import { withDoctorPrefix } from "./screens/day/doctorName";
import CurrentVisitScreen from "./screens/visit/CurrentVisitScreen";
import { visitWorkspaceStrings } from "./screens/visit/strings";
import { SYNC_AUTH_ERROR_EVENT_NAME, startSyncEngine, type SyncEngineHandle } from "./sync/engine";
import { FakeTransport } from "./sync/fakeTransport";
import { selectSyncTransport } from "./sync/httpTransport";
import { startAttachmentUploads } from "./sync/attachmentUploader";

// Idle auto-lock window — 10 minutes, decided by the owner in
// docs/auth-plan.md (Layer 3): long enough to survive a reschedule phone call,
// short enough that an abandoned tablet re-locks.
const IDLE_TIMEOUT_MS = 10 * 60 * 1000;

/** Registration screen aside, before deciding what to render. See its own effect below for how each is reached. */
type BootStatus = "checking" | "needs_registration" | "ready";
let supportBootPromise: Promise<void> | null = null;

export default function App() {
  // "checking" only ever lasts one IndexedDB read (near-instant, no
  // network) — demo mode (?seedDay=1 / ?demo=1) skips the check entirely
  // and is always "ready", exactly as this app has always booted, so
  // dev/e2e behaviour is unchanged. Outside demo mode, a plain "/" with
  // no device row holding a real token is a genuinely fresh device —
  // install day — and shows RegistrationScreen instead of ever silently
  // seeding demo data (docs/auth-plan.md's registration credential
  // resolution; db/seed.ts's own emptiness guard is what makes this safe
  // either way: it never runs once real org data already exists).
  const [bootStatus, setBootStatus] = useState<BootStatus>(() => (!isSupportMode() && isDemoModeRequested() ? "ready" : "checking"));
  const [authErrorDetected, setAuthErrorDetected] = useState(false);
  const [supportError, setSupportError] = useState<string | null>(null);

  // The device's stored appearance (db/preferences.ts) over the
  // pre-paint mirror (public/appearance.js) of it — the two differ only if site storage was
  // partly cleared, and then the stored choice wins.
  useEffect(() => {
    void restoreAppearance();
  }, []);

  useEffect(() => {
    if (bootStatus !== "checking") {
      return;
    }
    let cancelled = false;
    if (isSupportMode()) {
      supportBootPromise ??= (async () => {
        if (supportEntryCode !== null) await exchangeSupportCode(supportEntryCode);
        else if (!await resumeSupportAccess()) throw new Error("support_expired");
      })();
      void (async () => {
        try {
          await supportBootPromise;
          if (!cancelled) { observeSupport401(); setBootStatus("ready"); }
        } catch {
          await wipeSupportAccess();
          if (!cancelled) {
            setSupportError(supportEntryCode === null ? "انتهى وصول الدعم" : "الكود ده مش شغال أو خلص، اطلب كود جديد");
            setBootStatus("needs_registration");
          }
        }
      })();
      return () => { cancelled = true; };
    }
    void isDeviceRegistered(db).then((registered) => {
      if (!cancelled) {
        setBootStatus(registered ? "ready" : "needs_registration");
      }
    });
    return () => {
      cancelled = true;
    };
  }, [bootStatus]);

  // Started once boot is resolved, app-wide: every tab on this device
  // shares one FakeTransport database name (see fakeTransport.ts's own
  // default), which is what lets two tabs converge on one coherent view
  // of "the server". The real transport is selected by whether this
  // device's own row holds a real token (selectSyncTransport,
  // sync/httpTransport.ts) — present only after real registration; demo
  // mode's device row never has one, so it always resolves to Fake.
  //
  // No cycle runs until the day screen's load has primed the device id
  // (deviceReadiness); the first one runs the moment it has, so the first
  // pull after a load never waits for the timer.
  //
  // A 401 from the real transport is never silently swallowed: engine.ts
  // dispatches SYNC_AUTH_ERROR_EVENT_NAME instead of throwing into a bare
  // console.error, and this listens for it app-wide for as long as the
  // engine runs. It never wipes anything on its own — only surfaces the
  // banner below, which requires an explicit, successful re-registration
  // before it goes away.
  useEffect(() => {
    if (bootStatus !== "ready") {
      return;
    }
    let handle: SyncEngineHandle | null = null;
    let unsubscribeUnlock: (() => void) | undefined;
    let stopUploads: (() => void) | undefined;
    let cancelled = false;

    function onAuthError() {
      if (isSupportMode()) {
        void wipeSupportAccess().then(() => { setSupportError("انتهى وصول الدعم"); setBootStatus("needs_registration"); });
      } else setAuthErrorDetected(true);
    }
    window.addEventListener(SYNC_AUTH_ERROR_EVENT_NAME, onAuthError);

    // The contract's reference rows first (db/contractReferenceData.ts):
    // a registered device never receives them by sync.
    void ensureContractReferenceData(db)
      .then(() => db.device.toArray())
      .then((rows) => {
        if (cancelled) {
          return;
        }
        const device = rows.find((row) => row.token !== null);
        const transport = selectSyncTransport(device?.token ?? null, new FakeTransport(), device
          ? async () => (await db.device_keys.get(device.id))?.private_key
          : undefined);
        handle = startSyncEngine(db, transport, undefined, deviceReadiness);
        // Attachments' bytes follow their accepted rows (sync/attachmentUploader.ts); a support device adds none.
        if (!isSupportMode()) stopUploads = startAttachmentUploads(db);
        unsubscribeUnlock = subscribeSession(() => {
          if (getActiveMembershipId()) handle?.triggerSync();
        });
      });

    return () => {
      cancelled = true;
      window.removeEventListener(SYNC_AUTH_ERROR_EVENT_NAME, onAuthError);
      unsubscribeUnlock?.();
      stopUploads?.();
      handle?.stop();
    };
  }, [bootStatus]);

  const activeMembershipId = useSyncExternalStore(subscribeSession, getActiveMembershipId);
  const isLocked = !isSupportMode() && activeMembershipId === null;

  // The session module remembers the last person in, so a re-lock offers their
  // PIN pad directly ("دخول <name>") while a fresh launch still shows the picker
  // ("دخول العيادة"). Read here (not tracked in an effect) so it stays in sync
  // with the session it changes alongside.
  const lastMembershipId = getLastActiveMembershipId() ?? undefined;

  useIdleLock(!isSupportMode() && !isLocked, IDLE_TIMEOUT_MS, clearActiveSession);

  useEffect(() => {
    if (bootStatus !== "ready" || !isSupportMode()) return;
    return watchSupportExpiry(async () => (await db.device.toArray()).find((row) => row.support)?.support?.expires_at ?? null,
      () => { void wipeSupportAccess().then(() => { setSupportError("انتهى وصول الدعم"); setBootStatus("needs_registration"); }); });
  }, [bootStatus]);

  // Settings lives one level up from DayScreen now: AppShell's rail is what
  // opens it (its "الإعدادات" item, shown only to an owner per
  // navItemsFor), and the rail needs to know whether it's the currently
  // active item to apply aria-current and the active look — both read this
  // same flag, so it can't stay DayScreen's own local state.
  //
  // The audit log ("السجل") is lifted here for the same reason, so the rail
  // can open it and show it as active. At most one of the two is open:
  // picking one rail item closes the other's sheet, as picking "اليوم"
  // closes both.
  const [openSection, setOpenSection] = useState<"audit" | "settings" | null>(null);
  const isSettingsOpen = openSection === "settings";
  const isAuditOpen = openSection === "audit";
  const actingMembership = useActingMembership();

  // The doctor's day (rail item "شاشة الطبيب") and the current visit
  // ("الزيارة الحالية") each replace the day screen's grid while selected.
  // Both belong to the acting membership's own practitioner, so they need
  // that membership — but useActingMembership is undefined while locked,
  // and these screens must stay mounted under the lock overlay (as the day
  // screen does) so half-typed text survives an idle lock. So they read the
  // guarded membership (useGuardedActingMembership), which keeps standing in
  // for the last unlocked member until anyone else's session starts; a
  // membership with no practitioner_id never sees either screen, not even
  // for one render, and falls back to the day.
  //
  // The messages page ("الرسائل") replaces the grid the same way, for every
  // role, on the same guarded membership — an owner's half-edited template
  // survives an idle lock too. The patients page ("المرضى") — search and
  // the patient profile — does the same, for every role.
  type ViewKey = "dashboard" | "day" | "patients" | "followups" | "doctor" | "visit" | "messages" | "reports";
  const [selectedView, setSelectedView] = useState<ViewKey>("day");
  // Where the morning summary's lines open the follow-ups page and the
  // reports; cleared whenever a view is picked from the navigation.
  const [followUpsTab, setFollowUpsTab] = useState<FollowUpsTab | undefined>(undefined);
  const [reportsStart, setReportsStart] = useState<ReportsStart | undefined>(undefined);
  const viewingMembership = useGuardedActingMembership();
  const currentView: ViewKey = selectedView;
  const identityState = useLiveQuery(async () => {
    if (bootStatus !== "ready" || supportError) return undefined;
    const device = (await db.device.toArray()).find((row) => row.token);
    const owner = device?.membership_id && device.series === 1 && !device.support
      ? await db.memberships.get(device.membership_id) : undefined;
    // An enforced clinic's owner chooses a PIN with their account (OwnerSetup), never here.
    const initialOwnerPin = !device?.identity_enforced_at && owner?.role === "owner" && owner.pin_hash === null && owner.pin_salt === null
      ? owner : undefined;
    const deviceOwner = device?.identity_enforced_at && device.owner_setup && device.membership_id
      ? await db.memberships.get(device.membership_id) : undefined;
    const ownerSetup = deviceOwner?.role === "owner" && deviceOwner.username == null ? device?.owner_setup : undefined;
    return { device, initialOwnerPin, ownerSetup };
  }, [bootStatus, supportError]);
  // Kept while this device is inside the owner's flow (the confirmation, a
  // recovery under way), after the account already exists locally.
  const [ownerFlowHeld, setOwnerFlowHeld] = useState<"this_device" | "first_device">();
  // The day screen is what normally readies the device for sync; behind an
  // owner screen it is not mounted, and a waiting device must still pull to
  // learn that the owner's account exists.
  const ownerSetupPending = identityState?.ownerSetup;
  useEffect(() => {
    if (ownerSetupPending) void ensureDeviceRegistration(db);
  }, [ownerSetupPending]);
  const identityDevice = identityState?.device;
  useEffect(() => { setCodeNoticeDevice(identityDevice?.id ?? null); }, [identityDevice?.id]);
  const enforced = Boolean(identityDevice?.identity_enforced_at);
  const access = { enforced, member: viewingMembership };
  const clinical = hasPermission(access, "clinical.view", true);
  const doctorPractitionerId = viewingMembership?.practitioner_id ?? null;
  const linkedDoctor = useLiveQuery(
    async () => doctorPractitionerId ? await db.practitioners.get(doctorPractitionerId) : undefined,
    [doctorPractitionerId],
  );
  // Keep the membership link and its historical reports, but hide the live
  // doctor workspace as soon as the linked practitioner is stopped.
  const activeDoctorPractitionerId = linkedDoctor?.is_active ? doctorPractitionerId : null;
  const isDoctorViewShown = currentView === "doctor" && activeDoctorPractitionerId !== null;
  const isVisitViewShown = currentView === "visit" && activeDoctorPractitionerId !== null && clinical;
  const isMessagesViewShown = currentView === "messages" && viewingMembership !== undefined && hasPermission(access, "messages.send", true);
  const isPatientsViewShown = currentView === "patients" && viewingMembership !== undefined;
  // The follow-ups page ("المتابعات", screen 20): every role, like the patients page.
  const isFollowUpsViewShown = currentView === "followups" && viewingMembership !== undefined;
  // The reports page ("التقارير"): the owner, or a membership tied to a doctor (canSeeReports).
  const isReportsViewShown = currentView === "reports" && viewingMembership !== undefined && hasPermission(access, "reports.view", canSeeReports(viewingMembership));
  const isDashboardViewShown = currentView === "dashboard" && viewingMembership?.role === Role.Owner && !isSupportMode();
  const [doctorPractitionerName, setDoctorPractitionerName] = useState<string | undefined>(undefined);
  const handlePractitionerName = useCallback((name: string) => setDoctorPractitionerName(name), []);
  // Reported up by DayScreen (its own subtitle, e.g. "يوم العيادة" or the
  // queue-mode variant) — the one piece of the app bar a screen supplies;
  // see AppShell.tsx's own doc comment.
  const [dayScreenTitle, setDayScreenTitle] = useState<string>(dayScreenStrings.appBarTitle);
  // Reported up the same way: the day actually on screen, which the day
  // screen alone knows how to resolve (it can be pinned away from the real
  // current day by the dev-only ?seedDay=1 affordance) — AppShell no longer
  // computes its own, so its date block never disagrees with the grid below it.
  // The clinic day, rolling at 06:00 even when the day screen is not open;
  // the day screen reports its own (a dev-only affordance can pin it).
  const liveToday = useClinicDay();
  const [reportedToday, setReportedToday] = useState<{ live: ClinicDay; day: ClinicDay } | null>(null);
  const dayScreenToday = reportedToday?.live === liveToday ? reportedToday.day : liveToday;
  const setDayScreenToday = useCallback((day: ClinicDay) => setReportedToday({ live: liveToday, day }), [liveToday]);
  const openFollowUps = useCallback((tab: FollowUpsTab) => {
    setFollowUpsTab(tab);
    setSelectedView("followups");
  }, []);
  const openOwedInvoices = useCallback(() => {
    setReportsStart({ report: "unpaid_invoices", ...owedReportRange(dayScreenToday) });
    setSelectedView("reports");
  }, [dayScreenToday]);

  if (bootStatus !== "ready") {
    if (supportError) return <main className="flex min-h-screen items-center justify-center bg-paper p-5" dir="rtl"><div className="w-full max-w-md rounded-card border border-rule bg-card p-6 text-center"><h1 className="text-lg font-semibold">كلينترا</h1><p role="alert" className="mt-4 text-sm text-danger">{supportError}</p></div></main>;
    // "checking" renders nothing rather than a spinner: it resolves from
    // one local IndexedDB read, sub-frame in practice, and there is
    // nothing yet to show a spinner over.
    return bootStatus === "needs_registration" ? (
      <RegistrationScreen onRegistered={() => setBootStatus("ready")} />
    ) : null;
  }

  // The demo day screen seeds the tokenless clinic on first render.
  if (!identityState && !isDemoModeRequested()) return null;
  const ownerSetup = identityState?.ownerSetup ?? ownerFlowHeld;
  if (ownerSetup && identityDevice) {
    const hold = (held: boolean) => setOwnerFlowHeld(held ? ownerSetup : undefined);
    const done = (membershipId?: string) => {
      setOwnerFlowHeld(undefined);
      if (membershipId) setActiveMembershipId(membershipId);
    };
    return ownerSetup === "this_device"
      ? <OwnerSetup device={identityDevice} hold={hold} onDone={done} />
      : <OwnerSetupElsewhere device={identityDevice} hold={hold} onDone={done} />;
  }
  if (identityState?.initialOwnerPin && identityDevice) {
    return <InitialOwnerPin device={identityDevice} owner={identityState.initialOwnerPin} />;
  }

  // The day screen stays mounted while locked so an open sheet with typed
  // values is preserved and restored on unlock; the overlay covers it fully.
  return (
    <IdentityAccessContext.Provider value={access}>
      <InstallBanner />
      {authErrorDetected && (
        // z-47: above the app bar/rail (z-40, see AppShell.tsx's own doc
        // comment) and above an open sheet's panel (z-45, see Sheet.tsx), so
        // no sheet can cover this warning or its re-activation action — still
        // below LockScreen's z-50.
        <div className="fixed inset-x-0 top-0 z-47 bg-danger px-4 py-2 text-center text-sm text-paper">
          الجهاز محتاج إعادة تفعيل — الاتصال بالخادم مرفوض
          <button
            type="button"
            className="mr-3 underline"
            onClick={() => {
              setAuthErrorDetected(false);
              setBootStatus("needs_registration");
            }}
          >
            إعادة التفعيل
          </button>
        </div>
      )}
      <AppShell
        role={actingMembership?.role ?? Role.Assistant}
        hasPractitioner={Boolean(actingMembership && doctorPractitionerId)}
        hasActivePractitioner={Boolean(actingMembership && activeDoctorPractitionerId)}
        activeItem={
          isDashboardViewShown
            ? "dashboard"
            : isDoctorViewShown
            ? "doctor"
            : isVisitViewShown
              ? "visit"
              : isMessagesViewShown
                ? "messages"
                : isPatientsViewShown
                  ? "patients"
                  : isFollowUpsViewShown
                    ? "followups"
                  : isReportsViewShown
                    ? "reports"
                    : (openSection ?? "day")
        }
        onSelect={(key) => {
          // The audit and settings sheets open over the day screen, so
          // picking either (or "اليوم") leaves the doctor's day, the visit,
          // the messages page and the patients page.
          setSelectedView(
            key === "dashboard" || key === "doctor" || key === "visit" || key === "messages" || key === "patients"
              || key === "followups" || key === "reports" ? key : "day",
          );
          setFollowUpsTab(undefined);
          setReportsStart(undefined);
          setOpenSection(key === "audit" || key === "settings" ? key : null);
        }}
        title={
          isDashboardViewShown
            ? "لوحة المعلومات"
            : isDoctorViewShown
            ? doctorDayStrings.appBarTitle
            : isVisitViewShown
              ? visitWorkspaceStrings.currentVisitTitle
              : isMessagesViewShown
                ? messagesStrings.appBarTitle
                : isPatientsViewShown
                  ? patientProfileStrings.appBarTitle
                  : isFollowUpsViewShown
                    ? followUpsStrings.appBarTitle
                  : isReportsViewShown
                    ? reportsStrings.appBarTitle
                    : dayScreenTitle
        }
        today={dayScreenToday}
        whoName={isDoctorViewShown && doctorPractitionerName ? withDoctorPrefix(doctorPractitionerName) : undefined}
        supportAdminName={identityDevice?.support?.admin_name}
      >
        <OrganizationSuspensionNotice inContentFlow />
        <CodeNoticeBanner inContentFlow />
        {isSupportMode() && identityDevice?.support && <div role="status" data-support-device className="mb-3 shrink-0 rounded-card border border-copper-line bg-copper-wash px-4 py-3 text-sm text-copper-ink sm:mx-auto sm:w-[calc(100%_-_40px)] sm:max-w-[calc(var(--container-page)_-_40px)] sm:rounded-panel">{supportDeviceText(identityDevice.support.expires_at)}</div>}
        <SupportSessionBanner />
        <RolloutWarning device={identityDevice} member={viewingMembership} />
        <EnforcedMemberNotice device={identityDevice} member={viewingMembership} />
        {/* The day screen stays mounted (hidden) under the doctor's day and
            the current visit: it owns the seed/boot load, the day actually
            on screen (onTodayChange, which both read) and any sheet left
            open, none of which should restart on switching views. */}
        <div className={isDashboardViewShown || isDoctorViewShown || isVisitViewShown || isMessagesViewShown || isPatientsViewShown || isFollowUpsViewShown || isReportsViewShown ? "hidden" : undefined}>
          <DayScreen
            isSettingsOpen={isSettingsOpen}
            onCloseSettings={() => setOpenSection(null)}
            isAuditOpen={isAuditOpen}
            onCloseAudit={() => setOpenSection(null)}
            onTitleChange={setDayScreenTitle}
            onTodayChange={setDayScreenToday}
          />
        </div>
        {isDoctorViewShown && activeDoctorPractitionerId && (
          <DoctorDayScreen
            practitionerId={activeDoctorPractitionerId}
            today={dayScreenToday}
            onPractitionerName={handlePractitionerName}
            onOpenFollowUps={openFollowUps}
            onOpenOwedInvoices={openOwedInvoices}
          />
        )}
        {isVisitViewShown && activeDoctorPractitionerId && (
          <CurrentVisitScreen
            practitionerId={activeDoctorPractitionerId}
            today={dayScreenToday}
            onOpenDoctorDay={() => setSelectedView("doctor")}
          />
        )}
        {isMessagesViewShown && <MessagesScreen membership={viewingMembership} today={liveToday} />}
        {isPatientsViewShown && <PatientsScreen />}
        {isFollowUpsViewShown && (
          <Suspense fallback={null}>
            <FollowUpsScreen membership={viewingMembership} today={liveToday} initialTab={followUpsTab} />
          </Suspense>
        )}
        {isReportsViewShown && <ReportsScreen membership={viewingMembership} start={reportsStart} />}
        {isDashboardViewShown && (
          <DashboardScreen
            orgId={viewingMembership.org_id}
            today={dayScreenToday}
            top={
              // An owner with no doctor's screen (no practitioner, or a stopped one) gets the morning
              // summary above the dashboard (screen 22).
              activeDoctorPractitionerId === null ? (
                <MorningSummary
                  membership={viewingMembership}
                  practitionerId={null}
                  locationId={null}
                  today={dayScreenToday}
                  onOpenFollowUps={openFollowUps}
                  onOpenOwedInvoices={openOwedInvoices}
                />
              ) : null
            }
          />
        )}
      </AppShell>
      {isLocked && <LockScreen defaultMembershipId={lastMembershipId} />}
    </IdentityAccessContext.Provider>
  );
}
