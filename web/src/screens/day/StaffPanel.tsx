import { useEffect, useState } from "react";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import Field, { TextInput } from "../../components/ui/Field";
import Switch from "../../components/ui/Switch";
import ToggleChip from "../../components/ui/ToggleChip";
import ToggleGroup from "../../components/ui/ToggleGroup";
import { db } from "../../db/database";
import { addStaffMember, updateMembership, type AddStaffResult } from "../../db/staffSettings";
import type { Location, Membership, Practitioner, User } from "../../db/types";
import { useLiveQuery } from "../../db/useLiveQuery";
import { Role } from "../../domain/role";
import { useIdentityAccess } from "../../auth/permissions";
import { requestStaffIdentity } from "../../auth/identityClient";
import { useDeviceAccount, type RolloutStatus } from "../../auth/rollout";
import { useGuardedActingMembership } from "../../auth/useActingMembership";
import StaffIdentityActions from "./StaffIdentityActions";
import { staffName } from "../../domain/staffName";
import { resolveStaffServer } from "../../sync/staffServer";
import { useOnlineStatus } from "../../sync/useOnlineStatus";
import { LocationScope, PractitionerScope } from "../../domain/scope";
import { ROLE_LABELS } from "./actorLabel";
import { withDoctorPrefix } from "./doctorName";
import { SetBody, SetList, SetRow, SettingsFooter } from "./SettingsLayout";
import { hasPinSet, isLastActiveOwner } from "./staffRows";
import { dayScreenStrings } from "./strings";
import { linkMemberPractitioner } from "../../db/memberPractitioner";

const ROLE_OPTIONS: readonly { value: Role; label: string }[] = [Role.Owner, Role.Assistant, Role.Manager].map((role) => ({
  value: role,
  label: ROLE_LABELS[role],
}));

const LOCATION_SCOPE_OPTIONS: readonly { value: LocationScope; label: string }[] = [
  { value: LocationScope.All, label: dayScreenStrings.scopeAll },
  { value: LocationScope.Listed, label: dayScreenStrings.scopeListed },
];

const PRACTITIONER_SCOPE_OPTIONS: readonly { value: PractitionerScope; label: string }[] = [
  { value: PractitionerScope.All, label: dayScreenStrings.scopeAll },
  { value: PractitionerScope.Listed, label: dayScreenStrings.scopeListed },
  { value: PractitionerScope.Self, label: dayScreenStrings.scopeSelf },
];

const LAST_OWNER_NOTE_ID = "staff-last-owner-note";

interface PanelData {
  memberships: Membership[];
  usersById: Map<string, User>;
  locations: Location[];
  practitioners: Practitioner[];
}

const EMPTY: PanelData = { memberships: [], usersById: new Map(), locations: [], practitioners: [] };

/** A small `.field label`-styled heading over a group of chips (not a form control, so not Field). */
function GroupHeading({ children }: { children: string }) {
  return <p className="text-[11px] font-bold tracking-[0.02em] text-muted">{children}</p>;
}

/**
 * Panel C, prototype #s14 (`.set-row.staff`, `.staff-name`, `.role`, the
 * dashed copper note box, `.runrow`): the org's staff. Each row shows the
 * member's PIN status as a badge — never any digit of the PIN (settled
 * deviation) — and whether they are active, as a badge too. The active
 * switch itself lives in the row's edit form and applies on Save, never on
 * tap: deactivating a member locks them out and has no undo. The last
 * active owner's switch is disabled there, and the note under the list says
 * why: the same rule db/staffSettings.ts's updateMembership enforces
 * ("last_owner"). The edit form's name renames the member for this
 * organization (memberships.display_name); every name shown is
 * domain/staffName.ts's.
 */
