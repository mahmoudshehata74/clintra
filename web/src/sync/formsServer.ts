import { getApiBaseUrl } from "../config/apiBaseUrl";
import { getActiveMembershipId } from "../auth/session";
import { identityClock } from "../auth/identityClient";
import { requestProof } from "../auth/proof";
import type { ClintraDatabase } from "../db/database";
import type { FormDefinition, SpecialtyTemplate } from "../db/types";
import type { FormSchemaV2 } from "../domain/formSchema";

/** POST /api/forms's body (App\Http\Controllers\FormsController): every id minted on the device. */
export interface PublishFormRequest {
  template_id: string;
  definition_id: string;
  name: string;
  schema: FormSchemaV2;
}

/** The rows the server wrote, exactly as it holds them: the template and every definition it changed. */
export interface PublishFormResponse {
  specialty_template: SpecialtyTemplate;
  form_definitions: FormDefinition[];
}

export type FormsServerFailure =
  /** A doctor still fills the form (409 on archive). */
  | "in_use"
  /** The form was archived meanwhile (409 on publish). */
  | "archived"
  /** The server refused who is asking or what they named (404 — it never says which). */
  | "not_allowed"
  /** The definition does not fit (422). */
  | "invalid"
  | "unreachable"
  | "failed";

export class FormsServerError extends Error {
  readonly reason: FormsServerFailure;

  constructor(reason: FormsServerFailure) {
    super(`forms_server_${reason}`);
    this.reason = reason;
  }
}

/**
 * Where a clinic's form is published and archived: always the server, online
 * only — specialty_templates and form_definitions are never pushed
 * (docs/design-phase-2-4.md, P6). What it answers is stored on this device at
 * once (storeFormRows); the clinic's other devices pull it.
 */
export interface FormsServer {
  publish(request: PublishFormRequest): Promise<PublishFormResponse>;
  archive(templateId: string): Promise<{ specialty_template: SpecialtyTemplate }>;
}

type ProofHeaders = (url: string, body: string, method?: string) => Promise<Record<string, string>>;

export class HttpFormsServer implements FormsServer {
  private readonly token: string;
  private readonly baseUrl: string;
  private readonly fetchImpl: typeof fetch;
  private readonly identityHeaders?: ProofHeaders;

  // The default calls the global fetch as a plain function (staffServer.ts says why).
  constructor(token: string, baseUrl: string = getApiBaseUrl(), fetchImpl: typeof fetch = (input, init) => fetch(input, init), identityHeaders?: ProofHeaders) {
    this.token = token;
    this.baseUrl = baseUrl;
    this.fetchImpl = fetchImpl;
    this.identityHeaders = identityHeaders;
  }

  private async post(path: string, request: unknown): Promise<Response> {
    try {
      const url = `${this.baseUrl}${path}`;
      const body = JSON.stringify(request);
      const proofs = await this.identityHeaders?.(url, body);
      return await this.fetchImpl(url, {
        method: "POST",
        body,
        headers: { Authorization: `Bearer ${this.token}`, Accept: "application/json", "Content-Type": "application/json", ...proofs },
      });
    } catch {
      throw new FormsServerError("unreachable");
    }
  }

  async publish(request: PublishFormRequest): Promise<PublishFormResponse> {
    const response = await this.post("/forms", request);
    if (response.status === 201) {
      return (await response.json()) as PublishFormResponse;
    }
    // Only the status, never the body — the same rule as HttpTransport.
    throw new FormsServerError(
      response.status === 409 ? "archived" : response.status === 404 ? "not_allowed" : response.status === 422 ? "invalid" : "failed",
    );
  }

  async archive(templateId: string): Promise<{ specialty_template: SpecialtyTemplate }> {
    const response = await this.post(`/forms/${encodeURIComponent(templateId)}/archive`, {});
    if (response.ok) {
      return (await response.json()) as { specialty_template: SpecialtyTemplate };
    }
    throw new FormsServerError(response.status === 409 ? "in_use" : response.status === 404 ? "not_allowed" : "failed");
  }
}

