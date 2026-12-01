import { useState, type FormEvent } from "react";
import AppearanceToggle from "../components/AppearanceToggle";
import Button from "../components/ui/Button";
import Field, { TextInput } from "../components/ui/Field";
import { getApiBaseUrl } from "../config/apiBaseUrl";
import { db } from "../db/database";
import type { DeviceRegistration, Membership } from "../db/types";
import { generatePinSalt, hashPin } from "./pinHash";

export default function InitialOwnerPin({ device, owner }: { device: DeviceRegistration; owner: Membership }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string>();

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy) return;
    const form = new FormData(event.currentTarget);
    const pin = String(form.get("pin") ?? "");
    const confirm = String(form.get("confirm") ?? "");
    if (!/^[0-9]{4}$/.test(pin) || pin !== confirm) {
      setError("اكتب ٤ أرقام إنجليزية متطابقة");
      return;
    }
    setBusy(true);
    setError(undefined);
    try {
      const salt = generatePinSalt();
      const response = await fetch(`${getApiBaseUrl()}/auth/initial-pin`, {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json", Authorization: `Bearer ${device.token}` },
        body: JSON.stringify({ pin_hash: hashPin(pin, salt), pin_salt: salt }),
      });
      if (!response.ok) {
        const body = await response.json();
        setError(body.message ?? "تعذر حفظ الرقم السري — حاول تاني وأنت متصل بالإنترنت");
        return;
      }
      const body = await response.json() as { membership: Pick<Membership, "id" | "pin_hash" | "pin_salt" | "rev"> };
      await db.memberships.update(owner.id, {
        pin_hash: body.membership.pin_hash, pin_salt: body.membership.pin_salt, rev: body.membership.rev,
      });
    } catch {
      setError("تعذر حفظ الرقم السري — حاول تاني وأنت متصل بالإنترنت");
    } finally {
      setBusy(false);
    }
  }

  return <div className="fixed inset-0 z-60 flex items-center justify-center bg-paper p-5" role="dialog" aria-modal="true" dir="rtl">
    <div className="relative w-full max-w-sm rounded-panel border border-rule bg-card p-6 text-text shadow-l">
      <AppearanceToggle className="absolute end-3 top-3" />
      <h1 className="mb-4 text-xl font-bold">اعمل رقمك السري</h1>
      <p className="mb-4 text-sm text-muted">اختار ٤ أرقام إنجليزية عشان تفتح العيادة. لازم تكون متصل بالإنترنت دلوقتي.</p>
      <form onSubmit={submit} className="grid gap-4">
        <Field id="initial-owner-pin" label="الرقم السري">
          <TextInput name="pin" type="password" inputMode="numeric" dir="ltr" maxLength={4} pattern="[0-9]{4}" required />
        </Field>
        <Field id="initial-owner-pin-confirm" label="اكتب الرقم السري تاني">
          <TextInput name="confirm" type="password" inputMode="numeric" dir="ltr" maxLength={4} pattern="[0-9]{4}" required />
        </Field>
        {error && <p role="alert" className="text-sm text-danger">{error}</p>}
        <Button type="submit" variant="primary" disabled={busy}>{busy ? "جاري الحفظ…" : "حفظ الرقم السري"}</Button>
      </form>
    </div>
  </div>;
}
