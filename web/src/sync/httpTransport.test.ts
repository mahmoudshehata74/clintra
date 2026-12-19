import { afterEach, describe, expect, it, vi } from "vitest";
import { id } from "../domain/id";
import { AuditAction, type SyncOp } from "../db/types";
import { HttpTransport, selectSyncTransport } from "./httpTransport";
import { SyncAuthError, SyncSignInRequiredError } from "./transport";

function jsonResponse(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

/** A properly-typed fetch mock — mockImplementation's callback may take fewer params than typeof fetch declares, so call sites below never need to name (and then ignore) url/init. */
function fetchMock(): ReturnType<typeof vi.fn<typeof fetch>> {
  return vi.fn<typeof fetch>();
}

function makeOp(overrides: Partial<SyncOp> = {}): SyncOp {
  return {
    op_id: id(),
    entity: "patients",
    entity_id: id(),
    action: AuditAction.Create,
    payload: { full_name: "مريض اختبار" },
    device_id: "device-1",
    created_at: "2026-09-07T06:00:00.000Z",
    synced_at: null,
    base_rev: null,
    failure_count: 0,
    next_retry_at: null,
    ...overrides,
  };
}

describe("HttpTransport.pushOps", () => {
  it("sends the token as a Bearer header and the wire-only op fields, never the local bookkeeping fields", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () => jsonResponse(200, { results: [] }));
    const transport = new HttpTransport({ token: "test-token", fetchImpl });
    const op = makeOp({ base_rev: 3, action: AuditAction.Update, failure_count: 2 });

    await transport.pushOps([op]);

    expect(fetchImpl).toHaveBeenCalledTimes(1);
    const [url, init] = fetchImpl.mock.calls[0];
    expect(url).toBe("/api/sync/push");
    expect(init?.method).toBe("POST");
    const headers = init?.headers as Record<string, string>;
    expect(headers.Authorization).toBe("Bearer test-token");
    expect(headers["Content-Type"]).toBe("application/json");

    const sentBody = JSON.parse(init?.body as string);
    expect(sentBody).toEqual({
      ops: [
        {
          op_id: op.op_id,
          entity: op.entity,
          entity_id: op.entity_id,
          action: op.action,
          payload: op.payload,
          created_at: op.created_at,
          base_rev: 3,
        },
      ],
    });
    expect(sentBody.ops[0]).not.toHaveProperty("device_id");
    expect(sentBody.ops[0]).not.toHaveProperty("failure_count");
  });

  it("sends no base_rev at all for a create, as the server requires", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () => jsonResponse(200, { results: [] }));
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    await transport.pushOps([makeOp({ action: AuditAction.Create, base_rev: null })]);

    const sentBody = JSON.parse(fetchImpl.mock.calls[0][1]?.body as string);
    expect(sentBody.ops[0]).not.toHaveProperty("base_rev");
  });

  it("passes through each of the five PushOpResult statuses exactly as the server returned them", async () => {
    const results = [
      { op_id: "1", status: "accepted", rev: 4 },
      { op_id: "2", status: "duplicate" },
      { op_id: "3", status: "rejected", reason: "conflict_slot_taken" },
      { op_id: "4", status: "failed", reason: "internal_error" },
      { op_id: "5", status: "blocked" },
    ];
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () => jsonResponse(200, { results }));
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    const ops = results.map((r) => makeOp({ op_id: r.op_id }));
    const outcome = await transport.pushOps(ops);

    expect(outcome).toEqual(results);
  });

  it("throws SyncAuthError on a 401, never swallowing it as a generic failure", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () => jsonResponse(401, { error: "unauthenticated" }));
    const transport = new HttpTransport({ token: "expired-token", fetchImpl });

    await expect(transport.pushOps([makeOp()])).rejects.toBeInstanceOf(SyncAuthError);
  });

  it("tells a device that still needs its first password sign-in apart from a refused one", async () => {
    const enforcedAt = "2026-12-20T10:00:00.000Z";
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () => jsonResponse(401, { error: "sign_in_required", identity_enforced_at: enforcedAt }));
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    for (const call of [transport.pushOps([makeOp()]), transport.pullSince(null), transport.pullAuditSince(null)]) {
      const problem: unknown = await call.catch((error: unknown) => error);
      expect(problem).toBeInstanceOf(SyncSignInRequiredError);
      expect((problem as SyncSignInRequiredError).enforcedAt).toBe(enforcedAt);
    }
  });

  it("carries what blocks enforcement, and clears it with the announcement", async () => {
    const rollout = { enforce_at: "2026-12-27T10:00:00.000Z", members: ["member-2"], devices: [{ id: "device-2", location_id: "location-1", series: 2 }] };
    const fetchImpl = fetchMock();
    const page = { cursor: "1", has_more: false, rows: [] };
    fetchImpl.mockImplementationOnce(async () => jsonResponse(200, { ...page, identity_rollout_auto_at: "2026-12-20T10:00:00.000Z", identity_rollout: rollout }));
    fetchImpl.mockImplementationOnce(async () => jsonResponse(200, { ...page, identity_enforced_at: "2026-12-27T10:00:00.000Z" }));
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    expect((await transport.pullSince(null)).identityRollout).toEqual(rollout);
    expect((await transport.pullBootstrap(null)).identityRollout).toBeNull();
  });

  it("throws a generic error on a non-401 failure without leaking the response body", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(
      async () =>
        new Response("SQLSTATE[42501] some internal detail", {
          status: 500,
          headers: { "Content-Type": "text/plain" },
        }),
    );
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    await expect(transport.pushOps([makeOp()])).rejects.toThrow(/^sync_transport_http_error:500$/);
  });
});