export default function StaffPanel({ orgId }: { orgId: string }) {
  const access = useIdentityAccess();
  const caller = useGuardedActingMembership();
  const account = useDeviceAccount(caller?.role === Role.Owner && !access.enforced ? caller.id : undefined);
  const credentialId = account?.credential?.id;
  const [preparation, setPreparation] = useState<{ credentialId: string; named: ReadonlySet<string> }>();
  useEffect(() => {
    if (!credentialId || !caller?.id) return;
    let ignore = false;
    requestStaffIdentity<RolloutStatus>(db, caller.id, "GET", "/auth/rollout").then(
      (status) => {
        if (!ignore) setPreparation({ credentialId, named: new Set(status.members.filter((member) => member.has_username).map((member) => member.id)) });
      },
      () => {},
    );
    return () => { ignore = true; };
  }, [credentialId, caller?.id]);
  const data =
    useLiveQuery<PanelData>(async () => {
      const memberships = (await db.memberships.toArray()).filter((m) => m.org_id === orgId);
      const users = await db.users.bulkGet(memberships.map((m) => m.user_id));
      const [locations, practitioners] = await Promise.all([db.locations.toArray(), db.practitioners.toArray()]);
      return {
        memberships,
        usersById: new Map(users.filter((u): u is User => u != null).map((u) => [u.id, u])),
        locations: locations.filter((l) => l.is_active),
        practitioners: practitioners.filter((p) => p.org_id === orgId && p.is_active),
      };
    }, [orgId]) ?? EMPTY;

  const [isAdding, setIsAdding] = useState(false);
  const hasLockedOwner = data.memberships.some((m) => isLastActiveOwner(m, data.memberships));

  return (
    <>
      <SetBody>
        <SetList>
          {data.memberships.map((membership) => (
            <StaffRow
              key={membership.id}
              membership={membership}
              userName={staffName(membership, data.usersById.get(membership.user_id)) ?? ""}
              isLastActiveOwner={isLastActiveOwner(membership, data.memberships)}
              caller={access.enforced ? caller : undefined}
              rolloutOwner={!access.enforced && credentialId && caller?.role === Role.Owner ? caller : undefined}
              hasUsername={Boolean(credentialId && preparation?.credentialId === credentialId && preparation.named.has(membership.id))}
              locations={data.locations}
              practitioners={data.practitioners}
              linkOwner={caller?.role === Role.Owner ? caller : undefined}
            />
          ))}
        </SetList>

        {hasLockedOwner && !access.enforced && (
          <div
            id={LAST_OWNER_NOTE_ID}
            className="mt-3.5 flex items-start gap-2 rounded-card border border-dashed border-copper-line bg-copper-wash px-3.5 py-3 text-xs text-copper-ink"
          >
            <span className="font-bold">{dayScreenStrings.staffNoteLabel}</span>
            <span>{dayScreenStrings.staffLastOwnerNote}</span>
          </div>
        )}

        {isAdding && (
          <NewStaffForm
            orgId={orgId}
            locations={data.locations}
            practitioners={data.practitioners}
            onSaved={() => setIsAdding(false)}
            onCancel={() => setIsAdding(false)}
          />
        )}
      </SetBody>

      <SettingsFooter
        count={
          <>
            {dayScreenStrings.staffMinimumPrefix} <b>{dayScreenStrings.staffMinimumOwner}</b>
          </>
        }
      >
        {/* Hidden while the form is open: its own save and cancel are the actions then. */}
        {!isAdding && (
          <Button variant="primary" onClick={() => setIsAdding(true)}>
            {dayScreenStrings.staffNewAction}
          </Button>
        )}
      </SettingsFooter>
    </>
  );
}

