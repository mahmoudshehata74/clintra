<?php

use Illuminate\Support\Str;
use App\Models\Device;
use App\Http\Requests\PushSyncOpsRequest;

/**
 * POST /api/sync/push — see App\Http\Controllers\SyncPushController and
 * App\Support\Sync\SyncOpApplier for the implementation, and
 * docs/sync-plan.md's decisions for the rules being tested.
 */
function pushOps(string $token, array $ops)
{
    return test()->withToken($token)->postJson('/api/sync/push', ['ops' => $ops]);
}

/**
 * @return array{op_id: string, entity: string, entity_id: string, action: string, payload: ?array, created_at: string, base_rev?: int}
 */
function patientOp(string $orgId, array $overrides = []): array
{
    $entityId = $overrides['entity_id'] ?? (string) Str::uuid();
    $action = $overrides['action'] ?? 'create';

    $op = [
        'op_id' => $overrides['op_id'] ?? (string) Str::uuid(),
        'entity' => 'patients',
        'entity_id' => $entityId,
        'action' => $action,
        'payload' => $overrides['payload'] ?? [
            'id' => $entityId,
            'org_id' => $orgId,
            'full_name' => 'مريض اختبار',
            'created_at' => now()->toIso8601String(),
        ],
        'created_at' => $overrides['created_at'] ?? now()->toIso8601String(),
    ];

    if ($action !== 'create') {
        $op['base_rev'] = $overrides['base_rev'] ?? 1;
    }

    return $op;
}

test('sync push accepts 500 operations and rejects 501 before applying any', function () {
    $credential = makeAuthenticatedDevice();
    $ops = array_map(fn () => patientOp($credential['orgId']), range(1, PushSyncOpsRequest::MAX_OPS));

    pushOps($credential['token'], $ops)->assertOk()->assertJsonCount(PushSyncOpsRequest::MAX_OPS, 'results');
    expect($this->fx()->table('patients')->whereIn('id', array_column($ops, 'entity_id'))->count())
        ->toBe(PushSyncOpsRequest::MAX_OPS);

    $overLimit = array_map(fn () => patientOp($credential['orgId']), range(1, PushSyncOpsRequest::MAX_OPS + 1));
    pushOps($credential['token'], $overLimit)->assertUnprocessable()
        ->assertJsonPath('errors.ops.0', 'A sync push may contain at most 500 operations.');
    expect($this->fx()->table('patients')->whereIn('id', array_column($overLimit, 'entity_id'))->count())->toBe(0);
    expect($this->fx()->table('sync_ledger')->whereIn('op_id', array_column($overLimit, 'op_id'))->count())->toBe(0);
    $ids = array_column($ops, 'entity_id');
    $this->fx()->table('audit_log')->whereIn('entity_id', $ids)->delete();
    $this->fx()->table('sync_ledger')->whereIn('op_id', array_column($ops, 'op_id'))->delete();
    $this->fx()->table('patients')->whereIn('id', $ids)->delete();
});

/**
 * @return array{op_id: string, entity: string, entity_id: string, action: string, payload: ?array, created_at: string}
 */
function dayStateOp(string $practitionerId, string $locationId, string $date, array $overrides = []): array
{
    $entityId = $overrides['entity_id'] ?? (string) Str::uuid();

    return [
        'op_id' => $overrides['op_id'] ?? (string) Str::uuid(),
        'entity' => 'day_state',
        'entity_id' => $entityId,
        'action' => 'create',
        'payload' => $overrides['payload'] ?? [
            'id' => $entityId,
            'practitioner_id' => $practitionerId,
            'location_id' => $locationId,
            'date' => $date,
            'delay_minutes' => $overrides['delay_minutes'] ?? 0,
            'is_closed' => false,
        ],
        'created_at' => $overrides['created_at'] ?? now()->toIso8601String(),
    ];
}