describe("HttpTransport.pullSince", () => {
  it("applies a platform doctor row whose source device is null", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () => jsonResponse(200, {
      cursor: "9", has_more: false,
      rows: [{ seq: 9, entity: "practitioners", entity_id: "doctor-1", rev: 1,
        device_id: null, payload: { id: "doctor-1", full_name: "د. منى" } }],
    }));
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    expect((await transport.pullSince("8")).changes).toEqual([
      { entity: "practitioners", entity_id: "doctor-1", rev: 1,
        payload: { id: "doctor-1", full_name: "د. منى" } },
    ]);
  });

  it("omits the cursor query param when null, and maps has_more/rows to hasMore/changes", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () =>
      jsonResponse(200, {
        cursor: "42",
        has_more: true,
        rows: [{ entity: "patients", entity_id: "p1", rev: 2, payload: { id: "p1", full_name: "x" } }],
      }),
    );
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    const result = await transport.pullSince(null);

    const [url, init] = fetchImpl.mock.calls[0];
    expect(url).toBe("/api/sync/pull");
    expect(init?.method).toBe("GET");
    expect(result).toEqual({
      cursor: "42",
      hasMore: true,
      identityEnforcedAt: null,
      changes: [{ entity: "patients", entity_id: "p1", rev: 2, payload: { id: "p1", full_name: "x" } }],
    });
  });

  it("includes the cursor query param when given one", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () => jsonResponse(200, { cursor: "43", has_more: false, rows: [] }));
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    await transport.pullSince("42");

    expect(fetchImpl.mock.calls[0][0]).toBe("/api/sync/pull?cursor=42");
  });

  it("throws SyncAuthError on a 401", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () => jsonResponse(401, { error: "unauthenticated" }));
    const transport = new HttpTransport({ token: "expired-token", fetchImpl });

    await expect(transport.pullSince(null)).rejects.toBeInstanceOf(SyncAuthError);
  });
});

describe("HttpTransport.pullBootstrap", () => {
  it("accepts a row with a null source device", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () => jsonResponse(200, {
      cursor: "6:done", has_more: false,
      rows: [{ entity: "practitioners", entity_id: "doctor-1", rev: 1,
        device_id: null, payload: { id: "doctor-1", full_name: "د. منى" } }],
    }));
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    expect((await transport.pullBootstrap(null)).changes).toEqual([
      { entity: "practitioners", entity_id: "doctor-1", rev: 1,
        payload: { id: "doctor-1", full_name: "د. منى" } },
    ]);
  });

  it("omits the cursor query param when null, and maps has_more/rows to hasMore/changes", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () =>
      jsonResponse(200, {
        cursor: "1:",
        has_more: true,
        rows: [{ entity: "day_state", entity_id: "d1", rev: 1, payload: { id: "d1", date: "2026-09-13" } }],
      }),
    );
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    const result = await transport.pullBootstrap(null);

    const [url, init] = fetchImpl.mock.calls[0];
    expect(url).toBe("/api/sync/bootstrap");
    expect(init?.method).toBe("GET");
    expect(result).toEqual({
      cursor: "1:",
      hasMore: true,
      identityEnforcedAt: null,
      changes: [{ entity: "day_state", entity_id: "d1", rev: 1, payload: { id: "d1", date: "2026-09-13" } }],
    });
  });

  it("includes the cursor query param when given one", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () => jsonResponse(200, { cursor: "3:", has_more: false, rows: [] }));
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    await transport.pullBootstrap("1:abc");

    expect(fetchImpl.mock.calls[0][0]).toBe("/api/sync/bootstrap?cursor=1%3Aabc");
  });

  it("throws SyncAuthError on a 401", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () => jsonResponse(401, { error: "unauthenticated" }));
    const transport = new HttpTransport({ token: "expired-token", fetchImpl });

    await expect(transport.pullBootstrap(null)).rejects.toBeInstanceOf(SyncAuthError);
  });
});

describe("HttpTransport: device_series", () => {
  it("maps device_series on a pull page and a bootstrap page to deviceSeries", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async (url) =>
      jsonResponse(200, {
        cursor: String(url).includes("bootstrap") ? "3:" : "43",
        has_more: false,
        rows: [],
        device_series: 2,
      }),
    );
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    expect((await transport.pullSince(null)).deviceSeries).toBe(2);
    expect((await transport.pullBootstrap(null)).deviceSeries).toBe(2);
  });
});

