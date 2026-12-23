<?php

use Illuminate\Support\Str;

/**
 * Audit probe 3.3: a push group that reaches into another organization.
 * A group applies in one savepoint (SyncPushController::applyGroup); an op
 * on another organization's row is refused by RLS (or, for a payload naming
 * another org_id, by the applier), and with it the whole group: none of its
 * writes, ledger rows or audit rows stay, and the other organization's row
 * is untouched. The other probes of 3.3 are QueueReorderPushTest ("a group
 * whose later op is refused keeps none of its earlier, accepted writes") and
 * Identity/ProofTest ("a group is proven by one credential").
 */

test('a group mixing an own create and another organization\'s row is refused whole, in either order', function (bool $foreignFirst) {
    $credential = makeAuthenticatedDevice();
    $otherOrg = $this->makeOrganization('another clinic');
    $foreignPatient = $this->makePatient($otherOrg, 'مريض عيادة تانية');
    $foreignBefore = (array) $this->fx()->table('patients')->where('id', $foreignPatient)->first();
    $group = (string) Str::uuid();

    $own = [...patientOp($credential['orgId']), 'group_id' => $group];
    $foreign = [
        'op_id' => (string) Str::uuid(), 'entity' => 'patients', 'entity_id' => $foreignPatient, 'action' => 'update',
        'base_rev' => (int) $foreignBefore['rev'], 'group_id' => $group, 'created_at' => now()->toIso8601String(),
        'payload' => ['id' => $foreignPatient, 'org_id' => $otherOrg, 'full_name' => 'اتغيّر من عيادة تانية',
            'created_at' => $foreignBefore['created_at']],
    ];
    $ops = $foreignFirst ? [$foreign, $own] : [$own, $foreign];
    $this->cleanupFirst(function () use ($own, $ops) {
        test()->fx()->table('sync_ledger')->whereIn('op_id', array_column($ops, 'op_id'))->delete();
        test()->fx()->table('audit_log')->where('entity_id', $own['entity_id'])->delete();
        test()->fx()->table('patients')->where('id', $own['entity_id'])->delete();
    });

    $results = collect(pushOps($credential['token'], $ops)->assertOk()->json('results'))->keyBy('op_id');

    expect($results[$foreign['op_id']]['status'])->toBeIn(['rejected', 'failed']);
    expect($results[$own['op_id']])->toMatchArray(['status' => 'rejected', 'reason' => 'group_rejected']);
    // Nothing of the group stayed, and the other clinic's patient is as it was.
    expect($this->fx()->table('patients')->where('id', $own['entity_id'])->exists())->toBeFalse();
    expect((array) $this->fx()->table('patients')->where('id', $foreignPatient)->first())->toEqual($foreignBefore);
    expect($this->fx()->table('sync_ledger')->whereIn('op_id', array_column($ops, 'op_id'))->exists())->toBeFalse();
    expect($this->fx()->table('audit_log')->whereIn('entity_id', [$own['entity_id'], $foreignPatient])->exists())->toBeFalse();
})->with(['own op first' => [false], 'foreign op first' => [true]]);

test('a group naming another organization\'s id in an own create is refused whole', function () {
    $credential = makeAuthenticatedDevice();
    $otherOrg = $this->makeOrganization('another clinic');
    $group = (string) Str::uuid();
    $own = [...patientOp($credential['orgId']), 'group_id' => $group];
    $smuggled = [...patientOp($otherOrg), 'group_id' => $group];
    $this->cleanupFirst(function () use ($own, $smuggled) {
        test()->fx()->table('sync_ledger')->whereIn('op_id', [$own['op_id'], $smuggled['op_id']])->delete();
        test()->fx()->table('audit_log')->whereIn('entity_id', [$own['entity_id'], $smuggled['entity_id']])->delete();
        test()->fx()->table('patients')->whereIn('id', [$own['entity_id'], $smuggled['entity_id']])->delete();
    });

    $results = collect(pushOps($credential['token'], [$own, $smuggled])->assertOk()->json('results'))->keyBy('op_id');

    expect($results[$smuggled['op_id']]['status'])->toBeIn(['rejected', 'failed']);
    expect($results[$own['op_id']])->toMatchArray(['status' => 'rejected', 'reason' => 'group_rejected']);
    expect($this->fx()->table('patients')->whereIn('id', [$own['entity_id'], $smuggled['entity_id']])->exists())->toBeFalse();
});