test('membership sync refuses unsafe PIN changes and accepts a complete non-null replacement', function (string $case, array $beforePin, array $change, bool $accepted) {
    $orgId = $this->makeOrganization();
    $locationId = $this->makeLocation($orgId);
    $membershipId = $this->makeMembership($this->makeUser(), $orgId, ['role' => 'owner', ...$beforePin]);
    $deviceId = $this->makeDevice($orgId, $locationId, $membershipId);
    $token = (new Device(['id' => $deviceId]))->createToken('pin-test', ['membership:'.$membershipId])->plainTextToken;
    $credential = compact('orgId', 'locationId', 'membershipId', 'deviceId', 'token');
    $op = [
        'op_id' => (string) Str::uuid(), 'entity' => 'memberships',
        'entity_id' => $credential['membershipId'], 'action' => 'update',
        'payload' => $change, 'created_at' => now()->toIso8601String(), 'base_rev' => 1,
    ];

    $response = pushOps($credential['token'], [$op])->assertOk();
    $response->assertJsonPath('results.0.status', $accepted ? 'accepted' : 'rejected');
    if ($accepted) {
        expect($this->fx()->table('memberships')->where('id', $credential['membershipId'])->value('pin_hash'))
            ->toBe($change['pin_hash']);
        $this->fx()->table('audit_log')->where('entity_id', $credential['membershipId'])->delete();
        $this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->delete();
    } else {
        $response->assertJsonPath('results.0.reason', 'pin_change_not_allowed');
        expect($this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->exists())->toBeFalse();
    }
})->with([
    'non-null pair to null' => ['clear', ['pin_hash' => str_repeat('a', 64), 'pin_salt' => str_repeat('b', 32)],
        ['pin_hash' => null, 'pin_salt' => null], false],
    'first PIN via sync' => ['first', ['pin_hash' => null, 'pin_salt' => null],
        ['pin_hash' => str_repeat('c', 64), 'pin_salt' => str_repeat('d', 32)], false],
    'only hash changed' => ['partial', ['pin_hash' => str_repeat('a', 64), 'pin_salt' => str_repeat('b', 32)],
        ['pin_hash' => str_repeat('c', 64)], false],
    'ordinary PIN change' => ['replace', ['pin_hash' => str_repeat('a', 64), 'pin_salt' => str_repeat('b', 32)],
        ['pin_hash' => str_repeat('c', 64), 'pin_salt' => str_repeat('d', 32)], true],
]);

test('sync refuses reactivating a membership whose doctor is already linked', function () {
    $credential = makeAuthenticatedDevice();
    $doctor = $this->makePractitioner($credential['orgId'], $this->makeSpecialtyTemplate(null));
    $this->makeMembership($this->makeUser(), $credential['orgId'],
        ['role' => 'practitioner', 'practitioner_scope' => 'self', 'practitioner_id' => $doctor]);
    $inactive = $this->makeMembership($this->makeUser(), $credential['orgId'],
        ['role' => 'practitioner', 'practitioner_scope' => 'self', 'practitioner_id' => $doctor, 'is_active' => false]);
    $op = ['op_id' => (string) Str::uuid(), 'entity' => 'memberships', 'entity_id' => $inactive,
        'action' => 'update', 'payload' => ['is_active' => true],
        'created_at' => now()->toIso8601String(), 'base_rev' => 1];

    pushOps($credential['token'], [$op])->assertOk()->assertJsonPath('results.0.status', 'rejected')
        ->assertJsonPath('results.0.reason', 'doctor_taken');
    expect($this->fx()->table('memberships')->where('id', $inactive)->value('is_active'))->toBeFalse();
    expect($this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->exists())->toBeFalse();
});