it("maps non-op code notices on pull and bootstrap", async () => {
  const notices = [{ id: "notice", purpose: "device", issued_at: "2026-11-23T10:00:00Z" }];
  const transport = new HttpTransport({ token: "test-token", fetchImpl: async () => jsonResponse(200,
    { cursor: "0", has_more: false, rows: [], code_notices: notices }) });
  expect((await transport.pullSince(null)).codeNotices).toEqual(notices);
  expect((await transport.pullBootstrap(null)).codeNotices).toEqual(notices);
});

it("maps the explicit enforcement timestamp from pull and bootstrap", async () => {
  const enforcement = "2026-11-20T10:34:56.123456Z";
  const fetchImpl = fetchMock();
  fetchImpl.mockImplementation(async () => jsonResponse(200, {
    cursor: "0", has_more: false, rows: [], identity_enforced_at: enforcement,
  }));
  const transport = new HttpTransport({ token: "test-token", fetchImpl });

  expect((await transport.pullSince(null)).identityEnforcedAt).toBe(enforcement);
  expect((await transport.pullBootstrap(null)).identityEnforcedAt).toBe(enforcement);
});

describe("selectSyncTransport", () => {
  it("returns the given fallback (Fake) when no token is available", () => {
    const fallback = { pushOps: vi.fn(), pullSince: vi.fn(), pullBootstrap: vi.fn() };
    expect(selectSyncTransport(null, fallback)).toBe(fallback);
  });

  it("returns an HttpTransport when a token is available", () => {
    const fallback = { pushOps: vi.fn(), pullSince: vi.fn(), pullBootstrap: vi.fn() };
    const selected = selectSyncTransport("real-token", fallback);
    expect(selected).toBeInstanceOf(HttpTransport);
  });
});

describe("HttpTransport without a fetchImpl", () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it("calls the global fetch as a plain function, as a browser requires", async () => {
    const calls: string[] = [];
    // A browser's fetch refuses any receiver other than the window ("Illegal invocation").
    vi.stubGlobal("fetch", function strictFetch(this: unknown, url: string) {
      if (this !== undefined && this !== globalThis) {
        throw new TypeError("Failed to execute 'fetch' on 'Window': Illegal invocation");
      }
      calls.push(url);
      return Promise.resolve(jsonResponse(200, { cursor: "5", has_more: false, rows: [] }));
    });
    const transport = new HttpTransport({ token: "1|token", baseUrl: "https://api.example/api" });

    await expect(transport.pullSince(null)).resolves.toMatchObject({ hasMore: false });
    expect(calls).toEqual(["https://api.example/api/sync/pull"]);
  });
});

describe("HttpTransport audit endpoints", () => {
  const wireRow = {
    id: "audit-1",
    org_id: "org-1",
    location_id: "loc-1",
    practitioner_id: null,
    actor_membership_id: "membership-1",
    entity: "payments",
    entity_id: "payment-1",
    action: AuditAction.Create,
    before: null,
    after: { amount: 20000 },
    at: "2026-10-17T07:00:00.000Z",
  };

  it("posts the rows to /audit/push and returns the server's results", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () =>
      jsonResponse(200, { results: [{ id: "audit-1", status: "rejected", reason: "audit_id_taken" }] }),
    );
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    const results = await transport.pushAuditRows([wireRow]);

    const [url, init] = fetchImpl.mock.calls[0];
    expect(url).toBe("/api/audit/push");
    expect(init?.method).toBe("POST");
    expect(JSON.parse(init?.body as string)).toEqual({ rows: [wireRow] });
    expect(results).toEqual([{ id: "audit-1", status: "rejected", reason: "audit_id_taken" }]);
  });

  it("pulls from /audit/pull, with the cursor when given one, and keeps the rows without the server's seq", async () => {
    const fetchImpl = fetchMock();
    const pulled = { ...wireRow, device_id: "device-b" };
    fetchImpl.mockImplementation(async () => jsonResponse(200, { cursor: "7", has_more: true, rows: [{ ...pulled, seq: 7 }] }));
    const transport = new HttpTransport({ token: "test-token", fetchImpl });

    expect(await transport.pullAuditSince(null)).toEqual({ cursor: "7", hasMore: true, rows: [pulled] });
    await transport.pullAuditSince("7");

    expect(fetchImpl.mock.calls.map(([url]) => url)).toEqual(["/api/audit/pull", "/api/audit/pull?cursor=7"]);
  });

  it("throws SyncAuthError on a 401 from either", async () => {
    const fetchImpl = fetchMock();
    fetchImpl.mockImplementation(async () => jsonResponse(401, { error: "unauthenticated" }));
    const transport = new HttpTransport({ token: "expired-token", fetchImpl });

    await expect(transport.pushAuditRows([wireRow])).rejects.toBeInstanceOf(SyncAuthError);
    await expect(transport.pullAuditSince(null)).rejects.toBeInstanceOf(SyncAuthError);
  });
});
