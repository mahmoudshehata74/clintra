import text from "./identityStrings";
import { useState, type FormEvent, type ReactNode } from "react";
import AppearanceToggle from "../components/AppearanceToggle";
import Button from "../components/ui/Button";
import Field, { TextInput } from "../components/ui/Field";
import { db } from "../db/database";
import { MUTATION_EVENT_NAME } from "../db/mutate";
import type { DeviceRegistration } from "../db/types";
import IdentityScreen from "./IdentityScreen";
import { IdentityRequestError, setupOwnerAccount } from "./identityClient";
import { generatePinSalt, hashPin } from "./pinHash";
import PasswordInput from "./PasswordInput";

function OwnerCard({ title, children }: { title: string; children: ReactNode }) {
  return <div className="fixed inset-0 z-60 flex items-center justify-center overflow-y-auto bg-paper p-5" role="dialog" aria-modal="true" aria-labelledby="owner-setup-title" dir="rtl">
    <div className="relative w-full max-w-sm rounded-panel border border-rule bg-card p-6 text-text shadow-l">
      <AppearanceToggle className="absolute end-3 top-3" />
      <h1 id="owner-setup-title" className="mb-4 text-xl font-bold">{title}</h1>
      {children}
    </div>
  </div>;
}

/**
 * "إنشاء حسابك": on an enforced clinic's first device, the owner chooses a
 * username, a password (twice) and a 4-digit PIN (twice) in one step
 * (POST /api/auth/owner-setup). The chosen username is shown before the app
 * opens. Until the account exists — a reload or a lost connection included —
 * the app comes back to this screen (App.tsx reads device.owner_setup).
 */
export function OwnerSetup({ device, hold, onDone }: {
  device: DeviceRegistration; hold: (held: boolean) => void; onDone: (membershipId: string) => void;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string>();
  const [created, setCreated] = useState<{ username: string; membershipId: string }>();

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy) return;
    const form = new FormData(event.currentTarget);
    const field = (name: string) => String(form.get(name) ?? "");
    const password = field("password");
    const pin = field("pin");
    if (password !== field("confirm-password")) {
      setError(text.passwordMismatch);
      return;
    }
    if (!/^[0-9]{4}$/.test(pin) || pin !== field("confirm-pin")) {
      setError(text.pinMismatch);
      return;
    }
    setBusy(true);
    setError(undefined);
    try {
      hold(true);
      const pinSalt = generatePinSalt();
      const result = await setupOwnerAccount(db, device, {
        username: field("username").trim(), password, pinHash: hashPin(pin, pinSalt), pinSalt,
      });
      setCreated({ username: result.username, membershipId: result.credential.membership_id });
    } catch (problem) {
      hold(false);
      if (problem instanceof IdentityRequestError && problem.code === "owner_account_exists") {
        // An earlier attempt created the account but its answer was lost. This screen offers no
        // sign-in: ask for a sync now, whose pull ends owner setup and opens the sign-in screen.
        setError(text.ownerSetupAlreadyDone);
        window.dispatchEvent(new Event(MUTATION_EVENT_NAME));
        return;
      }
      setError(problem instanceof IdentityRequestError ? problem.message : text.connectionFailed);
    } finally {
      setBusy(false);
    }
  }

  if (created) {
    return <OwnerCard title={text.ownerSetupTitle}>
      <p className="text-sm">{text.ownerSetupDone}</p>
      <p data-owner-username className="my-3 rounded-card border border-rule bg-paper px-4 py-3 text-center text-lg font-bold" dir="ltr">{created.username}</p>
      <p className="mb-4 text-sm text-muted">{text.ownerSetupDoneHint}</p>
      <Button variant="primary" type="button" onClick={() => onDone(created.membershipId)}>{text.ownerSetupContinue}</Button>
    </OwnerCard>;
  }

  return <OwnerCard title={text.ownerSetupTitle}>
    <p className="mb-4 text-sm text-muted">{text.ownerSetupHint}</p>
    <form onSubmit={submit} className="grid gap-3">
      <Field id="owner-setup-username" label={text.username}>
        <TextInput name="username" autoComplete="username" autoCapitalize="none" dir="ltr" spellCheck={false} required />
      </Field>
      <Field id="owner-setup-password" label={text.password} hint={text.passwordMinimumHint}>
        <PasswordInput name="password" autoComplete="new-password" required />
      </Field>
      <Field id="owner-setup-confirm-password" label={text.confirmPassword}>
        <PasswordInput name="confirm-password" autoComplete="new-password" required />
      </Field>
      <Field id="owner-setup-pin" label={text.pin}>
        <TextInput name="pin" type="password" inputMode="numeric" dir="ltr" maxLength={4} pattern="[0-9]{4}" required />
      </Field>
      <Field id="owner-setup-confirm-pin" label={text.confirmPin}>
        <TextInput name="confirm-pin" type="password" inputMode="numeric" dir="ltr" maxLength={4} pattern="[0-9]{4}" required />
      </Field>
      {error && <p role="alert" className="text-sm text-danger">{error}</p>}
      <Button type="submit" variant="primary" disabled={busy}>{text.save}</Button>
    </form>
  </OwnerCard>;
}

/**
 * Any other device of an enforced clinic whose owner has no account yet:
 * it waits for the first device instead of showing a PIN screen nobody can
 * use. The owner can recover from here with a recovery code (a lost or
 * cleared first device); the screen goes away once the account exists.
 */
export function OwnerSetupElsewhere({ device, hold, onDone }: {
  device: DeviceRegistration; hold: (held: boolean) => void; onDone: (membershipId?: string) => void;
}) {
  const [recovering, setRecoveringState] = useState(false);
  const setRecovering = (next: boolean) => { hold(next); setRecoveringState(next); };

  return <OwnerCard title={text.ownerSetupTitle}>
    {recovering ? (
      <div className="flex justify-center">
        <IdentityScreen device={device} recovery onCancel={() => setRecovering(false)} onComplete={onDone} />
      </div>
    ) : <>
      <p role="status" className="text-base font-semibold">{text.ownerSetupElsewhere}</p>
      <p className="mb-4 mt-2 text-sm text-muted">{text.ownerSetupWaitingHint}</p>
      <Button variant="secondary" type="button" onClick={() => setRecovering(true)}>{text.recovery}</Button>
    </>}
  </OwnerCard>;
}
