<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;
use Tests\Support\TenantBoundary;

/**
 * allowed_locations() / allowed_practitioners() and the doctor–branch links
 * at the SQL level, as clintra_app with app.membership_id set directly (no
 * HTTP middleware in front):
 * - every branch of both functions returns only branches and doctors of the
 *   membership's own organization, and nothing for an inactive membership or
 *   a disabled organization;
 * - payments, cash closes and day states follow, so a disabled organization's
 *   member reads none of them;
 * - practitioner_locations links a doctor and a branch of the same
 *   organization only, on both sides.
 */
dataset('scope shapes', [
    'listed' => ['listed', 'listed'],
    'self' => ['listed', 'self'],
    'all' => ['all', 'all'],
]);

/**
 * Organization A with one member of the given scope shape, linked to A's
 * branch and doctor and (listed/self) to B's, plus a payment, cash close
 * and day state of A's own branch today.
 *
 * @return array{a: array, b: array, member: string, practitionerId: string, own: array{payment: string, cash_close: string, day_state: string}}
 */
function scopeFunctionsFixture(string $locationScope, string $practitionerScope): array
{
    $t = test();
    $b = TenantBoundary::otherOrg();
    $a = TenantBoundary::callerOrg(false);
    $orgId = $a['org']['orgId'];
    $member = $t->makeMembership($t->makeUser('scoped'), $orgId, [
        'role' => 'assistant', 'location_scope' => $locationScope, 'practitioner_scope' => $practitionerScope,
        'practitioner_id' => $practitionerScope === 'self' ? $a['practitionerId'] : null,
    ]);
    $t->makeMembershipLocation($member, $a['org']['locationId']);
    TenantBoundary::linkPractitioner($member, $a['practitionerId']);
    TenantBoundary::foreignLinks($member, $b);

    $fx = $t->fx();
    $own = ['day_state' => $t->makeDayState($a['practitionerId'], $a['org']['locationId'], now()->toDateString())];
    $patient = $t->makePatient($orgId);
    $invoice = (string) Str::uuid();
    $fx->table('invoices')->insert(['id' => $invoice, 'org_id' => $orgId, 'location_id' => $a['org']['locationId'], 'number' => 1,
        'issued_year' => (int) now()->format('Y'), 'patient_id' => $patient, 'practitioner_id' => $a['practitionerId'], 'visit_id' => null,
        'total' => 100, 'paid' => 100, 'status' => 'paid', 'issued_at' => now()->toIso8601String(), 'series' => 1]);
    $own['payment'] = (string) Str::uuid();
    $fx->table('payments')->insert(['id' => $own['payment'], 'invoice_id' => $invoice, 'location_id' => $a['org']['locationId'],
        'amount' => 100, 'method' => 'cash', 'receipt_number' => '1-1', 'note' => null, 'after_close' => false,
        'created_by' => $a['org']['ownerId'], 'created_at' => now()->toIso8601String(), 'series' => 1]);
    $own['cash_close'] = (string) Str::uuid();
    $fx->table('cash_close')->insert(['id' => $own['cash_close'], 'location_id' => $a['org']['locationId'], 'date' => now()->toDateString(),
        'total_expected' => 100, 'total_collected' => 100, 'difference' => 0, 'difference_note' => null,
        'closed_by' => $a['org']['ownerId'], 'closed_at' => now()->toIso8601String(), 'opening_amount' => 0]);

    return ['a' => $a, 'b' => $b, 'member' => $member, 'practitionerId' => $a['practitionerId'], 'own' => $own];
}

/** What the member reaches: both functions' results and the three location-only tables' own rows. */
function scopeFunctionsSeen(string $member, array $own): array
{
    return test()->withMembership(test()->asApp(), $member, fn ($db) => [
        'locations' => collect($db->select('select allowed_locations() as id'))->pluck('id')->sort()->values()->all(),
        'practitioners' => collect($db->select('select allowed_practitioners() as id'))->pluck('id')->sort()->values()->all(),
        'payments' => $db->table('payments')->where('id', $own['payment'])->count(),
        'cash_close' => $db->table('cash_close')->where('id', $own['cash_close'])->count(),
        'day_state' => $db->table('day_state')->where('id', $own['day_state'])->count(),
    ]);
}

test('allowed_*() return only the membership\'s own organization\'s branches and doctors', function (string $locationScope, string $practitionerScope) {
    $f = scopeFunctionsFixture($locationScope, $practitionerScope);

    $seen = scopeFunctionsSeen($f['member'], $f['own']);

    expect($seen['locations'])->toBe([$f['a']['org']['locationId']]);
    expect($seen['practitioners'])->toBe([$f['practitionerId']]);
})->with('scope shapes');

test('allowed_*() return nothing for an inactive membership, and its own organization\'s payments, cash closes and day states stay closed', function (string $locationScope, string $practitionerScope) {
    $f = scopeFunctionsFixture($locationScope, $practitionerScope);
    $this->fx()->table('memberships')->where('id', $f['member'])->update(['is_active' => false]);

    expect(scopeFunctionsSeen($f['member'], $f['own']))
        ->toBe(['locations' => [], 'practitioners' => [], 'payments' => 0, 'cash_close' => 0, 'day_state' => 0]);
})->with('scope shapes');

