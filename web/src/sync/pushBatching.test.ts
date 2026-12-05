import { beforeEach, expect, it } from "vitest";
import { ClintraDatabase } from "../db/database";
import { AuditAction, type SyncOp } from "../db/types";
import { getDeviceId } from "../db/deviceRegistration";
import { MAX_PUSH_BYTES, MAX_PUSH_OPS, runSyncCycle } from "./engine";
import { pushOpsBody } from "./httpTransport";
import type { PushOpResult, SyncTransport } from "./transport";

let db: ClintraDatabase;

beforeEach(() => {
  db = new ClintraDatabase(`push-batching-${crypto.randomUUID()}`);
});

function op(index: number, overrides: Partial<SyncOp> = {}): SyncOp {
  const entityId = crypto.randomUUID();
  return {
    op_id: crypto.randomUUID(), entity: "patients", entity_id: entityId,
    action: AuditAction.Create, payload: { id: entityId, org_id: "org-1", full_name: `Patient ${index}` },
    device_id: getDeviceId(), created_at: new Date(Date.UTC(2026, 0, 1, 0, 0, 0, index)).toISOString(),
    synced_at: null, base_rev: null, failure_count: 0, next_retry_at: null, ...overrides,
  };
}

function transport(outcome: (item: SyncOp, batch: number) => PushOpResult = (item) => ({ op_id: item.op_id, status: "accepted", rev: 1 })) {
  const calls: SyncOp[][] = [];
  const sync: SyncTransport = {
    pushOps: async (ops) => {
      calls.push([...ops]);
      return ops.map((item) => outcome(item, calls.length));
    },
    pullSince: async () => ({ cursor: "0", hasMore: false, changes: [] }),
    pullBootstrap: async () => ({ cursor: "0", hasMore: false, changes: [] }),
  };
  return { sync, calls };
}

it("pushes 1,200 ops in ordered requests within both limits", async () => {
  const ops = Array.from({ length: 1200 }, (_, index) => op(index));
  await db.sync_ops.bulkAdd(ops);
  const { sync, calls } = transport((item) => ({ op_id: item.op_id, status: "duplicate" }));
  await runSyncCycle(db, sync);
  expect(calls.length).toBe(6);
  expect(calls.flat().map((item) => item.op_id)).toEqual(ops.map((item) => item.op_id));
  for (const batch of calls) {
    expect(batch.length).toBeLessThanOrEqual(MAX_PUSH_OPS);
    expect(new TextEncoder().encode(pushOpsBody(batch)).byteLength).toBeLessThanOrEqual(MAX_PUSH_BYTES);
  }
  expect((await db.sync_ops.toArray()).every((item) => item.synced_at !== null)).toBe(true);
});

it("moves a group at the 200-op boundary whole to the next request", async () => {
  const groupId = crypto.randomUUID();
  const ops = [...Array.from({ length: 199 }, (_, index) => op(index)),
    ...Array.from({ length: 3 }, (_, index) => op(199 + index, { group_id: groupId }))];
  await db.sync_ops.bulkAdd(ops);
  const { sync, calls } = transport();
  await runSyncCycle(db, sync);
  expect(calls.map((batch) => batch.length)).toEqual([199, 3]);
  expect(calls[1].every((item) => item.group_id === groupId)).toBe(true);
});

it("moves an interleaved group whole when its first member reaches the boundary", async () => {
  const groupId = crypto.randomUUID();
  const prefix = Array.from({ length: 198 }, (_, index) => op(index));
  const first = op(198, { group_id: groupId });
  const otherTabFirst = op(199);
  const second = op(200, { group_id: groupId });
  const otherTabSecond = op(201);
  const third = op(202, { group_id: groupId });
  await db.sync_ops.bulkAdd([...prefix, first, otherTabFirst, second, otherTabSecond, third]);
  const { sync, calls } = transport((item) => ({ op_id: item.op_id, status: "duplicate" }));
  await runSyncCycle(db, sync);
  expect(calls.map((batch) => batch.length)).toEqual([198, 5]);
  expect(calls[0].map((item) => item.op_id)).toEqual(prefix.map((item) => item.op_id));
  expect(calls[1].map((item) => item.op_id)).toEqual([
    first.op_id, second.op_id, third.op_id, otherTabFirst.op_id, otherTabSecond.op_id,
  ]);
  expect(calls.flat().filter((item) => item.group_id === groupId)).toHaveLength(3);
});

it("holds later ops for a failed entity and every member of its later group", async () => {
  const failed = op(199);
  const groupId = crypto.randomUUID();
  const sameEntity = op(200, { entity_id: failed.entity_id, group_id: groupId });
  const otherGroupMember = op(201, { group_id: groupId });
  const independent = op(202);
  const ops = [...Array.from({ length: 199 }, (_, index) => op(index)), failed, sameEntity, otherGroupMember, independent];
  await db.sync_ops.bulkAdd(ops);
  const { sync, calls } = transport((item) => item.op_id === failed.op_id
    ? { op_id: item.op_id, status: "failed", reason: "server_error" }
    : { op_id: item.op_id, status: "accepted", rev: 1 });
  await runSyncCycle(db, sync);
  expect(calls.map((batch) => batch.length)).toEqual([200, 1]);
  expect(calls[1][0].op_id).toBe(independent.op_id);
  expect((await db.sync_ops.get(failed.op_id))?.failure_count).toBe(1);
  expect((await db.sync_ops.get(sameEntity.op_id))?.synced_at).toBeNull();
  expect((await db.sync_ops.get(otherGroupMember.op_id))?.synced_at).toBeNull();
});

it("keeps the first batch applied when the second transport call fails", async () => {
  const ops = Array.from({ length: 450 }, (_, index) => op(index));
  await db.sync_ops.bulkAdd(ops);
  const { sync, calls } = transport();
  const push = sync.pushOps.bind(sync);
  let attempts = 0;
  sync.pushOps = async (batch) => {
    attempts++;
    if (attempts === 2) throw new Error("network down");
    return push(batch);
  };
  await runSyncCycle(db, sync);
  expect(attempts).toBe(2);
  expect(calls).toHaveLength(1);
  expect((await db.sync_ops.toArray()).filter((item) => item.synced_at !== null)).toHaveLength(200);
});

it("sends an oversized single op alone, then continues", async () => {
  const large = op(0, { payload: { note: "x".repeat(MAX_PUSH_BYTES) } });
  const next = op(1);
  await db.sync_ops.bulkAdd([large, next]);
  const { sync, calls } = transport();
  await runSyncCycle(db, sync);
  expect(calls.map((batch) => batch.length)).toEqual([1, 1]);
  expect(new TextEncoder().encode(pushOpsBody(calls[0])).byteLength).toBeGreaterThan(MAX_PUSH_BYTES);
  expect((await db.sync_ops.get(next.op_id))?.synced_at).not.toBeNull();
});
