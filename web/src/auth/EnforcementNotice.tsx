import { useSyncExternalStore } from "react";
import Button from "../components/ui/Button";
import { db } from "../db/database";
import type { DeviceRegistration, Membership } from "../db/types";
import { useLiveQuery } from "../db/useLiveQuery";
import { staffName } from "../domain/staffName";
import text from "./identityStrings";
import { enforcedMemberProblem, showRolloutWarning } from "./rollout";
import { clearActiveSession, getActiveMembershipId, subscribeSession } from "./session";

const date = new Intl.DateTimeFormat("ar-EG-u-nu-latn", { dateStyle: "long", timeZone: "Africa/Cairo" });
const flow = "mb-3 shrink-0 rounded-card border px-4 py-3 text-start text-sm print:hidden sm:mx-auto sm:w-[calc(100%_-_40px)] sm:max-w-[calc(var(--container-page)_-_40px)] sm:rounded-panel";

/**
 * Before enforcement: everyone learns that it is coming; the owner also sees
 * which members and devices still block it, and the day it starts regardless.
 */
export function RolloutWarning({ device, member }: { device: DeviceRegistration | undefined; member: Membership | undefined }) {
  const notice = device?.identity_rollout;
  const isOwner = member?.role === "owner";
  const names = useLiveQuery(async () => {
    if (!isOwner || !notice) return undefined;
    const members = (await db.memberships.bulkGet(notice.members)).filter((row) => row !== undefined);
    const users = await db.users.bulkGet(members.map((row) => row.user_id));
    const staff = new Map(members.map((row, index) => [row.id, staffName(row, users[index])]));
    const locations = new Map((await db.locations.toArray()).map((row) => [row.id, row.name]));
    return {
      members: notice.members.map((id) => ({ id, label: staff.get(id) ?? text.rolloutUnnamedMember })),
      devices: notice.devices.map(({ id, series, location_id }) => ({
        id, label: [`${text.device} ${series}`, locations.get(location_id)].filter(Boolean).join(" · "),
      })),
    };
  }, [isOwner, notice]);

  if (!device || !showRolloutWarning(device.identity_enforced_at, device.identity_rollout_auto_at)) return null;
  const className = `${flow} border-copper-line bg-copper-wash text-copper-ink`;
  if (!isOwner || !notice) return <p role="status" className={className}>{text.rolloutWarning}</p>;
  if (!names) return null;

  const blocked = names.members.length + names.devices.length > 0;
  return (
    <div role="status" data-rollout-warning className={className}>
      <p className="font-semibold">
        {notice.enforce_at
          ? <>{text.rolloutDeadline} <time dateTime={notice.enforce_at}>{date.format(new Date(notice.enforce_at))}</time>.</>
          : text.rolloutOwnerMissing}
      </p>
      <NamedList label={text.rolloutUnnamedMembers} rows={names.members} />
      <NamedList label={text.rolloutUnboundDevices} rows={names.devices} />
      {(blocked || notice.enforce_at) && <p className="mt-2">{blocked ? text.rolloutOwnerAction : text.rolloutNothingLeft}</p>}
    </div>
  );
}

function NamedList({ label, rows }: { label: string; rows: { id: string; label: string }[] }) {
  if (rows.length === 0) return null;
  return (
    <div className="mt-2">
      <p>{label}:</p>
      <ul aria-label={label} className="list-disc ps-5 font-semibold">
        {rows.map((row) => <li key={row.id}>{row.label}</li>)}
      </ul>
    </div>
  );
}

/** After enforcement, inside the app: the person who was already in has no sign-in on this device. */
export function EnforcedMemberNotice({ device, member }: { device: DeviceRegistration | undefined; member: Membership | undefined }) {
  const isLocked = useSyncExternalStore(subscribeSession, getActiveMembershipId) === null;
  const problem = useLiveQuery(async () => {
    if (!device || !member || device.support) return null;
    const credential = await db.credentials.where("[device_id+membership_id]").equals([device.id, member.id]).first();
    return enforcedMemberProblem(device.identity_enforced_at != null, credential, member.username);
  }, [device?.id, device?.identity_enforced_at, device?.support, member?.id, member?.username]);
  if (!problem || isLocked) return null;
  return (
    <div role="alert" data-enforced-member className={`${flow} border-danger-line bg-danger-wash text-danger`}>
      <p>{text[problem]}</p>
      <div className="mt-2"><Button variant="secondary" onClick={clearActiveSession}>{text.enforcedGoToSignIn}</Button></div>
    </div>
  );
}

/** After enforcement, on the lock card: this device has no sign-in yet, or some members have no username to sign in with. */
export function EnforcedLockNotice({ deviceBound, unnamed }: { deviceBound: boolean; unnamed: string[] }) {
  if (deviceBound && unnamed.length === 0) return null;
  return (
    <div role="status" data-enforced-lock className="mt-5 w-full max-w-sm shrink-0 rounded-card border border-danger-line bg-danger-wash px-4 py-3 text-start text-xs text-danger">
      {!deviceBound && <p>{text.enforcedDevice}</p>}
      {unnamed.length > 0 && <p className={deviceBound ? undefined : "mt-2"}>{text.enforcedUnnamed}: {unnamed.join("، ")}.</p>}
    </div>
  );
}