test('allowed_*() return nothing in a disabled organization, and its payments, cash closes and day states stay closed', function (string $locationScope, string $practitionerScope) {
    $f = scopeFunctionsFixture($locationScope, $practitionerScope);
    $this->fx()->table('organizations')->where('id', $f['a']['org']['orgId'])
        ->update(['disabled_at' => now()->toIso8601String(), 'disabled_reason' => 'audit']);

    expect(scopeFunctionsSeen($f['member'], $f['own']))
        ->toBe(['locations' => [], 'practitioners' => [], 'payments' => 0, 'cash_close' => 0, 'day_state' => 0]);
})->with('scope shapes');

test('practitioner_locations: a doctor of A is never linked to a branch of B, and such a link is never seen', function () {
    $b = TenantBoundary::otherOrg();
    $a = TenantBoundary::callerOrg(false);
    $owner = $a['org']['ownerId'];
    $this->fx()->table('memberships')->where('id', $owner)->update(['location_scope' => 'all', 'practitioner_scope' => 'all']);

    $insert = function (string $practitioner, string $location) use ($owner): string {
        try {
            return $this->withMembership($this->asApp(), $owner, function ($db) use ($practitioner, $location) {
                $db->table('practitioner_locations')->insert(['id' => (string) Str::uuid(), 'practitioner_id' => $practitioner,
                    'location_id' => $location, 'is_active' => true]);

                return 'accepted';
            });
        } catch (QueryException $e) {
            return $e->getCode();
        }
    };
    expect($insert($a['practitionerId'], $b['locationId']))->toBe('42501', 'A doctor -> B branch');
    expect($insert($b['practitionerId'], $a['org']['locationId']))->toBe('42501', 'B doctor -> A branch');

    // A link as old data could hold it: invisible and unchangeable from A.
    $link = (string) Str::uuid();
    $this->fx()->table('practitioner_locations')->insert(['id' => $link, 'practitioner_id' => $a['practitionerId'],
        'location_id' => $b['locationId'], 'is_active' => true]);
    $seen = $this->withMembership($this->asApp(), $owner, fn ($db) => $db->table('practitioner_locations')->where('id', $link)->count());
    try {
        $updated = $this->withMembership($this->asApp(), $owner,
            fn ($db) => $db->table('practitioner_locations')->where('id', $link)->update(['is_active' => false]));
    } catch (QueryException $e) {
        $updated = $e->getCode();
    }
    // clintra_app holds no write on practitioner_locations at all.
    expect(['select' => $seen, 'update' => $updated])->toBe(['select' => 0, 'update' => '42501']);
});

test('practitioner_locations: a cross-organization link never lets A book or pull at B\'s branch', function (bool $enforced) {
    $b = TenantBoundary::otherOrg();
    $a = TenantBoundary::callerOrg($enforced);
    $org = $a['org'];
    $this->fx()->table('memberships')->where('id', $org['ownerId'])->update(['location_scope' => 'all', 'practitioner_scope' => 'all']);
    $link = (string) Str::uuid();
    $this->fx()->table('practitioner_locations')->insert(['id' => $link, 'practitioner_id' => $a['practitionerId'],
        'location_id' => $b['locationId'], 'is_active' => true]);
    $this->fx()->table('sync_ledger')->insert(['op_id' => (string) Str::uuid(), 'org_id' => $org['orgId'], 'entity' => 'practitioner_locations',
        'entity_id' => $link, 'rev' => 1, 'actor_membership_id' => $org['ownerId'], 'device_id' => null,
        'applied_at' => now()->toIso8601String(), 'client_created_at' => now()->toIso8601String()]);
    $patient = $this->makePatient($org['orgId']);
    $visit = (string) Str::uuid();

    $result = TenantBoundary::push($org, $a['ownerCredential'], TenantBoundary::op('visits', 'create', [
        'id' => $visit, 'org_id' => $org['orgId'], 'location_id' => $b['locationId'], 'practitioner_id' => $a['practitionerId'],
        'patient_id' => $patient, 'visit_date' => now()->toDateString(), 'position' => 1, 'status' => 'booked',
        'is_overbooked' => false, 'source' => 'walkin', 'created_by' => $org['ownerId'], 'created_at' => now()->toIso8601String(),
    ]));

    expect($result['status'])->not->toBe('accepted');
    expect($this->fx()->table('visits')->where('id', $visit)->exists())->toBeFalse();
    $pulled = collect(IdentityHarness::send($org, 'GET', '/api/sync/pull?cursor=0')->assertOk()->json('rows'))
        ->firstWhere('entity_id', $link);
    expect($pulled['payload'] ?? null)->toBeNull('the pull hands out a link naming B\'s branch');
})->with(['legacy' => false, 'enforced' => true]);
