<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;
use Tests\Support\TenantBoundary;

/**
 * A users row belongs to one organization (users.org_id). Adding a person in
 * clinic A (POST /api/staff) looks their phone up among A's users only: a
 * phone clinic B knows is handled exactly like a new phone, B's row is never
 * touched or named, and A can neither read nor change B's person. A person
 * who works in both clinics is one user in each.
 */
function staffBody(string $phone, array $overrides = []): array
{
    return [
        'membership_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'display_name' => 'اسم آخر',
        'phone' => $phone, 'role' => 'assistant', 'location_scope' => 'all', 'practitioner_scope' => 'all',
        'practitioner_id' => null, 'pin_hash' => str_repeat('ab', 32), 'pin_salt' => str_repeat('cd', 16), 'locations' => [], 'practitioners' => [],
        ...$overrides,
    ];
}

/** The response's shape: every key path, values left out. */
function responseShape(mixed $value, string $prefix = ''): array
{
    if (! is_array($value)) {
        return [$prefix];
    }
    $paths = [$prefix.(array_is_list($value) ? '[]' : '{}')];
    foreach ($value as $key => $item) {
        array_push($paths, ...responseShape($item, $prefix.'.'.(is_int($key) ? '#' : $key)));
    }
    sort($paths);

    return $paths;
}

test('POST /api/staff with a phone another clinic knows answers exactly as for a new phone, with a new user of the caller\'s clinic', function (bool $enforced) {
    $b = TenantBoundary::otherOrg();
    $a = TenantBoundary::callerOrg($enforced);
    $knownPhone = '+2010'.random_int(10000000, 99999999);
    $bUser = $this->fx()->table('memberships')->where('id', $b['ownerId'])->value('user_id');
    $this->fx()->table('users')->where('id', $bUser)->update(['phone' => $knownPhone, 'email' => 'b@example.com']);
    $before = (array) $this->fx()->table('users')->where('id', $bUser)->first();

    $known = staffBody($knownPhone);
    $knownResponse = IdentityHarness::send($a['org'], 'POST', '/api/staff', $known, $a['ownerCredential']);
    $this->adoptAddedStaff($known['membership_id'], $known['user_id']);
    $fresh = staffBody('+2011'.random_int(10000000, 99999999));
    $freshResponse = IdentityHarness::send($a['org'], 'POST', '/api/staff', $fresh, $a['ownerCredential']);
    $this->adoptAddedStaff($fresh['membership_id'], $fresh['user_id']);

    // Same status, same shape, and the user id is the one the caller sent: nothing about B's person.
    expect([$knownResponse->status(), $freshResponse->status()])->toBe([201, 201]);
    expect(responseShape($knownResponse->json()))->toBe(responseShape($freshResponse->json()));
    expect($knownResponse->json('membership.user_id'))->toBe($known['user_id'])->not->toBe($bUser);
    expect($freshResponse->json('membership.user_id'))->toBe($fresh['user_id']);
    expect(TenantBoundary::json($knownResponse))->not->toContain($bUser);

    // A new user of A's clinic; B's row is exactly as it was.
    expect((array) $this->fx()->table('users')->where('id', $known['user_id'])->first(['org_id', 'phone', 'full_name', 'email']))
        ->toBe(['org_id' => $a['org']['orgId'], 'phone' => $knownPhone, 'full_name' => 'اسم آخر', 'email' => null]);
    expect((array) $this->fx()->table('users')->where('id', $bUser)->first())->toBe($before);
})->with(['legacy' => false, 'enforced' => true]);