test('sync refuses creating a membership for a doctor already linked', function () {
    $credential = makeAuthenticatedDevice();
    $doctor = $this->makePractitioner($credential['orgId'], $this->makeSpecialtyTemplate(null));
    $this->makeMembership($this->makeUser(), $credential['orgId'],
        ['role' => 'practitioner', 'practitioner_scope' => 'self', 'practitioner_id' => $doctor]);
    $member = (string) Str::uuid();
    $user = $this->makeUser();
    $op = ['op_id' => (string) Str::uuid(), 'entity' => 'memberships', 'entity_id' => $member,
        'action' => 'create', 'payload' => ['id' => $member, 'user_id' => $user,
            'org_id' => $credential['orgId'], 'role' => 'practitioner', 'location_scope' => 'all',
            'practitioner_scope' => 'self', 'practitioner_id' => $doctor,
            'pin_hash' => str_repeat('a', 64), 'pin_salt' => str_repeat('b', 32),
            'is_active' => true, 'display_name' => 'د. تاني'],
        'created_at' => now()->toIso8601String()];

    pushOps($credential['token'], [$op])->assertOk()->assertJsonPath('results.0.status', 'rejected')
        ->assertJsonPath('results.0.reason', 'doctor_taken');
    expect($this->fx()->table('memberships')->where('id', $member)->exists())->toBeFalse();
});

test('an accepted op bumps rev and writes a ledger row and an audit row', function () {
    $credential = makeAuthenticatedDevice();
    $op = patientOp($credential['orgId']);

    $response = pushOps($credential['token'], [$op]);

    $response->assertOk();
    $response->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'accepted', 'rev' => 1]]]);

    $ledgerRow = $this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->first();
    expect($ledgerRow)->not->toBeNull();
    expect($ledgerRow->rev)->toBe(1);
    expect($ledgerRow->entity)->toBe('patients');
    expect($ledgerRow->entity_id)->toBe($op['entity_id']);
    expect($ledgerRow->actor_membership_id)->toBe($credential['membershipId']);
    expect($ledgerRow->device_id)->toBe($credential['deviceId']);

    $auditRow = $this->fx()->table('audit_log')->where('entity_id', $op['entity_id'])->first();
    expect($auditRow)->not->toBeNull();
    expect($auditRow->entity)->toBe('patients');
    expect($auditRow->action)->toBe('create');
    expect($auditRow->actor_membership_id)->toBe($credential['membershipId']);

    $patientRow = $this->fx()->table('patients')->where('id', $op['entity_id'])->first();
    expect($patientRow->rev)->toBe(1);

    $this->fx()->table('audit_log')->where('entity_id', $op['entity_id'])->delete();
    $this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->delete();
    $this->fx()->table('patients')->where('id', $op['entity_id'])->delete();
});

test('a replayed op_id returns duplicate and does not double-apply', function () {
    $credential = makeAuthenticatedDevice();
    $op = patientOp($credential['orgId']);

    pushOps($credential['token'], [$op])->assertOk();
    $response = pushOps($credential['token'], [$op]);

    $response->assertOk();
    $response->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'duplicate']]]);

    expect($this->fx()->table('patients')->where('id', $op['entity_id'])->count())->toBe(1);
    expect($this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->count())->toBe(1);

    $this->fx()->table('audit_log')->where('entity_id', $op['entity_id'])->delete();
    $this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->delete();
    $this->fx()->table('patients')->where('id', $op['entity_id'])->delete();
});

