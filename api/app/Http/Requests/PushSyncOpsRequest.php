<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Shape validation only, matching SyncTransport.pushOps's contract
 * (web/src/sync/transport.ts): an array of ops, each carrying op_id,
 * entity, entity_id, action, payload, created_at, and base_rev (required
 * for update/delete — docs/sync-plan.md's Q5 edit-conflict mechanism —
 * and absent for create, since "an insert carries no base_rev").
 * Anything that fails here is a malformed batch (422), never mistaken for
 * a business conflict or a credential problem. group_id is optional: ops
 * that share one are applied together or not at all (SyncPushController).
 * Whether the entity is one
 * the server syncs is not shape: SyncOpApplier refuses an unknown one for
 * that op alone.
 */
class PushSyncOpsRequest extends FormRequest
{
    public const MAX_OPS = 500;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'ops' => ['required', 'array', 'min:1', 'max:'.self::MAX_OPS],
            'ops.*.op_id' => ['required', 'uuid'],
            // Any table name: an entity the server does not sync is refused
            // per op by SyncOpApplier (unknown_entity), so one stray op never
            // fails the rest of its batch.
            'ops.*.entity' => ['required', 'string', 'max:64'],
            'ops.*.entity_id' => ['required', 'uuid'],
            'ops.*.action' => ['required', 'string', 'in:create,update,delete'],
            'ops.*.payload' => ['required_unless:ops.*.action,delete', 'nullable', 'array'],
            'ops.*.created_at' => ['required', 'date'],
            'ops.*.base_rev' => ['prohibited_if:ops.*.action,create', 'required_if:ops.*.action,update,delete', 'integer', 'min:1'],
            'ops.*.group_id' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['ops.max' => 'A sync push may contain at most '.self::MAX_OPS.' operations.'];
    }
}
