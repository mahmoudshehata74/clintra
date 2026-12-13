<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;
use Tests\Support\TenantBoundary;

/**
 * A person who works in two clinics has one users row. Adding them in
 * clinic A (POST /api/staff with their phone) changes nothing of that row,
 * and nothing the API runs as clintra_app writes users at all: a users row
 * shared with another organization cannot be changed from A.
 */
test('POST /api/staff with the phone of another clinic\'s member leaves the shared users row as it was', function (bool $enforced) {
    $b = TenantBoundary::otherOrg();
    $a = TenantBoundary::callerOrg($enforced);
    $phone = '+2010'.random_int(10000000, 99999999);
    $sharedUser = $this->fx()->table('memberships')->where('id', $b['ownerId'])->value('user_id');
    $this->fx()->table('users')->where('id', $sharedUser)->update(['phone' => $phone, 'email' => 'b@example.com']);
    $before = (array) $this->fx()->table('users')->where('id', $sharedUser)->first();
    $body = [
        'membership_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'display_name' => 'اسم آخر',
        'phone' => $phone, 'role' => 'assistant', 'location_scope' => 'all', 'practitioner_scope' => 'all',
        'practitioner_id' => null, 'pin_hash' => str_repeat('ab', 32), 'pin_salt' => str_repeat('cd', 16), 'locations' => [], 'practitioners' => [],
    ];

    $response = IdentityHarness::send($a['org'], 'POST', '/api/staff', $body, $a['ownerCredential']);
    $this->adoptAddedStaff($body['membership_id']);

    $response->assertCreated();
    expect((array) $this->fx()->table('users')->where('id', $sharedUser)->first())->toBe($before);
})->with(['legacy' => false, 'enforced' => true]);

test('clintra_app cannot change a users row, shared with another organization or not', function () {
    $b = TenantBoundary::otherOrg();
    $a = TenantBoundary::callerOrg(false);
    $sharedUser = $this->fx()->table('memberships')->where('id', $b['ownerId'])->value('user_id');
    // A's own membership for the same person, as add_staff_member links it.
    $this->makeMembership($sharedUser, $a['org']['orgId'], ['role' => 'assistant']);
    $ownUser = $this->fx()->table('memberships')->where('id', $a['org']['ownerId'])->value('user_id');
    $before = $this->fx()->table('users')->whereIn('id', [$sharedUser, $ownUser])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

    $attempts = [];
    foreach (['shared' => $sharedUser, 'own' => $ownUser] as $name => $userId) {
        foreach ([
            'update full_name' => fn ($db) => $db->table('users')->where('id', $userId)->update(['full_name' => 'renamed by A']),
            'update is_active' => fn ($db) => $db->table('users')->where('id', $userId)->update(['is_active' => false]),
            'update phone' => fn ($db) => $db->table('users')->where('id', $userId)->update(['phone' => '+201000000000']),
        ] as $what => $write) {
            try {
                $changed = $this->withMembership($this->asApp(), $a['org']['ownerId'], $write);
                $attempts[$name.' '.$what] = $changed === 0 ? 'no row' : 'changed';
            } catch (QueryException $e) {
                $attempts[$name.' '.$what] = $e->getCode();
            }
        }
    }

    expect(array_filter($attempts, fn ($r) => $r !== '42501'))->toBe([]);
    expect($this->fx()->table('users')->whereIn('id', [$sharedUser, $ownUser])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all())->toBe($before);
});

test('sync push never writes users', function () {
    $a = TenantBoundary::callerOrg(false);
    $ownUser = $this->fx()->table('memberships')->where('id', $a['org']['ownerId'])->value('user_id');

    $result = TenantBoundary::push($a['org'], null, TenantBoundary::op('users', 'update', ['full_name' => 'renamed'], $ownUser, 1));

    expect($result)->toMatchArray(['status' => 'rejected', 'reason' => 'unknown_entity']);
});