function StaffRow({
  membership,
  userName,
  isLastActiveOwner: isLocked,
  caller,
  rolloutOwner,
  hasUsername,
  locations,
  practitioners,
  linkOwner,
}: {
  membership: Membership;
  userName: string;
  isLastActiveOwner: boolean;
  caller?: Membership;
  rolloutOwner?: Membership;
  hasUsername: boolean;
  locations: Location[];
  practitioners: Practitioner[];
  linkOwner?: Membership;
}) {
  const [editing, setEditing] = useState(false);
  const [name, setName] = useState(userName);
  const [nameError, setNameError] = useState<string | null>(null);
  const [role, setRole] = useState<Role>(membership.role);
  const [isActive, setIsActive] = useState(membership.is_active);
  const [newPin, setNewPin] = useState("");
  const [pinError, setPinError] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [confirmation, setConfirmation] = useState<string | null>(null);
  const [linkEditing, setLinkEditing] = useState(false);
  const [linkedDoctor, setLinkedDoctor] = useState(membership.practitioner_id ?? "");
  const selectedActiveDoctor = practitioners.some((doctor) => doctor.id === linkedDoctor) ? linkedDoctor : "";
  const [linkError, setLinkError] = useState<string | null>(null);
  const [linkSaving, setLinkSaving] = useState(false);
  const isOnline = useOnlineStatus();

  async function saveLink() {
    if (!linkOwner) return;
    setLinkSaving(true);
    try {
      const result = await linkMemberPractitioner(db, await resolveStaffServer(db, membership.org_id),
        membership.id, selectedActiveDoctor || null, isOnline);
      if (!result.ok) {
        setLinkError({ offline: "لازم تكون متصل بالإنترنت لربط الطبيب",
          not_owner: "صاحب العيادة بس يقدر يربط طبيب بموظف",
          not_found: "الطبيب أو الموظف مش موجود في العيادة",
          doctor_taken: "الطبيب ده مرتبط بموظف نشط تاني",
          failed: "الربط ماكملش، حاول تاني" }[result.reason]);
        return;
      }
      setLinkError(null);
      setLinkEditing(false);
    } finally {
      setLinkSaving(false);
    }
  }

  // Demoting or deactivating the last active owner is refused before it is even tried.
  const wouldRemoveLastOwner = isLocked && !(role === Role.Owner && isActive);
  const pinIsSet = hasPinSet(membership);
  const accountEditor = caller ?? (membership.is_active ? rolloutOwner : undefined);

  async function save() {
    if (newPin !== "" && !/^\d{4}$/.test(newPin)) {
      setPinError(dayScreenStrings.staffPinLengthError);
      return;
    }
    const result = await updateMembership(db, membership.id, {
      role,
      isActive,
      // Only a real rename writes display_name: an untouched field keeps a
      // legacy member on the users.full_name fallback.
      displayName: name.trim() !== userName ? name : undefined,
      newPin: newPin === "" ? undefined : newPin,
    });
    if (!result.ok) {
      if (result.reason === "name_required" || result.reason === "name_too_long") {
        setNameError(
          result.reason === "name_required" ? dayScreenStrings.staffNameRequiredError : dayScreenStrings.staffNameTooLongError,
        );
        return;
      }
      setError(result.reason === "last_owner" ? dayScreenStrings.staffLastOwnerError : "");
      return;
    }
    setConfirmation(
      newPin !== "" ? `${dayScreenStrings.staffPinChangedPrefix} ${userName} ${dayScreenStrings.staffPinChangedSuffix}` : null,
    );
    setNewPin("");
    setEditing(false);
  }

  const editor = editing ? (
    <div className="flex flex-col gap-3">
      <Field label={dayScreenStrings.staffNameLabel} id={`staff-${membership.id}-name`} error={nameError ?? undefined}>
        <TextInput
          type="text"
          value={name}
          onChange={(e) => {
            setName(e.target.value);
            setNameError(null);
          }}
        />
      </Field>
      <div className="flex flex-col gap-[5px]">
        <GroupHeading>{dayScreenStrings.staffRoleLabel}</GroupHeading>
        <ToggleGroup variant="filter" label={dayScreenStrings.staffRoleLabel} value={role} onChange={setRole} options={ROLE_OPTIONS} />
      </div>
      <div className="flex items-center gap-2.5">
        <Switch
          checked={isActive}
          disabled={isLocked}
          aria-describedby={isLocked ? LAST_OWNER_NOTE_ID : undefined}
          onCheckedChange={setIsActive}
          label={`${dayScreenStrings.staffActiveLabel} · ${userName}`}
        />
        <GroupHeading>{dayScreenStrings.staffActiveLabel}</GroupHeading>
      </div>
      <Field label={dayScreenStrings.staffNewPinLabel} id={`staff-${membership.id}-pin`} error={pinError ?? undefined}>
        <TextInput
          type="password"
          inputMode="numeric"
          autoComplete="new-password"
          variant="mono"
          value={newPin}
          onChange={(e) => {
            setNewPin(e.target.value);
            setPinError(null);
          }}
        />
      </Field>
      {wouldRemoveLastOwner && <p className="text-[12.5px] text-danger">{dayScreenStrings.staffLastOwnerError}</p>}
      {error && <p className="text-[12.5px] text-danger">{error}</p>}
      <div className="flex gap-2">
        <Button variant="primary" size="sm" className="flex-1" disabled={wouldRemoveLastOwner} onClick={save}>
          {dayScreenStrings.settingsSaveAction}
        </Button>
        <Button variant="secondary" size="sm" onClick={() => setEditing(false)}>
          {dayScreenStrings.settingsCancelAction}
        </Button>
      </div>
    </div>
  ) : confirmation || error ? (
    <p className={`text-[12.5px] ${error ? "text-danger" : "text-eligible"}`}>{error || confirmation}</p>
  ) : undefined;

  const linkEditor = linkOwner && (editing || linkEditing) ? (
    <div className="mt-3 flex flex-col gap-2" data-member-practitioner-editor>
      <label className="text-[11px] font-bold text-muted" htmlFor={`staff-${membership.id}-doctor`}>الطبيب المرتبط</label>
      <select id={`staff-${membership.id}-doctor`} className="in" value={selectedActiveDoctor}
        onChange={(event) => { setLinkedDoctor(event.target.value); setLinkError(null); }}>
        <option value="">بدون طبيب</option>
        {practitioners.map((doctor) => <option key={doctor.id} value={doctor.id}>{doctor.full_name}</option>)}
      </select>
      {!isOnline && <p className="text-[12.5px] text-muted">لازم تكون متصل بالإنترنت لربط الطبيب</p>}
      {linkError && <p role="alert" className="text-[12.5px] text-danger">{linkError}</p>}
      <Button variant="primary" size="sm" disabled={!isOnline || linkSaving} onClick={() => void saveLink()}>حفظ الطبيب المرتبط</Button>
    </div>
  ) : undefined;

  return (
    <SetRow layout="staff" muted={!membership.is_active} editor={
      <>
        {!caller && editor}
        {linkEditor}
        {accountEditor && (
          <StaffIdentityActions key={accountEditor.id} caller={accountEditor} target={membership}
            locations={locations} allowPermissions={Boolean(caller)} hasUsername={hasUsername} />
        )}
      </>
    }>
      <span className="min-w-0 text-[13.5px] font-semibold text-text">
        {/* A membership tied to a practitioner reads as the doctor: "د. أحمد
            المصري" with "المالك · طبيب". */}
        {membership.practitioner_id ? withDoctorPrefix(userName) : userName}
        {/* The space is load-bearing: with none, Chrome joins the name's
            last letter to the role's first across the element boundary. */}{" "}
        <span className="ms-1 text-[11px] font-medium text-muted">
          {membership.practitioner_id && membership.role !== Role.Practitioner
            ? `${ROLE_LABELS[membership.role]} · ${dayScreenStrings.staffPractitionerRoleSuffix}`
            : ROLE_LABELS[membership.role]}
        </span>
      </span>
      {!caller && (pinIsSet ? (
        <Badge appearance="solid" tone="eligible">
          {dayScreenStrings.staffPinSetBadge}
        </Badge>
      ) : (
        <Badge appearance="soft" tone="neutral">
          {dayScreenStrings.staffPinUnsetBadge}
        </Badge>
      ))}
      {membership.is_active ? (
        <Badge appearance="solid" tone="eligible">
          {dayScreenStrings.staffActiveLabel}
        </Badge>
      ) : (
        <Badge appearance="soft" tone="neutral">
          {dayScreenStrings.staffInactiveBadge}
        </Badge>
      )}
      {!caller && !editing && (
        <Button
          variant="outline"
          onClick={() => {
            setName(userName);
            setNameError(null);
            setRole(membership.role);
            setIsActive(membership.is_active);
            setNewPin("");
            setPinError(null);
            setError(null);
            setConfirmation(null);
            setEditing(true);
          }}
        >
          {dayScreenStrings.hoursEditAction}
        </Button>
      )}
      {linkOwner && !editing && !linkEditing && (
        <Button variant="outline" onClick={() => { setLinkedDoctor(membership.practitioner_id ?? ""); setLinkError(null); setLinkEditing(true); }}>
          الطبيب المرتبط
        </Button>
      )}
    </SetRow>
  );
}