test('an applied op_id resent with different content is op_id_reused, never duplicate', function (string $field) {
    $credential = makeAuthenticatedDevice();
    $create = patientOp($credential['orgId']);
    pushOps($credential['token'], [$create])->assertOk();
    $update = patientOp($credential['orgId'], [
        'entity_id' => $create['entity_id'],
        'action' => 'update',
        'base_rev' => 1,
        'payload' => [...$create['payload'], 'full_name' => 'اسم معدل'],
    ]);
    pushOps($credential['token'], [$update])->assertOk()
        ->assertJson(['results' => [['op_id' => $update['op_id'], 'status' => 'accepted', 'rev' => 2]]]);
    $otherId = (string) Str::uuid();

    $reused = match ($field) {
        'entity' => [...$update, 'entity' => 'visits'],
        'entity_id' => [...$update, 'entity_id' => $otherId, 'payload' => [...$update['payload'], 'id' => $otherId]],
        'action' => [...$update, 'action' => 'delete'],
        'payload' => [...$update, 'payload' => [...$update['payload'], 'full_name' => 'اسم تالت']],
        'base_rev' => [...$update, 'base_rev' => 2],
    };

    pushOps($credential['token'], [$reused])->assertOk()
        ->assertJson(['results' => [['op_id' => $update['op_id'], 'status' => 'rejected', 'reason' => 'op_id_reused']]]);

    $row = $this->fx()->table('patients')->where('id', $create['entity_id'])->first();
    expect($row->full_name)->toBe('اسم معدل');
    expect($row->rev)->toBe(2);
    expect($this->fx()->table('patients')->where('id', $otherId)->exists())->toBeFalse();
    expect($this->fx()->table('sync_ledger')->where('op_id', $update['op_id'])->count())->toBe(1);

    $this->fx()->table('audit_log')->where('entity_id', $create['entity_id'])->delete();
    $this->fx()->table('sync_ledger')->where('entity_id', $create['entity_id'])->delete();
    $this->fx()->table('patients')->where('id', $create['entity_id'])->delete();
})->with(['entity', 'entity_id', 'action', 'payload', 'base_rev']);

test('an identical resend of an applied update or delete stays duplicate', function () {
    $credential = makeAuthenticatedDevice();
    $create = patientOp($credential['orgId']);
    $update = patientOp($credential['orgId'], [
        'entity_id' => $create['entity_id'],
        'action' => 'update',
        'base_rev' => 1,
        'payload' => [...$create['payload'], 'full_name' => 'اسم معدل'],
    ]);
    $delete = patientOp($credential['orgId'], ['entity_id' => $create['entity_id'], 'action' => 'delete', 'base_rev' => 2, 'payload' => null]);
    pushOps($credential['token'], [$create, $update, $delete])->assertOk();

    pushOps($credential['token'], [$create, $update, $delete])->assertOk()->assertJson(['results' => [
        ['op_id' => $create['op_id'], 'status' => 'duplicate'],
        ['op_id' => $update['op_id'], 'status' => 'duplicate'],
        ['op_id' => $delete['op_id'], 'status' => 'duplicate'],
    ]]);

    expect($this->fx()->table('patients')->where('id', $create['entity_id'])->exists())->toBeFalse();
    expect($this->fx()->table('sync_ledger')->where('entity_id', $create['entity_id'])->count())->toBe(3);

    $this->fx()->table('audit_log')->where('entity_id', $create['entity_id'])->delete();
    $this->fx()->table('sync_ledger')->where('entity_id', $create['entity_id'])->delete();
});

test('a stale base_rev is rejected and the row is unchanged', function () {
    $credential = makeAuthenticatedDevice();
    $createOp = patientOp($credential['orgId']);
    pushOps($credential['token'], [$createOp])->assertOk();

    $staleUpdate = patientOp($credential['orgId'], [
        'entity_id' => $createOp['entity_id'],
        'action' => 'update',
        'base_rev' => 99,
        // The stored created_at: a different one (fixed, 000088) would be refused before the rev check.
        'payload' => ['id' => $createOp['entity_id'], 'org_id' => $credential['orgId'], 'full_name' => 'اسم معدل', 'created_at' => $createOp['payload']['created_at']],
    ]);

    $response = pushOps($credential['token'], [$staleUpdate]);

    $response->assertOk();
    $response->assertJson(['results' => [['op_id' => $staleUpdate['op_id'], 'status' => 'rejected', 'reason' => 'conflict_stale_rev']]]);

    $row = $this->fx()->table('patients')->where('id', $createOp['entity_id'])->first();
    expect($row->full_name)->toBe('مريض اختبار');
    expect($row->rev)->toBe(1);

    $this->fx()->table('audit_log')->where('entity_id', $createOp['entity_id'])->delete();
    $this->fx()->table('sync_ledger')->where('op_id', $createOp['op_id'])->delete();
    $this->fx()->table('patients')->where('id', $createOp['entity_id'])->delete();
});

