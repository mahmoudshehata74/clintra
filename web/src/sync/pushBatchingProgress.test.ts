import { expect, it, vi } from "vitest";
import { ClintraDatabase } from "../db/database";
import { getDeviceId } from "../db/deviceRegistration";
import { AuditAction, type SyncOp } from "../db/types";
import { runSyncCycle } from "./engine";
import type { SyncTransport } from "./transport";

vi.mock("./sealer", async (importOriginal) => {
  const original = await importOriginal<typeof import("./sealer")>();
  return {
    ...original,
    prepareIdentityOps: vi.fn(async (
      _db: ClintraDatabase, _deviceId: string, _unsent: readonly SyncOp[], sendable: readonly SyncOp[],
    ) => sendable.map((op) => ({ ...op, op_id: `sealed-${op.op_id}` }))),
  };
});

it("stops after a batch whose sealed IDs match no remaining op", async () => {
  const db = new ClintraDatabase(`push-progress-${crypto.randomUUID()}`);
  const entityId = crypto.randomUUID();
  const op: SyncOp = {
    op_id: crypto.randomUUID(), entity: "patients", entity_id: entityId,
    action: AuditAction.Create, payload: { id: entityId, org_id: "org-1", full_name: "Patient" },
    device_id: getDeviceId(), created_at: new Date().toISOString(), synced_at: null,
    base_rev: null, failure_count: 0, next_retry_at: null,
  };
  await db.sync_ops.add(op);
  let pushes = 0;
  const sync: SyncTransport = {
    pushOps: async (ops) => {
      pushes++;
      if (pushes > 1) throw new Error("unexpected second push");
      return ops.map((item) => ({ op_id: item.op_id, status: "duplicate" as const }));
    },
    pullSince: async () => ({ cursor: "0", hasMore: false, changes: [] }),
    pullBootstrap: async () => ({ cursor: "0", hasMore: false, changes: [] }),
  };
  await runSyncCycle(db, sync);
  expect(pushes).toBe(1);
  expect((await db.sync_ops.get(op.op_id))?.synced_at).toBeNull();
});