test('clinic A cannot read or change clinic B\'s person, nor its own users rows, as clintra_app', function () {
    $b = TenantBoundary::otherOrg();
    $a = TenantBoundary::callerOrg(false);
    $bUser = $this->fx()->table('memberships')->where('id', $b['ownerId'])->value('user_id');
    $phone = $this->fx()->table('users')->where('id', $bUser)->value('phone');
    // The same person in A, with the same phone: one user of A's own.
    $aUser = $this->makeUser('same person', $a['org']['orgId']);
    $this->fx()->table('users')->where('id', $aUser)->update(['phone' => $phone]);
    $this->makeMembership($aUser, $a['org']['orgId']);
    $owner = $a['org']['ownerId'];
    $ownerUser = $this->fx()->table('memberships')->where('id', $owner)->value('user_id');
    $before = $this->fx()->table('users')->whereIn('id', [$bUser, $aUser])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

    $read = $this->withMembership($this->asApp(), $owner, fn ($db) => [
        'by id' => $db->table('users')->where('id', $bUser)->count(),
        'by phone' => $db->table('users')->where('phone', $phone)->pluck('id')->all(),
    ]);
    expect($read)->toBe(['by id' => 0, 'by phone' => [$aUser]]);

    $attempts = [];
    foreach (['B\'s person' => $bUser, 'A\'s own' => $aUser] as $name => $userId) {
        foreach ([
            'update full_name' => fn ($db) => $db->table('users')->where('id', $userId)->update(['full_name' => 'renamed by A']),
            'update is_active' => fn ($db) => $db->table('users')->where('id', $userId)->update(['is_active' => false]),
            'update phone' => fn ($db) => $db->table('users')->where('id', $userId)->update(['phone' => '+201000000000']),
            'delete' => fn ($db) => $db->table('users')->where('id', $userId)->delete(),
        ] as $what => $write) {
            try {
                $attempts[$name.' '.$what] = $this->withMembership($this->asApp(), $owner, $write) === 0 ? 'no row' : 'changed';
            } catch (QueryException $e) {
                $attempts[$name.' '.$what] = $e->getCode();
            }
        }
    }
    expect(array_filter($attempts, fn ($r) => $r !== '42501'))->toBe([]);

    // Nor can A point a membership of its own at B's person: clintra_app may
    // not change a membership's user at all (before the foreign key to the
    // user's organization would refuse it).
    try {
        $repointed = $this->withMembership($this->asApp(), $owner,
            fn ($db) => $db->table('memberships')->where('id', $owner)->update(['user_id' => $bUser]));
    } catch (QueryException $e) {
        $repointed = $e->getCode();
    }
    expect($repointed)->toBe('42501');
    expect($this->fx()->table('memberships')->where('id', $owner)->value('user_id'))->toBe($ownerUser);
    expect($this->fx()->table('users')->whereIn('id', [$bUser, $aUser])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all())->toBe($before);
});

test('a person who works in two clinics is a user of each and works in both', function (bool $enforced) {
    $b = IdentityHarness::org(enforced: $enforced);
    $a = TenantBoundary::callerOrg($enforced);
    $body = staffBody($b['ownerPhone'], ['display_name' => 'منى']);

    $response = IdentityHarness::send($a['org'], 'POST', '/api/staff', $body, $a['ownerCredential']);
    $this->adoptAddedStaff($body['membership_id'], $body['user_id']);
    $response->assertCreated();

    // One user per clinic, each named only by its own clinic's membership.
    $users = $this->fx()->table('users')->where('phone', $b['ownerPhone'])->orderBy('org_id')->get(['id', 'org_id'])
        ->map(fn ($r) => (array) $r)->keyBy('org_id')->all();
    expect(array_keys($users))->toEqualCanonicalizing([$a['org']['orgId'], $b['orgId']]);
    expect($users[$a['org']['orgId']]['id'])->toBe($body['user_id']);
    expect($users[$b['orgId']]['id'])->toBe($b['ownerUserId']);
    expect($this->fx()->table('memberships')->where('id', $body['membership_id'])->value('user_id'))->toBe($body['user_id']);
    expect($this->fx()->table('memberships')->where('id', $b['ownerId'])->value('user_id'))->toBe($b['ownerUserId']);

    // In A the person is A's member, and A's bootstrap hands out A's user only.
    $member = IdentityHarness::credential($a['org'], $body['membership_id']);
    IdentityHarness::send($a['org'], 'GET', '/api/sync/pull?cursor=0', [], $enforced ? $member : null)->assertOk();
    // In B, as B's owner, unchanged.
    IdentityHarness::send($b, 'GET', '/api/sync/pull?cursor=0', [], $enforced ? IdentityHarness::credential($b, $b['ownerId']) : null)->assertOk();
    $visible = fn (string $membership) => $this->withMembership($this->asApp(), $membership, fn ($db) => $db->table('users')->where('phone', $b['ownerPhone'])->pluck('id')->all());
    expect($visible($body['membership_id']))->toBe([$body['user_id']]);
    expect($visible($b['ownerId']))->toBe([$b['ownerUserId']]);

    // Adding the same phone to A again is refused: it is already A's member.
    $again = staffBody($b['ownerPhone']);
    $refused = IdentityHarness::send($a['org'], 'POST', '/api/staff', $again, $a['ownerCredential']);
    $this->adoptAddedStaff($again['membership_id'], $again['user_id']);
    expect($refused->status())->not->toBe(201);
    expect($this->fx()->table('users')->where('phone', $b['ownerPhone'])->count())->toBe(2);
})->with(['legacy' => false, 'enforced' => true]);

test('sync push never writes users', function () {
    $a = TenantBoundary::callerOrg(false);
    $ownUser = $this->fx()->table('memberships')->where('id', $a['org']['ownerId'])->value('user_id');

    $result = TenantBoundary::push($a['org'], null, TenantBoundary::op('users', 'update', ['full_name' => 'renamed'], $ownUser, 1));

    expect($result)->toMatchArray(['status' => 'rejected', 'reason' => 'unknown_entity']);
});