/**
 * The sync endpoint never mutates a row it wasn't given (see
 * api/docs/rls.md's "The sync push endpoint is accept-or-reject only").
 * Two ops for the same slot always resolve by arrival order, never by
 * created_at — even when the second op's created_at is chronologically
 * older, it still loses, because winning would mean rewriting the first
 * op's already-accepted row on the server's own initiative. This is a
 * deliberate, accepted departure from the brief's literal "chronologically
 * older wins" — see docs/sync-plan.md's Q4/Q5 for the exact scenario it
 * costs and why.
 */
test('two ops for the same slot: whichever arrives first keeps it, even if the second op is chronologically older', function () {
    $credential = makeAuthenticatedDevice();
    $specialtyId = $this->makeSpecialtyTemplate(null);
    $practitionerId = $this->makePractitioner($credential['orgId'], $specialtyId);
    $date = now()->addDays(5)->toDateString();

    $older = now()->subMinutes(10)->toIso8601String();
    $newer = now()->subMinute()->toIso8601String();

    // Arrives first, but is chronologically NEWER.
    $firstToArrive = dayStateOp($practitionerId, $credential['locationId'], $date, ['created_at' => $newer, 'delay_minutes' => 15]);
    // Arrives second, and is chronologically OLDER — must still lose.
    $secondToArrive = dayStateOp($practitionerId, $credential['locationId'], $date, ['created_at' => $older, 'delay_minutes' => 5]);

    pushOps($credential['token'], [$firstToArrive])->assertOk();
    $secondResponse = pushOps($credential['token'], [$secondToArrive]);

    $secondResponse->assertOk();
    $secondResponse->assertJson(['results' => [['op_id' => $secondToArrive['op_id'], 'status' => 'rejected', 'reason' => 'conflict_slot_taken']]]);

    // The first op's row is untouched — never modified, never deleted.
    $row = $this->fx()->table('day_state')
        ->where('practitioner_id', $practitionerId)
        ->where('location_id', $credential['locationId'])
        ->where('date', $date)
        ->first();
    expect($row->id)->toBe($firstToArrive['entity_id']);
    expect($row->delay_minutes)->toBe(15);
    expect($row->rev)->toBe(1);
    expect($this->fx()->table('day_state')->where('id', $secondToArrive['entity_id'])->exists())->toBeFalse();

    $this->fx()->table('audit_log')->where('entity_id', $firstToArrive['entity_id'])->delete();
    $this->fx()->table('sync_ledger')->where('op_id', $firstToArrive['op_id'])->delete();
    $this->fx()->table('day_state')->where('id', $firstToArrive['entity_id'])->delete();
});

test('a push op targeting a closed day returns a clean rejection, not a 500', function () {
    $credential = makeAuthenticatedDevice();
    $specialtyId = $this->makeSpecialtyTemplate(null);
    $practitionerId = $this->makePractitioner($credential['orgId'], $specialtyId);
    $date = now()->addDays(5)->toDateString();
    $dayStateId = $this->makeDayState($practitionerId, $credential['locationId'], $date, ['is_closed' => true]);

    $op = [
        'op_id' => (string) Str::uuid(),
        'entity' => 'day_state',
        'entity_id' => $dayStateId,
        'action' => 'update',
        'payload' => [
            'id' => $dayStateId,
            'practitioner_id' => $practitionerId,
            'location_id' => $credential['locationId'],
            'date' => $date,
            'delay_minutes' => 20,
            'is_closed' => true,
        ],
        'created_at' => now()->toIso8601String(),
        'base_rev' => 1,
    ];

    $response = pushOps($credential['token'], [$op]);

    $response->assertOk();
    $response->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'rejected', 'reason' => 'conflict_day_closed']]]);

    $body = $response->getContent();
    expect($body)->not->toMatch('/SQLSTATE/');
    expect($body)->not->toContain('pgsql');

    expect($this->fx()->table('day_state')->where('id', $dayStateId)->value('delay_minutes'))->toBe(0);

    $this->asOwner()->statement('ALTER TABLE day_state DISABLE TRIGGER day_state_immutable_when_closed');
    $this->fx()->table('day_state')->where('id', $dayStateId)->delete();
    $this->asOwner()->statement('ALTER TABLE day_state ENABLE TRIGGER day_state_immutable_when_closed');
});

