import { beforeEach, describe, expect, it, onTestFinished } from "vitest";
import { clearActiveSession, setActiveMembershipId } from "../auth/session";
import { id } from "../domain/id";
import { FieldType } from "../domain/formSchema";
import type { FormDraft } from "../domain/formBuilder";
import { FormsServerError, LocalFormsServer, type FormsServer } from "../sync/formsServer";
import { archiveClinicForm, listClinicForms, loadFormDraft, publishClinicForm, saveFormDraft, clearFormDraft } from "./clinicForms";
import { ensureContractReferenceData } from "./contractReferenceData";
import { ClintraDatabase } from "./database";
import { seedDatabase } from "./seed";
import type { Membership } from "./types";

let db: ClintraDatabase;
let owner: Membership;
let server: FormsServer;

beforeEach(async () => {
  db = new ClintraDatabase(`clintra-clinic-forms-test-${crypto.randomUUID()}`);
  await seedDatabase(db);
  await ensureContractReferenceData(db);
  owner = (await db.memberships.toArray()).find((membership) => membership.role === "owner")!;
  setActiveMembershipId(owner.id);
  server = new LocalFormsServer(db, owner.org_id);
});

function draft(overrides: Partial<FormDraft> = {}): FormDraft {
  return {
    templateId: id(),
    name: "جلدية",
    fields: [
      { key: "f_site", label: "موضع الإصابة", type: FieldType.Text },
      { key: "f_skin", label: "نوع البشرة", type: FieldType.Choice, options: ["دهنية", "جافة"] },
    ],
    practitionerIds: [],
    ...overrides,
  };
}

describe("publishClinicForm", () => {
  it("stores the clinic's template and version 1, then a version 2 that becomes current, and gives the picked doctors the form", async () => {
    const practitioner = (await db.practitioners.toArray())[0];
    const first = draft({ practitionerIds: [practitioner.id] });
    expect(await publishClinicForm(db, server, first, true)).toMatchObject({ ok: true, version: 1 });
    expect((await db.practitioners.get(practitioner.id))?.specialty_id).toBe(first.templateId);

    const second = { ...first, name: "جلدية وتجميل", fields: [...first.fields, { key: "f_done", label: "اتعمل", type: FieldType.YesNo }] };
    expect(await publishClinicForm(db, server, second, true)).toMatchObject({ ok: true, version: 2 });
    const [row] = (await listClinicForms(db, owner.org_id)).filter((form) => !form.isSystem);
    expect(row.template.name).toBe("جلدية وتجميل");
    expect(row.versions.map((version) => [version.version, version.is_current])).toEqual([[1, false], [2, true]]);
    expect(row.practitionerIds).toEqual([practitioner.id]);
  });

  it("refuses before any request: not the owner, a draft that does not fit, no connection", async () => {
    const calls: string[] = [];
    const watching: FormsServer = {
      publish: async (request) => (calls.push("publish"), server.publish(request)),
      archive: async (templateId) => (calls.push("archive"), server.archive(templateId)),
    };
    expect(await publishClinicForm(db, watching, draft({ name: "" }), true)).toEqual({ ok: false, reason: "name" });
    expect(await publishClinicForm(db, watching, draft({ fields: [] }), true)).toEqual({ ok: false, reason: "no_fields" });
    expect(await publishClinicForm(db, watching, draft(), false)).toEqual({ ok: false, reason: "offline" });
    clearActiveSession();
    expect(await publishClinicForm(db, watching, draft(), true)).toEqual({ ok: false, reason: "not_owner" });
    expect(calls).toEqual([]);
    expect((await listClinicForms(db, owner.org_id)).filter((form) => !form.isSystem)).toEqual([]);
  });

  it("says what the server refused, storing nothing", async () => {
    const refusing: FormsServer = { publish: async () => { throw new FormsServerError("unreachable"); }, archive: server.archive };
    expect(await publishClinicForm(db, refusing, draft(), true)).toEqual({ ok: false, reason: "unreachable" });
    expect((await listClinicForms(db, owner.org_id)).filter((form) => !form.isSystem)).toEqual([]);
  });
});

describe("archiveClinicForm", () => {
  it("waits until no doctor fills it, then drops it from the list while its versions stay", async () => {
    const practitioner = (await db.practitioners.toArray())[0];
    const form = draft({ practitionerIds: [practitioner.id] });
    await publishClinicForm(db, server, form, true);
    expect(await archiveClinicForm(db, server, form.templateId, true)).toEqual({ ok: false, reason: "in_use" });
    expect(await archiveClinicForm(db, server, form.templateId, false)).toEqual({ ok: false, reason: "offline" });

    const general = (await db.specialty_templates.toArray()).find((template) => template.key === "general")!;
    await db.practitioners.update(practitioner.id, { specialty_id: general.id });
    expect(await archiveClinicForm(db, server, form.templateId, true)).toEqual({ ok: true });
    expect((await listClinicForms(db, owner.org_id)).some((row) => row.template.id === form.templateId)).toBe(false);
    expect(await db.form_definitions.filter((row) => row.template_id === form.templateId).count()).toBe(1);
  });
});

describe("listClinicForms", () => {
  it("lists the system forms first, never the general one", async () => {
    const keys = (await listClinicForms(db, owner.org_id)).map((row) => row.template.key);
    expect(keys).toEqual(expect.arrayContaining(["dental", "physiotherapy"]));
    expect(keys).not.toContain("general");
  });
});

describe("drafts", () => {
  it("keep a draft on this device until cleared, and read as none with no storage", () => {
    const saved = draft();
    // The vitest environment is Node: no storage, so no draft is kept.
    expect(saveFormDraft(saved)).toBe(false);
    expect(loadFormDraft(saved.templateId)).toBeNull();
    const store = new Map<string, string>();
    (globalThis as unknown as { localStorage?: unknown }).localStorage = {
      getItem: (key: string) => store.get(key) ?? null,
      setItem: (key: string, value: string) => void store.set(key, value),
      removeItem: (key: string) => void store.delete(key),
    };
    onTestFinished(() => {
      delete (globalThis as unknown as { localStorage?: unknown }).localStorage;
    });
    expect(saveFormDraft(saved)).toBe(true);
    expect(loadFormDraft(saved.templateId)).toEqual(saved);
    clearFormDraft(saved.templateId);
    expect(loadFormDraft(saved.templateId)).toBeNull();
  });
});