/** Stores what the server answered, as a pull would: the rows replace this device's copies. */
export async function storeFormRows(db: ClintraDatabase, rows: { specialty_template: SpecialtyTemplate; form_definitions?: FormDefinition[] }): Promise<void> {
  await db.transaction("rw", db.specialty_templates, db.form_definitions, async () => {
    await db.specialty_templates.put(rows.specialty_template);
    if (rows.form_definitions?.length) {
      await db.form_definitions.bulkPut(rows.form_definitions);
    }
  });
}

/**
 * The demo clinic's forms server (no device token: ?demo=1 and the e2e
 * runs): the same rules the server holds, against this device's own rows.
 */
export class LocalFormsServer implements FormsServer {
  private readonly db: ClintraDatabase;
  private readonly orgId: string;

  constructor(db: ClintraDatabase, orgId: string) {
    this.db = db;
    this.orgId = orgId;
  }

  async publish(request: PublishFormRequest): Promise<PublishFormResponse> {
    const existing = await this.db.specialty_templates.get(request.template_id);
    if (existing && existing.org_id !== this.orgId) {
      throw new FormsServerError("not_allowed");
    }
    if (existing?.archived_at) {
      throw new FormsServerError("archived");
    }
    const definitions = await this.db.form_definitions.filter((row) => row.template_id === request.template_id).toArray();
    const template: SpecialtyTemplate = existing
      ? { ...existing, name: request.name.trim(), rev: (existing.rev ?? 1) + (existing.name === request.name.trim() ? 0 : 1) }
      : {
          id: request.template_id,
          org_id: this.orgId,
          key: `clinic_${request.template_id.replace(/-/g, "")}`,
          name: request.name.trim(),
          generation: "none",
          default_count: null,
          gap_days: null,
          resource_type: null,
          pricing_mode: "per_item",
          stall_days: null,
          unit_label: "زيارة",
          provider_label: "دكتور",
          archived_at: null,
          rev: 1,
        };
    const flipped = definitions.filter((row) => row.is_current).map((row) => ({ ...row, is_current: false, rev: (row.rev ?? 1) + 1 }));
    const created: FormDefinition = {
      id: request.definition_id,
      template_id: request.template_id,
      version: definitions.reduce((last, row) => Math.max(last, row.version), 0) + 1,
      schema: request.schema,
      is_current: true,
      rev: 1,
    };
    return { specialty_template: template, form_definitions: [...flipped, created] };
  }

  async archive(templateId: string): Promise<{ specialty_template: SpecialtyTemplate }> {
    const template = await this.db.specialty_templates.get(templateId);
    if (!template || template.org_id !== this.orgId || template.archived_at) {
      throw new FormsServerError("not_allowed");
    }
    if ((await this.db.practitioners.toArray()).some((row) => row.org_id === this.orgId && row.specialty_id === templateId)) {
      throw new FormsServerError("in_use");
    }
    return { specialty_template: { ...template, archived_at: new Date().toISOString(), rev: (template.rev ?? 1) + 1 } };
  }
}

/** The forms server for this device: the real endpoint once it holds a token, the local one otherwise. */
export async function resolveFormsServer(db: ClintraDatabase, orgId: string): Promise<FormsServer> {
  const device = (await db.device.toArray()).find((row) => row.token !== null);
  if (!device?.token) {
    return new LocalFormsServer(db, orgId);
  }
  const baseUrl = getApiBaseUrl();
  return new HttpFormsServer(device.token, baseUrl, undefined, async (url, body, method = "POST") => {
    const key = await db.device_keys.get(device.id);
    if (!key?.bound) return {};
    const membership = getActiveMembershipId();
    const person = membership ? await db.credentials.where("[device_id+membership_id]").equals([device.id, membership]).first() : undefined;
    const time = await identityClock(baseUrl);
    const proofs: Record<string, string> = { "X-Clintra-Device-Proof": await requestProof(key.private_key, method, url, body, time) };
    if (person && !person.must_change_password) {
      proofs["X-Clintra-Person-Proof"] = await requestProof(person.private_key, method, url, body, time, person.id);
    }
    return proofs;
  });
}