test('a future-dated created_at on a slot op returns failed', function () {
    $credential = makeAuthenticatedDevice();
    $specialtyId = $this->makeSpecialtyTemplate(null);
    $practitionerId = $this->makePractitioner($credential['orgId'], $specialtyId);

    $op = dayStateOp($practitionerId, $credential['locationId'], now()->addDays(5)->toDateString(), [
        'created_at' => now()->addHour()->toIso8601String(),
    ]);

    $response = pushOps($credential['token'], [$op]);

    $response->assertOk();
    $response->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'failed', 'reason' => 'future_dated_created_at']]]);
    expect($this->fx()->table('day_state')->where('id', $op['entity_id'])->exists())->toBeFalse();
});

test('a created_at outside the 60-day window on a slot op returns failed', function () {
    $credential = makeAuthenticatedDevice();
    $specialtyId = $this->makeSpecialtyTemplate(null);
    $practitionerId = $this->makePractitioner($credential['orgId'], $specialtyId);

    $op = dayStateOp($practitionerId, $credential['locationId'], now()->addDays(5)->toDateString(), [
        'created_at' => now()->subDays(61)->toIso8601String(),
    ]);

    $response = pushOps($credential['token'], [$op]);

    $response->assertOk();
    $response->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'failed', 'reason' => 'created_at_outside_window']]]);

    $device = $this->fx()->table('device')->where('id', $credential['deviceId'])->first();
    expect($device->clock_skew_ms)->not->toBeNull();
});

test('an op after a failed op on the same entity_id returns blocked; a different entity is still attempted', function () {
    $credential = makeAuthenticatedDevice();
    $createOp = patientOp($credential['orgId']);
    pushOps($credential['token'], [$createOp])->assertOk();

    $staleUpdate = patientOp($credential['orgId'], [
        'entity_id' => $createOp['entity_id'],
        'action' => 'update',
        'base_rev' => 99,
    ]);
    $laterSameEntity = patientOp($credential['orgId'], [
        'entity_id' => $createOp['entity_id'],
        'action' => 'update',
        'base_rev' => 1,
    ]);
    $otherEntity = patientOp($credential['orgId']);

    $response = pushOps($credential['token'], [$staleUpdate, $laterSameEntity, $otherEntity]);

    $response->assertOk();
    $results = collect($response->json('results'))->keyBy('op_id');
    expect($results[$staleUpdate['op_id']]['status'])->toBe('rejected');
    expect($results[$laterSameEntity['op_id']]['status'])->toBe('blocked');
    expect($results[$otherEntity['op_id']]['status'])->toBe('accepted');

    $this->fx()->table('audit_log')->whereIn('entity_id', [$createOp['entity_id'], $otherEntity['entity_id']])->delete();
    $this->fx()->table('sync_ledger')->whereIn('op_id', [$createOp['op_id'], $otherEntity['op_id']])->delete();
    $this->fx()->table('patients')->whereIn('id', [$createOp['entity_id'], $otherEntity['entity_id']])->delete();
});

test('a payload naming another org is rejected and writes nothing', function () {
    $credential = makeAuthenticatedDevice();
    $otherOrgId = $this->makeOrganization('sync-push-other-org');

    $op = patientOp($credential['orgId'], [
        'payload' => [
            'id' => null, // filled below
            'org_id' => $otherOrgId,
            'full_name' => 'محاولة تسلل',
            'created_at' => now()->toIso8601String(),
        ],
    ]);
    $op['payload']['id'] = $op['entity_id'];

    $response = pushOps($credential['token'], [$op]);

    $response->assertOk();
    $response->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'failed', 'reason' => 'org_mismatch']]]);
    expect($this->fx()->table('patients')->where('id', $op['entity_id'])->exists())->toBeFalse();
    expect($this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->exists())->toBeFalse();
});