type NewStaffField = "name" | "phone" | "practitioners" | "pin" | "form";

const ADD_ERROR: Record<Extract<AddStaffResult, { ok: false }>["reason"], { field: NewStaffField; message: string }> = {
  name_required: { field: "name", message: dayScreenStrings.staffNameRequiredError },
  name_too_long: { field: "name", message: dayScreenStrings.staffNameTooLongError },
  invalid_phone: { field: "phone", message: dayScreenStrings.staffPhoneInvalidError },
  phone_taken: { field: "phone", message: dayScreenStrings.staffPhoneTakenError },
  doctor_taken: { field: "practitioners", message: dayScreenStrings.staffDoctorTakenError },
  practitioner_required: { field: "practitioners", message: dayScreenStrings.staffPractitionerRequiredError },
  offline: { field: "form", message: dayScreenStrings.staffAddNeedsConnection },
  not_allowed: { field: "form", message: dayScreenStrings.staffAddNotAllowedError },
  failed: { field: "form", message: dayScreenStrings.staffAddFailedError },
};

/**
 * Adding staff is online only (db/staffSettings.ts's addStaffMember): while
 * the device is offline the form says so and its save writes nothing.
 */
function NewStaffForm({
  orgId,
  locations,
  practitioners,
  onSaved,
  onCancel,
}: {
  orgId: string;
  locations: Location[];
  practitioners: Practitioner[];
  onSaved: () => void;
  onCancel: () => void;
}) {
  const [fullName, setFullName] = useState("");
  const access = useIdentityAccess();
  const roles = access.enforced && access.member?.role !== Role.Owner ? ROLE_OPTIONS.filter((option) => option.value !== Role.Owner) : ROLE_OPTIONS;
  const [phone, setPhone] = useState("");
  const [role, setRole] = useState<Role>(Role.Assistant);
  const [locationScope, setLocationScope] = useState<LocationScope>(LocationScope.All);
  const [practitionerScope, setPractitionerScope] = useState<PractitionerScope>(PractitionerScope.All);
  const [listedLocationIds, setListedLocationIds] = useState<string[]>([]);
  const [listedPractitionerIds, setListedPractitionerIds] = useState<string[]>([]);
  const [pin, setPin] = useState("");
  const [error, setError] = useState<{ field: NewStaffField; message: string } | null>(null);
  const [isSaving, setIsSaving] = useState(false);
  const isOnline = useOnlineStatus();

  function toggle(list: string[], id: string): string[] {
    return list.includes(id) ? list.filter((x) => x !== id) : [...list, id];
  }

  function errorFor(field: NewStaffField): string | undefined {
    return error?.field === field ? error.message : undefined;
  }

  async function save() {
    if (fullName.trim() === "") {
      setError({ field: "name", message: dayScreenStrings.staffNameRequiredError });
      return;
    }
    if (!/^\d{4}$/.test(pin)) {
      setError({ field: "pin", message: dayScreenStrings.staffPinLengthError });
      return;
    }
    setIsSaving(true);
    let result: AddStaffResult;
    try {
      result = await addStaffMember(
        db,
        await resolveStaffServer(db, orgId),
        {
          orgId,
          fullName,
          phone,
          role,
          locationScope,
          practitionerScope,
          listedLocationIds,
          listedPractitionerIds,
          pin,
        },
        isOnline,
      );
    } finally {
      setIsSaving(false);
    }
    if (!result.ok) {
      setError(ADD_ERROR[result.reason]);
      return;
    }
    setError(null);
    onSaved();
  }

  // The connection message follows the connection itself: shown while
  // offline, gone once back online even if the last save was refused for it.
  const formError = errorFor("form");
  const formMessage = !isOnline
    ? dayScreenStrings.staffAddNeedsConnection
    : formError === dayScreenStrings.staffAddNeedsConnection
      ? undefined
      : formError;

  return (
    <div data-support-write className="mt-3.5 flex flex-col gap-3 rounded-card border border-green-line bg-card p-3.5">
      <Field label={dayScreenStrings.staffNameLabel} id="staff-new-name" error={errorFor("name")}>
        <TextInput type="text" value={fullName} onChange={(e) => setFullName(e.target.value)} />
      </Field>
      <Field label={dayScreenStrings.staffPhoneLabel} id="staff-new-phone" error={errorFor("phone")}>
        <TextInput type="tel" inputMode="tel" variant="mono" value={phone} onChange={(e) => setPhone(e.target.value)} />
      </Field>

      <div className="flex flex-col gap-[5px]">
        <GroupHeading>{dayScreenStrings.staffRoleLabel}</GroupHeading>
        <ToggleGroup variant="filter" label={dayScreenStrings.staffRoleLabel} value={role} onChange={setRole} options={roles} />
      </div>

      <div className="flex flex-col gap-[5px]">
        <GroupHeading>{dayScreenStrings.staffLocationScopeLabel}</GroupHeading>
        <ToggleGroup
          variant="filter"
          label={dayScreenStrings.staffLocationScopeLabel}
          value={locationScope}
          onChange={setLocationScope}
          options={LOCATION_SCOPE_OPTIONS}
        />
        {locationScope === LocationScope.Listed && (
          // Several locations at once — ToggleGroup is single-choice, so
          // these are independent ToggleChips under one labelled group.
          <div role="group" aria-label={dayScreenStrings.staffLocationScopeLabel} className="mt-1 flex flex-wrap gap-[6px]">
            {locations.map((location) => (
              <ToggleChip
                key={location.id}
                variant="filter"
                pressed={listedLocationIds.includes(location.id)}
                onClick={() => setListedLocationIds((list) => toggle(list, location.id))}
              >
                {location.name}
              </ToggleChip>
            ))}
          </div>
        )}
      </div>

      <div className="flex flex-col gap-[5px]">
        <GroupHeading>{dayScreenStrings.staffPractitionerScopeLabel}</GroupHeading>
        <ToggleGroup
          variant="filter"
          label={dayScreenStrings.staffPractitionerScopeLabel}
          value={practitionerScope}
          onChange={setPractitionerScope}
          options={PRACTITIONER_SCOPE_OPTIONS}
        />
        {(practitionerScope === PractitionerScope.Listed || practitionerScope === PractitionerScope.Self) && (
          <div role="group" aria-label={dayScreenStrings.staffPractitionerScopeLabel} className="mt-1 flex flex-wrap gap-[6px]">
            {practitioners.map((practitioner) => (
              <ToggleChip
                key={practitioner.id}
                variant="filter"
                pressed={listedPractitionerIds.includes(practitioner.id)}
                onClick={() =>
                  setListedPractitionerIds(
                    practitionerScope === PractitionerScope.Self ? [practitioner.id] : toggle(listedPractitionerIds, practitioner.id),
                  )
                }
              >
                {practitioner.full_name}
              </ToggleChip>
            ))}
          </div>
        )}
        {errorFor("practitioners") && <span className="mt-0.5 text-[10.5px] text-danger">{errorFor("practitioners")}</span>}
      </div>

      <Field label={dayScreenStrings.staffPinLabel} id="staff-new-pin" error={errorFor("pin")}>
        <TextInput
          type="password"
          inputMode="numeric"
          autoComplete="new-password"
          variant="mono"
          value={pin}
          onChange={(e) => setPin(e.target.value)}
        />
      </Field>
      {formMessage && (
        <p role="alert" className="text-[12.5px] text-danger">
          {formMessage}
        </p>
      )}
      <div className="flex gap-2">
        <Button variant="primary" className="flex-1" disabled={isSaving} onClick={save}>
          {dayScreenStrings.settingsSaveAction}
        </Button>
        <Button variant="secondary" disabled={isSaving} onClick={onCancel}>
          {dayScreenStrings.settingsCancelAction}
        </Button>
      </div>
    </div>
  );
}