test('audit rows are attributed to the token\'s membership even when the payload claims another', function () {
    $credential = makeAuthenticatedDevice();
    $otherUserId = $this->makeUser();
    $otherMembershipId = $this->makeMembership($otherUserId, $credential['orgId'], ['role' => 'assistant']);

    // patients has no actor column of its own, so use visits' created_by —
    // wired through membership_locations isn't needed here, only that the
    // payload's claimed actor differs from the token's real one.
    $specialtyId = $this->makeSpecialtyTemplate(null);
    $practitionerId = $this->makePractitioner($credential['orgId'], $specialtyId);
    $patientId = $this->makePatient($credential['orgId']);
    $visitId = (string) Str::uuid();

    $op = [
        'op_id' => (string) Str::uuid(),
        'entity' => 'visits',
        'entity_id' => $visitId,
        'action' => 'create',
        'payload' => [
            'id' => $visitId,
            'org_id' => $credential['orgId'],
            'location_id' => $credential['locationId'],
            'practitioner_id' => $practitionerId,
            'patient_id' => $patientId,
            'visit_date' => now()->addDay()->toDateString(),
            'position' => 1,
            'status' => 'booked',
            'is_overbooked' => false,
            'source' => 'walkin',
            'created_by' => $otherMembershipId,
            'created_at' => now()->toIso8601String(),
        ],
        'created_at' => now()->toIso8601String(),
    ];

    $response = pushOps($credential['token'], [$op]);

    $response->assertOk();
    $response->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'accepted']]]);

    // The visit's own actor column keeps the same-org claim (ActorAttributionTest);
    // the audit row is the token's.
    $visitRow = $this->fx()->table('visits')->where('id', $visitId)->first();
    expect($visitRow->created_by)->toBe($otherMembershipId);

    $auditRow = $this->fx()->table('audit_log')->where('entity_id', $visitId)->first();
    expect($auditRow->actor_membership_id)->toBe($credential['membershipId']);

    $this->fx()->table('audit_log')->where('entity_id', $visitId)->delete();
    $this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->delete();
    $this->fx()->table('visits')->where('id', $visitId)->delete();
});

test('no token is 401', function () {
    $op = patientOp((string) Str::uuid());

    $response = $this->postJson('/api/sync/push', ['ops' => [$op]]);

    $response->assertStatus(401);
    $response->assertJson(['error' => 'unauthenticated']);
});

test('a malformed batch is 422', function () {
    $credential = makeAuthenticatedDevice();

    $response = $this->withToken($credential['token'])->postJson('/api/sync/push', [
        'ops' => [['entity' => 'not_a_real_table', 'action' => 'sideways']],
    ]);

    $response->assertStatus(422);
});

test('no response body ever contains a SQLSTATE or query text for a clean conflict', function () {
    $credential = makeAuthenticatedDevice();

    // An update with no matching row at all (never created) — the
    // conflict path, resolved without an exception at all.
    $op = patientOp($credential['orgId'], ['action' => 'update', 'base_rev' => 1]);

    $response = pushOps($credential['token'], [$op]);

    $response->assertOk();
    $body = $response->getContent();
    expect($body)->not->toMatch('/SQLSTATE/');
    expect($body)->not->toContain('pgsql');
});

test('no response body ever contains a SQLSTATE or query text for a genuine database error', function () {
    $credential = makeAuthenticatedDevice();

    // A visit naming a patient_id that does not exist — a real foreign
    // key violation, an actual QueryException on the actual write, not
    // just a clean "0 rows affected." This is the scenario that used to
    // leak query text before ApplyMembership's own hardening pass found
    // the same failure mode for authentication (api/docs/rls.md).
    $visitId = (string) Str::uuid();
    $op = [
        'op_id' => (string) Str::uuid(),
        'entity' => 'visits',
        'entity_id' => $visitId,
        'action' => 'create',
        'payload' => [
            'id' => $visitId,
            'org_id' => $credential['orgId'],
            'location_id' => $credential['locationId'],
            'practitioner_id' => (string) Str::uuid(),
            'patient_id' => (string) Str::uuid(),
            'visit_date' => now()->addDay()->toDateString(),
            'position' => 1,
            'status' => 'booked',
            'is_overbooked' => false,
            'source' => 'walkin',
            'created_by' => $credential['membershipId'],
            'created_at' => now()->toIso8601String(),
        ],
        'created_at' => now()->toIso8601String(),
    ];

    $response = pushOps($credential['token'], [$op]);

    $response->assertOk();
    $response->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'failed', 'reason' => 'internal_error']]]);

    $body = $response->getContent();
    expect($body)->not->toMatch('/SQLSTATE/');
    expect($body)->not->toMatch('/violates foreign key/i');
    expect($body)->not->toContain('pgsql');
    expect($body)->not->toContain('insert into');

    expect($this->fx()->table('visits')->where('id', $visitId)->exists())->toBeFalse();
});

test('an op for an entity the server does not sync is rejected alone; the rest of the batch applies', function () {
    $credential = makeAuthenticatedDevice();
    $before = patientOp($credential['orgId']);
    $after = patientOp($credential['orgId']);
    $userId = (string) Str::uuid();
    // A device from before staff were added on the server queued a users row.
    $stray = [
        'op_id' => (string) Str::uuid(),
        'entity' => 'users',
        'entity_id' => $userId,
        'action' => 'create',
        'payload' => ['id' => $userId, 'full_name' => 'موظف', 'phone' => '+201099999999', 'email' => null, 'is_active' => true],
        'created_at' => now()->toIso8601String(),
    ];
    // A later op on the same entity_id is blocked, as after any rejection.
    $strayUpdate = array_merge($stray, ['op_id' => (string) Str::uuid(), 'action' => 'update', 'base_rev' => 1]);

    $response = pushOps($credential['token'], [$before, $stray, $after, $strayUpdate]);

    $response->assertOk();
    $response->assertExactJson(['results' => [
        ['op_id' => $before['op_id'], 'status' => 'accepted', 'rev' => 1],
        ['op_id' => $stray['op_id'], 'status' => 'rejected', 'reason' => 'unknown_entity'],
        ['op_id' => $after['op_id'], 'status' => 'accepted', 'rev' => 1],
        ['op_id' => $strayUpdate['op_id'], 'status' => 'blocked'],
    ]]);

    expect($this->fx()->table('users')->where('id', $userId)->exists())->toBeFalse();
    expect($this->fx()->table('sync_ledger')->where('entity_id', $userId)->exists())->toBeFalse();
    expect($this->fx()->table('audit_log')->where('entity_id', $userId)->exists())->toBeFalse();
    expect($this->fx()->table('patients')->whereIn('id', [$before['entity_id'], $after['entity_id']])->count())->toBe(2);

    foreach ([$before, $after] as $op) {
        $this->fx()->table('audit_log')->where('entity_id', $op['entity_id'])->delete();
        $this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->delete();
        $this->fx()->table('patients')->where('id', $op['entity_id'])->delete();
    }
});

test('an entity name that is not even a table is rejected per op, never queried', function () {
    $credential = makeAuthenticatedDevice();
    $op = [
        'op_id' => (string) Str::uuid(),
        'entity' => 'patients; drop table visits',
        'entity_id' => (string) Str::uuid(),
        'action' => 'delete',
        'created_at' => now()->toIso8601String(),
        'base_rev' => 1,
    ];

    $response = pushOps($credential['token'], [$op]);

    $response->assertOk();
    $response->assertExactJson(['results' => [['op_id' => $op['op_id'], 'status' => 'rejected', 'reason' => 'unknown_entity']]]);
});
